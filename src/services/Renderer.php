<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\base\MarkInterface;
use verbb\vizy\base\NodeInterface;
use verbb\vizy\base\RenderContext;
use verbb\vizy\document\VizyBlock;
use verbb\vizy\document\VizyContent;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\helpers\SafeHtml;
use verbb\vizy\helpers\TypeHtml;

use Craft;
use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\Template;
use craft\web\View;
use craft\web\twig\TemplateLoaderException;

use Twig\Markup;

/**
 * Sole HTML boundary for VizyDocument::render().
 *
 * Dispatches through compiled type classes (statics) — no Craft::createObject
 * per mark/node occurrence on the default path.
 */
final class Renderer extends Component
{
    // Properties
    // =========================================================================

    private array $_templateAvailability = [];
    private array $_missingBlockTemplates = [];


    // Public Methods
    // =========================================================================

    public function renderDocument(VizyDocument $document, array $config = []): Markup
    {
        return $this->renderContent($document->content(), $config);
    }

    /**
     * Renders stable migration HTML without project templates or Vizy Blocks. Stored HTML
     * gets final image transform URLs, so Craft generates missing transforms during the render.
     * Pass `$stored` as false for a preview, which keeps Craft's deferred generation.
     */
    public function renderPortableDocument(VizyDocument $document, bool $stored = true): string
    {
        return $this->_renderNodes(
            $document->content()->nodes(),
            $document,
            ['portable' => true],
            $document->content()->path(),
            RenderContext::fromDocument($document, $stored),
        );
    }

    public function renderContent(VizyContent $content, array $config = []): Markup
    {
        // Path prefix matches VizyContent::blocks() so blockFromNode cache keys
        // stay unique across layouts/columns and nested fragments.
        return Template::raw($this->_renderNodes(
            $content->nodes(),
            $content->document(),
            $config,
            $content->path(),
            RenderContext::fromDocument($content->document()),
        ));
    }

    /**
     * Render one TipTap node (and its descendants) through the same emit path
     * as document HTML — used by GraphQL per-node `html`.
     */
    public function renderNode(VizyDocument $document, array $node, array $config = []): Markup
    {
        // Fragment paths must not collide with document `content.*` keys or with
        // other single-node renders that share a local index of zero.
        $uid = $node['attrs']['blockUid'] ?? null;
        $prefix = is_string($uid) && $uid !== ''
            ? "fragment.block.{$uid}"
            : 'fragment.' . substr(hash('xxh3', Json::encode($node)), 0, 16);

        return Template::raw($this->_renderNodes([$node], $document, $config, $prefix, RenderContext::fromDocument($document)));
    }


    // Private Methods
    // =========================================================================

    private function _renderNodes(
        array $nodes,
        VizyDocument $document,
        array $config,
        string $pathPrefix,
        RenderContext $ctx,
        ?string $parentType = null,
    ): string {
        $extensions = Vizy::$plugin->getExtensions();
        $html = '';
        $textRun = [];

        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            $path = "{$pathPrefix}.{$index}";
            $type = $node['type'] ?? null;

            if (!is_string($type) || $type === '') {
                continue;
            }

            if ($this->_shouldTrimEmptyParagraph($node, $index, $parentType, $document, $config)) {
                continue;
            }

            // Text is omit at the definition level; the renderer owns encoding + marks.
            // Adjacent text nodes render together so a shared mark opens once.
            if ($type === 'text') {
                $textRun[] = [
                    'marks' => $node['marks'] ?? [],
                    'html' => Html::encode((string)($node['text'] ?? '')),
                ];

                continue;
            }

            $render = $extensions->getRender('node', $type);

            // The editor stores a mark on every inline node it covers, so a marked emoji,
            // hard break or custom inline node joins the run and shares its neighbours'
            // marks. A footnote reference stays out, so its own anchor never sits in a link.
            if (
                ($render['strategy'] ?? null) === 'type'
                && is_array($node['marks'] ?? null)
                && $node['marks'] !== []
                && $type !== 'footnoteReference'
            ) {
                $textRun[] = [
                    'marks' => $node['marks'],
                    'html' => $this->_renderTypeNode($node, $render, $document, $config, $ctx, $path),
                ];

                continue;
            }

            $html .= $this->_renderTextRun($textRun, $ctx, $config);
            $textRun = [];

            if ($render === null) {
                continue;
            }

            if (
                $parentType === 'listItem'
                && $type === 'paragraph'
                && $this->_canUnwrapListItemParagraph($nodes, $index, $render, $document, $config, $ctx)
            ) {
                $content = $this->_renderNodes($node['content'] ?? [], $document, $config, "{$path}.content", $ctx, $type);

                // An editor reading `<li><ul>` moves the nested list out of its item, so a paragraph
                // that outputs nothing keeps its tag when a list follows it.
                if (count($nodes) === 1 || StringHelper::trim($content) !== '') {
                    $html .= $content;

                    continue;
                }
            }

            $html .= match ($render['strategy']) {
                'omit' => '',
                'block' => $this->_renderBlock($document->blockFromNode($node, $path), $config),
                'type' => $this->_renderTypeNode($node, $render, $document, $config, $ctx, $path),
                default => '',
            };
        }

