<?php
namespace verbb\vizy\integrations\mcp;

use verbb\vizy\document\VizyBlock;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\helpers\SafeHtml;
use verbb\vizy\marks\Link;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\McpOutputFieldInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\db\ElementQueryInterface;
use craft\mcp\McpOutputContext;

use LogicException;

/**
 * Describes a Vizy document for Craft's MCP tools (Craft 5.12.1+).
 *
 * Prose keeps its stored node shape, which already reads as text, marks and attributes,
 * so a client can edit it and send it back. Blocks replace their raw values, which are
 * keyed by field layout placement UID, with their Block Type handle and their field
 * values keyed by handle, serialized as Craft serializes an element's own fields.
 *
 * @internal
 */
final class DocumentOutput
{
    // Constants
    // =========================================================================

    private const ELEMENT_LINK_TYPES = [
        'entry' => Entry::class,
        'asset' => Asset::class,
        'category' => Category::class,
    ];


    // Properties
    // =========================================================================

    private array $_linkedElements = [];


    // Public Methods
    // =========================================================================

    public function __construct(
        private readonly McpOutputContext $context,
    ) {
    }

    public function document(VizyDocument $document): array
    {
        return [
            'type' => 'doc',
            'attrs' => ['schemaVersion' => $document->schemaVersion()],
            'content' => $this->_nodes($document, $document->content()->nodes(), 'content'),
        ];
    }


    // Private Methods
    // =========================================================================

    private function _nodes(VizyDocument $document, array $nodes, string $basePath): array
    {
        $output = [];

        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            // Paths must match the document's own, which caches Blocks by path.
            $path = "{$basePath}.{$index}";

            if (($node['type'] ?? null) === 'vizyBlock') {
                $block = $this->_block($document, $node, $path);

                if ($block !== null) {
                    $output[] = $block;
                }

                continue;
            }

            if (is_array($node['marks'] ?? null)) {
                $node['marks'] = array_map(fn(mixed $mark): mixed => $this->_mark($document, $mark), $node['marks']);
            }

            if (is_array($node['content'] ?? null)) {
                $node['content'] = $this->_nodes($document, $node['content'], "{$path}.content");
            }

            $output[] = $node;
        }

        return $output;
    }

    private function _block(VizyDocument $document, array $node, string $path): ?array
    {
        $block = $document->blockFromNode($node, $path);

        // The public server only sees what the front end renders.
        if ($this->context->public && !$block->isEnabled()) {
            return null;
        }

        // Identity stays as stored so the Block can be sent back. Its raw field values
        // are replaced by the readable `fields` below.
        $attrs = $node['attrs'];
        unset($attrs['fieldSlots']);

        $output = [
            'type' => 'vizyBlock',
            'attrs' => $attrs,
            'blockType' => $block->getHandle(),
        ];

        $fields = $this->_blockFields($document, $block);

        if ($fields !== null) {
            $output['fields'] = $fields;
        }

        return $output;
    }

    private function _blockFields(VizyDocument $document, VizyBlock $block): ?array
    {
        try {
            $element = $document->blockElement($block);
        } catch (LogicException) {
            // A Block whose type or Matrix content is missing can't be read as fields.
            return null;
        }

        $layout = $element->getFieldLayout();

        if (!$layout) {
            return null;
        }

        // Match Craft's serializer, which only includes the fields the user can see in the form.
        $fields = $this->context->public ? $layout->getCustomFields() : $layout->getVisibleCustomFields($element);
        $values = [];

        foreach ($fields as $field) {
            $value = $element->getFieldValue($field->handle);

            if ($field instanceof McpOutputFieldInterface) {
                $values[$field->handle] = $field->getMcpValue($value, $element, $this->context);
            } elseif ($field instanceof ElementContainerFieldInterface && $this->_isNestedValue($value)) {
                // Craft expands, summarizes or omits nested elements, such as Matrix rows,
                // according to the request, and leaves out any the user can't view.
                $values[$field->handle] = $value;
            } else {
                $values[$field->handle] = $field->serializeValue($value, $element);
            }
        }

        return $values;
    }

    private function _mark(VizyDocument $document, mixed $mark): mixed
    {
        if (!is_array($mark) || ($mark['type'] ?? null) !== 'link' || !is_array($mark['attrs'] ?? null)) {
            return $mark;
        }

        $attrs = $mark['attrs'];
        $siteId = Link::resolveSiteId($attrs, $document->siteId());
        $elementType = self::ELEMENT_LINK_TYPES[$attrs['type'] ?? null] ?? null;
        $targetUid = $attrs['targetUid'] ?? null;

        if ($elementType !== null && is_string($targetUid) && $targetUid !== '') {
            $element = $this->_linkedElement($elementType, $targetUid, $siteId);

            if (!$element) {
                // Keep the stored destination so the link survives an edit, without
                // revealing anything about an element the user can't view.
                return $mark;
            }

            $mark['elementId'] = $element->id;
            $url = $element->getUrl();
            $suffix = $attrs['suffix'] ?? null;

            if (is_string($url) && $url !== '') {
                $href = SafeHtml::sanitizeUri(is_string($suffix) ? $url . $suffix : $url);

                if ($href !== null) {
                    $mark['href'] = $href;
                }
            }

            return $mark;
        }

        // Reference tags resolve elements without a permission check, so those links keep
        // only their stored destination.
        foreach (['href', 'value'] as $key) {
            if (is_string($attrs[$key] ?? null) && preg_match('/(?:#|%23|\{)(?:entry|asset|category):\d+/', $attrs[$key])) {
                return $mark;
            }
        }

        $href = Link::resolveHref($attrs, $siteId);

        if ($href !== null) {
            $mark['href'] = $href;
        }

        return $mark;
    }

    private function _linkedElement(string $elementType, string $uid, ?int $siteId): ?ElementInterface
    {
        $key = "{$elementType}:{$siteId}:{$uid}";

        if (array_key_exists($key, $this->_linkedElements)) {
            return $this->_linkedElements[$key];
        }

        $query = $elementType::find()->uid($uid)->siteId($siteId);

        if ($this->context->public) {
            // Live elements only, as a front-end page would link to.
            return $this->_linkedElements[$key] = $query->one();
        }

        $element = $query->status(null)->one();
        $user = Craft::$app->getUser()->getIdentity();
        $canView = $element && $user instanceof User && Craft::$app->getElements()->canView($element, $user);

        return $this->_linkedElements[$key] = $canView ? $element : null;
    }

    private function _isNestedValue(mixed $value): bool
    {
        return $value instanceof ElementInterface
            || $value instanceof ElementQueryInterface
            || $value instanceof ElementCollection;
    }
}