        return $html . $this->_renderTextRun($textRun, $ctx, $config);
    }

    /**
     * Each run item holds its stored marks and its HTML, already encoded for text
     * or rendered for a marked inline node.
     */
    private function _renderTextRun(array $nodes, RenderContext $ctx, array $config): string
    {
        if ($nodes === []) {
            return '';
        }

        $extensions = Vizy::$plugin->getExtensions();

        foreach ($nodes as &$node) {
            $marks = [];

            foreach ($node['marks'] ?? [] as $mark) {
                $markType = is_array($mark) ? ($mark['type'] ?? null) : null;

                if (!is_string($markType) || $markType === '') {
                    continue;
                }

                $render = $extensions->getRender('mark', $markType);

                if (($render['strategy'] ?? null) === 'type') {
                    $marks[] = ['mark' => $mark, 'render' => $render];
                }
            }

            $node['marks'] = $marks;
        }

        unset($node);

        return $this->_renderMarkedText($nodes, 0, $ctx, $config);
    }

    /**
     * Matches the editor and Vizy 3: the first stored mark is the outermost tag,
     * and each mark wraps the whole run of neighbours that share it.
     */
    private function _renderMarkedText(array $nodes, int $depth, RenderContext $ctx, array $config): string
    {
        $html = '';
        $count = count($nodes);

        for ($i = 0; $i < $count; $i = $next) {
            $next = $i + 1;
            $mark = $nodes[$i]['marks'][$depth] ?? null;

            if ($mark === null) {
                $html .= $nodes[$i]['html'];

                continue;
            }

            while ($next < $count && $this->_isSameMark($nodes[$next]['marks'][$depth] ?? null, $mark['mark'])) {
                $next++;
            }

            $inner = $this->_renderMarkedText(array_slice($nodes, $i, $next - $i), $depth + 1, $ctx, $config);
            $html .= $this->_renderTypeMark($inner, $mark['mark'], $mark['render'], $ctx, $config);
        }

        return $html;
    }

    private function _isSameMark(?array $candidate, array $mark): bool
    {
        return $candidate !== null
            && ($candidate['mark']['type'] ?? null) === ($mark['type'] ?? null)
            && ($candidate['mark']['attrs'] ?? []) === ($mark['attrs'] ?? []);
    }

    private function _renderTypeNode(
        array $node,
        array $render,
        VizyDocument $document,
        array $config,
        RenderContext $ctx,
        string $path,
    ): string {
        $class = $render['class'] ?? null;

        if (!is_string($class) || !is_a($class, NodeInterface::class, true)) {
            return '';
        }

        $attrs = $this->_storedAttrs($class, $node['attrs'] ?? null);
        $children = $this->_renderNodes(
            $node['content'] ?? [],
            $document,
            $config,
            "{$path}.content",
            $ctx,
            $node['type'],
        );

        $attrs = $class::resolveAttrs($attrs, $ctx);
        $template = $this->_renderTemplate('node', $node['type'], $config);

        if ($template !== null) {
            $html = Craft::$app->getView()->renderTemplate($template, [
                'node' => $node,
                'type' => $node['type'],
                'attrs' => $attrs,
                'content' => Template::raw($children),
                'context' => $ctx,
                'document' => $ctx->document,
                'field' => $ctx->field,
                'owner' => $ctx->owner,
                'siteId' => $ctx->siteId,
            ], View::TEMPLATE_MODE_SITE);

            return $class::modifyRenderedHtml($html, $ctx);
        }

        return TypeHtml::renderResolvedNode($class, $children, $attrs, $ctx);
    }

    private function _storedAttrs(string $class, mixed $attrs): array
    {
        $attrs = is_array($attrs) ? $attrs : [];

        // Vizy's own types work out the inline styles they need in `resolveAttrs()`, so a stored one is never
        // needed and isn't limited to safe values. Custom types can declare their own `style` attribute.
        if (in_array($class::moduleId(), Extensions::PRODUCTION_MODULE_IDS, true)) {
            return array_filter($attrs, fn($name) => strcasecmp((string)$name, 'style') !== 0, ARRAY_FILTER_USE_KEY);
        }

        return $attrs;
    }

    private function _shouldTrimEmptyParagraph(
        array $node,
        int $index,
        ?string $parentType,
        VizyDocument $document,
        array $config,
    ): bool {
        if (($config['portable'] ?? false) === true) {
            return false;
        }

        if (($node['type'] ?? null) !== 'paragraph' || !($document->field()?->trimEmptyParagraphs ?? false)) {
            return false;
        }

        // TipTap requires a leading paragraph in these structural containers.
        if ($index === 0 && in_array($parentType, ['listItem', 'blockquote', 'column', 'tableCell', 'tableHeader'], true)) {
            return false;
        }

        foreach ($node['content'] ?? [] as $child) {
            if (($child['type'] ?? null) !== 'text' || StringHelper::trim((string)($child['text'] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * TipTap needs a paragraph inside every list item, but like Vizy 3 we output `<li>Text</li>`.
     * This only decides what is output. The stored nodes must keep their paragraphs, because the
     * editor can't edit a list item without one.
     *
     * Only an item's sole paragraph qualifies, on its own or before nested lists. Next to another
     * paragraph, an image or any other content, the tag is what keeps the text separate.
     */
    private function _canUnwrapListItemParagraph(
        array $nodes,
        int $index,
        array $render,
        VizyDocument $document,
        array $config,
        RenderContext $ctx,
    ): bool {
        // Converted content is stored in another field, so it keeps the structure Vizy stored.
        if (($config['portable'] ?? false) === true) {
            return false;
        }

        foreach ($nodes as $siblingIndex => $sibling) {
            if (
                $siblingIndex === $index
                || !is_array($sibling)
                || $this->_shouldTrimEmptyParagraph($sibling, $siblingIndex, 'listItem', $document, $config)
            ) {
                continue;
            }

            if ($siblingIndex < $index || !in_array($sibling['type'] ?? null, ['bulletList', 'orderedList', 'taskList'], true)) {
                return false;
            }
        }

        $class = $render['class'] ?? null;

        if (!is_string($class) || !is_a($class, NodeInterface::class, true)) {
            return false;
        }

        // A paragraph with something to output on its tag, such as an alignment class, keeps the tag.
        $attrs = $class::resolveAttrs($this->_storedAttrs($class, $nodes[$index]['attrs'] ?? null), $ctx);

        return array_filter(SafeHtml::filterEmitAttrs($attrs), static fn(mixed $value): bool => $value !== '') === [];
    }

    private function _renderTypeMark(string $html, array $mark, array $render, RenderContext $ctx, array $config): string
    {
        $class = $render['class'] ?? null;

        if (!is_string($class) || !is_a($class, MarkInterface::class, true)) {
            return $html;
        }

        $attrs = $this->_storedAttrs($class, $mark['attrs'] ?? null);
        $attrs = $class::resolveAttrs($attrs, $ctx);
        $template = $this->_renderTemplate('mark', $mark['type'], $config);

        if ($template !== null) {
            return Craft::$app->getView()->renderTemplate($template, [
                'mark' => $mark,
                'type' => $mark['type'],
                'attrs' => $attrs,
                'content' => Template::raw($html),
                'context' => $ctx,
                'document' => $ctx->document,
                'field' => $ctx->field,
                'owner' => $ctx->owner,
                'siteId' => $ctx->siteId,
            ], View::TEMPLATE_MODE_SITE);
        }

        return TypeHtml::renderResolvedMark($class, $html, $attrs, $ctx);
    }

    private function _renderBlock(VizyBlock $block, array $config): string
    {
        if (($config['portable'] ?? false) === true) {
            return '';
        }

        if (!$block->isEnabled() || !($type = $block->blockType())) {
            return '';
        }

        $configured = $config['blockTemplates'][$type->uid] ?? null;
        $template = $configured ?? $type->template;

        if (!$template) {
            return '';
        }

        $variables = array_merge($config['blockVariables'] ?? [], [
            'block' => $block,
            'type' => $type,
        ]);

        try {
            return Craft::$app->getView()->renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
        } catch (TemplateLoaderException $exception) {
            // A Block Type's own template may not exist in this environment yet, or may be a
            // stale path copied from Vizy 3. Skip the Block, as Vizy 3 did, so the page and the
            // CP's read-only views still render. Asking the loader itself, rather than checking
            // first, keeps custom Twig loaders and per-site template folders working. Explicit
            // `blockTemplates`, a missing include inside the template and Twig errors still throw.
            if ($configured !== null || $exception->template !== $template) {
                throw $exception;
            }

            // Warn once per template rather than once per Block.
            if (!isset($this->_missingBlockTemplates[$template])) {
                $this->_missingBlockTemplates[$template] = true;

                Vizy::warning('Skipped Vizy blocks of the “{handle}” Block Type because its template “{template}” doesn’t exist.', [
                    'handle' => $type->handle,
                    'template' => $template,
                ]);
            }

            return '';
        }
    }

    private function _renderTemplate(string $kind, string $type, array $config): ?string
    {
        if (($config['portable'] ?? false) === true) {
            return null;
        }

        $configKey = $kind . 'Templates';
        $configuredTemplates = $config[$configKey] ?? [];
        $configured = is_array($configuredTemplates) ? ($configuredTemplates[$type] ?? null) : null;

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $basePath = Vizy::$plugin->getSettings()->getRenderTemplatesPath();

        if ($basePath === '') {
            return null;
        }

        $template = $basePath . '/' . $kind . 's/' . $type;

        if (!array_key_exists($template, $this->_templateAvailability)) {
            $this->_templateAvailability[$template] = Craft::$app->getView()->doesTemplateExist(
                $template,
                View::TEMPLATE_MODE_SITE,
            );
        }

        return $this->_templateAvailability[$template] ? $template : null;
    }
}
