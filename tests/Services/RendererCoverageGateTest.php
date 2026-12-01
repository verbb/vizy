<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\events\ModifyRenderedNodeEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\nodes\MediaEmbed;
use verbb\vizy\nodes\Paragraph;
use verbb\vizy\Vizy;
use yii\base\Event;

it('asserts every installed extension has a valid render strategy', function() {
    $extensions = Vizy::$plugin->getExtensions();
    $extensions->reset();

    expect(fn() => $extensions->assertRenderCoverage())->not->toThrow(Throwable::class)
        ->and($extensions->getRender('node', 'layout')['strategy'] ?? null)->toBe('type')
        ->and($extensions->getRender('node', 'paragraph')['strategy'] ?? null)->toBe('type')
        ->and($extensions->getRender('mark', 'bold')['strategy'] ?? null)->toBe('type')
        ->and($extensions->getRender('mark', 'link')['strategy'] ?? null)->toBe('type')
        ->and($extensions->getRender('node', 'vizyBlock')['strategy'] ?? null)->toBe('block');
});

it('renders prose marks and layout column wrappers from Extensions strategies', function() {
    Vizy::$plugin->getExtensions()->reset();

    $columnA = StringHelper::UUID();
    $columnB = StringHelper::UUID();
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [[
                    'type' => 'text',
                    'text' => 'Hello',
                    'marks' => [['type' => 'bold']],
                ]],
            ],
            [
                'type' => 'layout',
                'attrs' => [
                    'layoutUid' => StringHelper::UUID(),
                    'stack' => 'small',
                ],
                'content' => [
                    [
                        'type' => 'column',
                        'attrs' => ['columnUid' => $columnA, 'span' => 6],
                        'content' => [[
                            'type' => 'paragraph',
                            'content' => [['type' => 'text', 'text' => 'Left']],
                        ]],
                    ],
                    [
                        'type' => 'column',
                        'attrs' => ['columnUid' => $columnB, 'span' => 6],
                        'content' => [[
                            'type' => 'paragraph',
                            'content' => [['type' => 'text', 'text' => 'Right']],
                        ]],
                    ],
                ],
            ],
        ],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->toContain('<strong>Hello</strong>')
        ->and($html)->toContain('vizy-layout')
        ->and($html)->toContain('data-span="6"')
        ->and($html)->toContain('data-stack="small"')
        // Craft Html::cssStyleFromArray normalizes `--vizy-cols:12` → `--vizy-cols: 12;`
        ->and($html)->toContain('--vizy-cols:')
        ->and($html)->toContain('--vizy-col:');
});

it('nests marks in stored order and keeps a shared mark open across neighbouring text', function() {
    Vizy::$plugin->getExtensions()->reset();

    $link = static fn(string $value) => ['type' => 'link', 'attrs' => ['type' => 'url', 'value' => $value]];
    $text = static fn(string $text, array $marks = []) => ['type' => 'text', 'text' => $text, 'marks' => $marks];
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'content' => [
                $text('Read the '),
                $text('statement', [$link('https://example.test/a'), ['type' => 'bold'], ['type' => 'italic']]),
                $text(' now', [$link('https://example.test/a'), ['type' => 'bold']]),
                $text(' and', [$link('https://example.test/a')]),
                $text(' other', [$link('https://example.test/b')]),
                $text(' end', [['type' => 'italic']]),
            ],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    expect((string)$document->render())->toBe(
        '<p>Read the '
        . '<a href="https://example.test/a"><strong><em>statement</em> now</strong> and</a>'
        . '<a href="https://example.test/b"> other</a>'
        . '<em> end</em></p>',
    );
});

it('keeps a shared mark open across marked emoji and hard breaks, as the editor shows', function() {
    Vizy::$plugin->getExtensions()->reset();

    $link = static fn(string $value) => ['type' => 'link', 'attrs' => ['type' => 'url', 'value' => $value]];
    $text = static fn(string $text, array $marks = []) => ['type' => 'text', 'text' => $text, 'marks' => $marks];
    $emoji = static fn(array $marks) => ['type' => 'emoji', 'attrs' => ['name' => 'iphone', 'emoji' => '📱'], 'marks' => $marks];
    $break = static fn(array $marks) => ['type' => 'hardBreak', 'marks' => $marks];
    $paragraph = static fn(array $content) => ['type' => 'paragraph', 'content' => $content];
    $span = '<span data-type="emoji" data-name="iphone">📱</span>';

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            $paragraph([$text('Call us ', [$link('tel:5550100')]), $emoji([$link('tel:5550100')])]),
            $paragraph([$emoji([$link('https://example.test/emoji')])]),
            $paragraph([$text('Line 1', [$link('https://example.test/lines')]), $break([$link('https://example.test/lines')]), $text('Line 2', [$link('https://example.test/lines')])]),
            $paragraph([$text('Bold ', [['type' => 'bold']]), $emoji([['type' => 'bold']]), $text(' end', [['type' => 'bold']])]),
            $paragraph([$text('Hi ', [['type' => 'bold'], ['type' => 'highlight']]), $emoji([['type' => 'highlight']])]),
            $paragraph([$text('Plain'), $break([]), $text('text')]),
        ],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    expect((string)$document->render())->toBe(
        '<p><a href="tel:5550100">Call us ' . $span . '</a></p>'
        . '<p><a href="https://example.test/emoji">' . $span . '</a></p>'
        . '<p><a href="https://example.test/lines">Line 1<br>Line 2</a></p>'
        . '<p><strong>Bold ' . $span . ' end</strong></p>'
        . '<p><strong><mark>Hi </mark></strong><mark>' . $span . '</mark></p>'
        . '<p>Plain<br>text</p>',
    );
});

it('never nests a marked footnote reference inside the surrounding link', function() {
    Vizy::$plugin->getExtensions()->reset();

    $uid = StringHelper::UUID();
    $link = ['type' => 'link', 'attrs' => ['type' => 'url', 'value' => 'https://example.test/a']];
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'Claim', 'marks' => [$link]],
                    ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid], 'marks' => [$link]],
                    ['type' => 'text', 'text' => ' more', 'marks' => [$link]],
                ],
            ],
            [
                'type' => 'footnoteList',
                'content' => [[
                    'type' => 'footnoteItem',
                    'attrs' => ['footnoteUid' => $uid],
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Source']]]],
                ]],
            ],
        ],
    ]);
    $html = (string)$document->render();

    expect($html)->toStartWith('<p><a href="https://example.test/a">Claim</a><sup ')
        ->and($html)->toContain('</sup><a href="https://example.test/a"> more</a></p>')
        ->and(substr_count($html, 'href="#fn-' . $uid . '"'))->toBe(1);
});

it('renders paired footnotes with accessible reference and backlink semantics', function() {
    $uid = StringHelper::UUID();
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'Statement'],
                    ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid, 'fallbackText' => 'Source']],
                ],
            ],
            [
                'type' => 'footnoteList',
                'content' => [[
                    'type' => 'footnoteItem',
                    'attrs' => ['footnoteUid' => $uid],
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Source']]]],
                ]],
            ],
        ],
    ]);
    $html = (string)$document->render();

    expect($html)->toContain(
        'role="doc-noteref"',
        'role="doc-endnotes"',
        'role="doc-endnote"',
        'role="doc-backlink"',
        'href="#fn-' . $uid . '"',
        'href="#fnref-' . $uid . '"',
    );
});

it('numbers existing definitions by reference order even when their stored order differs', function() {
    $a = StringHelper::UUID();
    $b = StringHelper::UUID();
    $reference = fn($uid) => ['type' => 'paragraph', 'content' => [
        ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid]],
    ]];
    $list = fn($uid, $text) => ['type' => 'footnoteList', 'content' => [[
        'type' => 'footnoteItem',
        'attrs' => ['footnoteUid' => $uid, 'number' => 99],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ]]];
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [$reference($b), $reference($a), [
            'type' => 'footnoteList',
            'content' => [...$list($a, 'Alpha')['content'], ...$list($b, 'Beta')['content']],
        ]],
    ]);
    $dom = new DOMDocument();
    $dom->loadHTML((string)$document->render(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $items = $dom->getElementsByTagName('li');
    expect($items->item(0)->getAttribute('value'))->toBe('2')
        ->and($items->item(0)->getAttribute('id'))->toBe('fn-' . $a)
        ->and($items->item(1)->getAttribute('value'))->toBe('1')
        ->and($items->item(1)->getAttribute('id'))->toBe('fn-' . $b);
});

it('resolves convention and per-render Twig templates for nodes and marks', function() {
    Vizy::$plugin->getExtensions()->reset();

    $view = Craft::$app->getView();
    $settings = Vizy::$plugin->getSettings();
    $previousMode = $view->getTemplateMode();
    $previousPath = $view->getTemplatesPath();
    $previousRenderTemplatesPath = $settings->renderTemplatesPath;
    $templatesPath = sys_get_temp_dir() . '/vizy-type-render-' . StringHelper::randomString(6);

    mkdir($templatesPath . '/_vizy/types/nodes', 0777, true);
    mkdir($templatesPath . '/_vizy/types/marks', 0777, true);
    mkdir($templatesPath . '/_vizy/overrides', 0777, true);
    file_put_contents(
        $templatesPath . '/_vizy/types/nodes/paragraph.twig',
        '<article class="node-{{ type }}" data-field="{{ field.handle }}">{{ content }}</article>',
    );
    file_put_contents(
        $templatesPath . '/_vizy/types/nodes/heading.twig',
        <<<'TWIG'
{% set headingTags = {1: 'h1', 2: 'h2', 3: 'h3', 4: 'h4', 5: 'h5', 6: 'h6'} %}
{% set tag = headingTags[attrs.level ?? 2] ?? 'h2' %}
<{{ tag }} class="section-heading">{{ content }}</{{ tag }}>
TWIG,
    );
    file_put_contents(
        $templatesPath . '/_vizy/types/marks/bold.twig',
        '<span class="mark-{{ type }}" data-owner="{{ owner.title }}">{{ content }}</span>',
    );
    file_put_contents(
        $templatesPath . '/_vizy/overrides/paragraph.twig',
        '<div class="override-node">{{ content }}</div>',
    );
    file_put_contents(
        $templatesPath . '/_vizy/overrides/bold.twig',
        '<b class="override-mark">{{ content }}</b>',
    );

    $view->setTemplateMode(\craft\web\View::TEMPLATE_MODE_SITE);
    $view->setTemplatesPath($templatesPath);
    $settings->renderTemplatesPath = '_vizy/types/';

    $listener = function(ModifyRenderedNodeEvent $event): void {
        $event->renderedNode = '<main class="render-event">' . $event->renderedNode . '</main>';
    };
    Event::on(Paragraph::class, Paragraph::EVENT_MODIFY_RENDERED_NODE, $listener);

    try {
        $document = (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [
                [
                    'type' => 'heading',
                    'attrs' => ['level' => 3],
                    'content' => [['type' => 'text', 'text' => 'Templated heading']],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [[
                        'type' => 'text',
                        'text' => '<Hello>',
                        'marks' => [['type' => 'bold']],
                    ]],
                ],
            ],
        ], new Entry(['title' => 'Template owner']), new VizyField(['name' => 'Body', 'handle' => 'articleBody']));

        $conventionHtml = (string)$document->render();
        $overrideHtml = (string)$document->render([
            'nodeTemplates' => ['paragraph' => '_vizy/overrides/paragraph'],
            'markTemplates' => ['bold' => '_vizy/overrides/bold'],
        ]);

        expect($settings->getRenderTemplatesPath())->toBe('_vizy/types')
            ->and($conventionHtml)->toContain('<h3 class="section-heading">Templated heading</h3>')
            ->and($conventionHtml)->toContain('<main class="render-event"><article class="node-paragraph" data-field="articleBody">')
            ->and($conventionHtml)->toContain('<span class="mark-bold" data-owner="Template owner">&lt;Hello&gt;</span>')
            ->and($overrideHtml)->toContain('<main class="render-event"><div class="override-node">')
            ->and($overrideHtml)->toContain('<b class="override-mark">&lt;Hello&gt;</b>');
    } finally {
        Event::off(Paragraph::class, Paragraph::EVENT_MODIFY_RENDERED_NODE, $listener);
        $settings->renderTemplatesPath = $previousRenderTemplatesPath;
        $view->setTemplatesPath($previousPath);
        $view->setTemplateMode($previousMode);
        @unlink($templatesPath . '/_vizy/types/nodes/paragraph.twig');
        @unlink($templatesPath . '/_vizy/types/nodes/heading.twig');
        @unlink($templatesPath . '/_vizy/types/marks/bold.twig');
        @unlink($templatesPath . '/_vizy/overrides/paragraph.twig');
        @unlink($templatesPath . '/_vizy/overrides/bold.twig');
        @rmdir($templatesPath . '/_vizy/types/nodes');
        @rmdir($templatesPath . '/_vizy/types/marks');
        @rmdir($templatesPath . '/_vizy/types');
        @rmdir($templatesPath . '/_vizy/overrides');
        @rmdir($templatesPath . '/_vizy');
        @rmdir($templatesPath);
    }
});

it('renders portable HTML without project templates or Vizy Blocks', function() {
    Vizy::$plugin->getExtensions()->reset();

    $view = Craft::$app->getView();
    $settings = Vizy::$plugin->getSettings();
    $previousMode = $view->getTemplateMode();
    $previousPath = $view->getTemplatesPath();
    $previousRenderTemplatesPath = $settings->renderTemplatesPath;
    $templatesPath = sys_get_temp_dir() . '/vizy-portable-render-' . StringHelper::randomString(6);

    mkdir($templatesPath . '/_vizy/types/nodes', 0777, true);
    mkdir($templatesPath . '/_vizy/types/marks', 0777, true);
    file_put_contents(
        $templatesPath . '/_vizy/types/nodes/paragraph.twig',
        '<article class="project-paragraph">{{ content }}</article>',
    );
    file_put_contents(
        $templatesPath . '/_vizy/types/marks/bold.twig',
        '<span class="project-bold">{{ content }}</span>',
    );

    $view->setTemplateMode(\craft\web\View::TEMPLATE_MODE_SITE);
    $view->setTemplatesPath($templatesPath);
    $settings->renderTemplatesPath = '_vizy/types';

    try {
        $document = (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [
                ['type' => 'paragraph'],
                [
                    'type' => 'paragraph',
                    'content' => [[
                        'type' => 'text',
                        'text' => 'Portable',
                        'marks' => [['type' => 'bold']],
                    ]],
                ],
                [
                    'type' => 'vizyBlock',
                    'attrs' => [
                        'blockUid' => StringHelper::UUID(),
                        'blockTypeUid' => StringHelper::UUID(),
                        'enabled' => true,
                        'fieldSlots' => [],
                    ],
                ],
            ],
        ], new Entry(['title' => 'Owner']), new VizyField([
            'name' => 'Body',
            'handle' => 'body',
            'trimEmptyParagraphs' => true,
        ]));

        $projectHtml = (string)$document->render();
        $portableHtml = Vizy::$plugin->getRenderer()->renderPortableDocument($document);

        expect($projectHtml)->toContain('project-paragraph', 'project-bold')
            ->and($portableHtml)->toBe('<p></p><p><strong>Portable</strong></p>')
            ->and($portableHtml)->not->toContain('project-paragraph', 'project-bold');
    } finally {
        $settings->renderTemplatesPath = $previousRenderTemplatesPath;
        $view->setTemplatesPath($previousPath);
        $view->setTemplateMode($previousMode);
        @unlink($templatesPath . '/_vizy/types/nodes/paragraph.twig');
        @unlink($templatesPath . '/_vizy/types/marks/bold.twig');
        @rmdir($templatesPath . '/_vizy/types/nodes');
        @rmdir($templatesPath . '/_vizy/types/marks');
        @rmdir($templatesPath . '/_vizy/types');
        @rmdir($templatesPath . '/_vizy');
        @rmdir($templatesPath);
    }
});

it('renders iframe and unknown mediaEmbed via type classes', function() {
    Vizy::$plugin->getExtensions()->reset();

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            [
                'type' => 'iframe',
                'attrs' => [
                    'url' => 'https://example.com/embed',
                    'frameborder' => 0,
                    'allowfullscreen' => true,
                ],
            ],
            [
                'type' => 'mediaEmbed',
                'attrs' => [
                    'url' => 'https://example.com/unknown-provider',
                ],
            ],
        ],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->toContain('<iframe')
        ->and($html)->toContain('https://example.com/embed')
        ->and($html)->toContain('vizy-media-embed-link')
        ->and($html)->toContain('https://example.com/unknown-provider');
});

it('allows Media Embed output to be customised through its rendered-node event', function() {
    Vizy::$plugin->getExtensions()->reset();

    $listener = function(ModifyRenderedNodeEvent $event): void {
        if ($event->context?->field?->handle !== 'articleBody') {
            return;
        }

        $event->renderedNode = Html::tag('div', $event->renderedNode, ['class' => 'article-media']);
    };
    Event::on(MediaEmbed::class, MediaEmbed::EVENT_MODIFY_RENDERED_NODE, $listener);

    try {
        $document = (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [[
                'type' => 'mediaEmbed',
                'attrs' => ['url' => 'https://vimeo.com/123456789'],
            ]],
        ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Article body', 'handle' => 'articleBody']));

        $html = (string)$document->render();

        expect($html)->toContain('<div class="article-media">')
            ->and($html)->toContain('https://player.vimeo.com/video/123456789');
    } finally {
        Event::off(MediaEmbed::class, MediaEmbed::EVENT_MODIFY_RENDERED_NODE, $listener);
    }
});

it('keeps the Vimeo private hash and YouTube start time and playlist in rebuilt players', function() {
    $src = static function(string $url): ?string {
        $html = \verbb\vizy\helpers\MediaEmbedHtml::resolve($url)['html'] ?? '';

        return preg_match('/<iframe src="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : null;
    };

    expect($src('https://vimeo.com/123456789/abcdef1234'))->toBe('https://player.vimeo.com/video/123456789?h=abcdef1234')
        ->and($src('https://player.vimeo.com/video/123456789?h=abcdef1234'))->toBe('https://player.vimeo.com/video/123456789?h=abcdef1234')
        ->and($src('https://vimeo.com/123456789?share=copy&h=abcdef1234'))->toBe('https://player.vimeo.com/video/123456789?h=abcdef1234')
        ->and($src('https://vimeo.com/123456789?h=not-a-hash'))->toBe('https://player.vimeo.com/video/123456789')
        ->and($src('https://vimeo.com/123456789'))->toBe('https://player.vimeo.com/video/123456789')
        ->and($src('https://www.youtube.com/watch?v=abcdefghijk&t=1m30s&list=PLabc_123-x'))->toBe('https://www.youtube.com/embed/abcdefghijk?start=90&list=PLabc_123-x')
        ->and($src('https://youtu.be/abcdefghijk?t=45&si=tracking'))->toBe('https://www.youtube.com/embed/abcdefghijk?start=45')
        ->and($src('https://www.youtube.com/embed/abcdefghijk?start=30'))->toBe('https://www.youtube.com/embed/abcdefghijk?start=30')
        ->and($src('https://www.youtube.com/watch?v=abcdefghijk&t=soon&list=<bad>'))->toBe('https://www.youtube.com/embed/abcdefghijk')
        ->and($src('https://www.youtube.com/watch?v=abcdefghijk'))->toBe('https://www.youtube.com/embed/abcdefghijk');

    // Upgraded Vizy 3 embeds keep the share URL, so the rebuilt player keeps its hash too.
    Vizy::$plugin->getExtensions()->reset();
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'mediaEmbed',
            'attrs' => [
                'url' => 'https://vimeo.com/123456789/abcdef1234',
                'data' => ['html' => '<iframe src="https://player.vimeo.com/video/123456789?h=abcdef1234&app_id=122963"></iframe>'],
            ],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    expect((string)$document->render())->toContain('src="https://player.vimeo.com/video/123456789?h=abcdef1234"');
});

it('renders Block Type templates when an explicit blockTemplates map is provided', function() {
    Vizy::$plugin->getExtensions()->reset();

    $typeUid = StringHelper::UUID();
    $type = new \verbb\vizy\models\BlockType([
        'uid' => $typeUid,
        'name' => 'Smoke Card',
        'handle' => 'smokeCard' . StringHelper::randomString(5),
    ]);
    $layout = new \craft\models\FieldLayout([
        'uid' => StringHelper::UUID(),
        'type' => \verbb\vizy\elements\Block::class,
    ]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

    $view = Craft::$app->getView();
    $previousMode = $view->getTemplateMode();
    $previousPath = $view->getTemplatesPath();
    $templatesPath = sys_get_temp_dir() . '/vizy-render-smoke-' . StringHelper::randomString(6);
    $relative = '_vizy/blocks/smoke-card';
    mkdir($templatesPath . '/_vizy/blocks', 0777, true);
    file_put_contents(
        $templatesPath . '/_vizy/blocks/smoke-card.twig',
        <<<'TWIG'
{% set owner = block.owner %}
{% if owner is instance of('craft\\elements\\Entry') %}
    <div class="smoke-block-template">{{ block.blockType.handle }}:{{ owner.title }}</div>
{% endif %}
TWIG,
    );

    $view->setTemplateMode(\craft\web\View::TEMPLATE_MODE_SITE);
    $view->setTemplatesPath($templatesPath);

    try {
        expect($view->doesTemplateExist($relative, \craft\web\View::TEMPLATE_MODE_SITE))->toBeTrue();

        $owner = new Entry(['title' => 'Template owner']);
        $document = (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [[
                'type' => 'vizyBlock',
                'attrs' => [
                    'blockUid' => StringHelper::UUID(),
                    'blockTypeUid' => $typeUid,
                    'enabled' => true,
                    'fieldSlots' => [],
                ],
                'content' => [],
            ]],
        ], $owner, new VizyField(['name' => 'Body', 'handle' => 'body']));

        $html = (string)$document->render([
            'blockTemplates' => [$typeUid => $relative],
        ]);

        expect($html)->toContain('smoke-block-template')
            ->and($html)->toContain($type->handle)
            ->and($html)->toContain('Template owner')
            ->and($document->blocks()[0]->owner())->toBe($owner)
            ->and($document->blocks()[0]->getOwner())->toBe($owner)
            ->and($document->blocks()[0]->owner)->toBe($owner);
    } finally {
        $view->setTemplatesPath($previousPath);
        $view->setTemplateMode($previousMode);
        @unlink($templatesPath . '/_vizy/blocks/smoke-card.twig');
        @rmdir($templatesPath . '/_vizy/blocks');
        @rmdir($templatesPath . '/_vizy');
        @rmdir($templatesPath);
    }
});

it('skips a Block whose Block Type template is missing and logs it, while explicit blockTemplates still fail', function() {
    Vizy::$plugin->getExtensions()->reset();

    $typeUid = StringHelper::UUID();
    $missing = '_vizy-missing-' . StringHelper::randomString(8) . '/callout';
    $type = new \verbb\vizy\models\BlockType([
        'uid' => $typeUid,
        'name' => 'Missing Template',
        'handle' => 'missingTemplate' . StringHelper::randomString(5),
        'template' => $missing,
    ]);
    $type->setFieldLayout(new \craft\models\FieldLayout([
        'uid' => StringHelper::UUID(),
        'type' => \verbb\vizy\elements\Block::class,
    ]));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

    $owner = new Entry(['title' => 'Missing template owner']);
    $field = new VizyField(['name' => 'Body', 'handle' => 'body']);
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
            [
                'type' => 'vizyBlock',
                'attrs' => [
                    'blockUid' => StringHelper::UUID(),
                    'blockTypeUid' => $typeUid,
                    'enabled' => true,
                    'fieldSlots' => [],
                ],
                'content' => [],
            ],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After']]],
        ],
    ], $owner, $field);
    $logged = count(Craft::getLogger()->messages);

    // Front end (Q5) and the CP revision and read-only views, which render through getStaticHtml() (F-026).
    expect((string)$document->render())->toBe('<p>Before</p><p>After</p>')
        ->and($field->getStaticHtml($document, $owner))->toContain('<p>Before</p><p>After</p>');

    $warnings = array_values(array_filter(
        array_slice(Craft::getLogger()->messages, $logged),
        static fn(array $message) => $message[1] === \yii\log\Logger::LEVEL_WARNING && str_contains((string)$message[0], $missing),
    ));

    expect($warnings)->not->toBeEmpty()
        ->and((string)$warnings[0][0])->toContain($type->handle)
        // Explicit per-render template config still fails loudly.
        ->and(fn() => (string)$document->render(['blockTemplates' => [$typeUid => $missing]]))->toThrow(\Twig\Error\LoaderError::class);
});

/**
 * A saved Block Type using `$template`, in a document of `Before`, the Block and `After`.
 */
function vizyRendererTemplateDocument(string $template): VizyDocument
{
    $typeUid = StringHelper::UUID();
    $type = new \verbb\vizy\models\BlockType([
        'uid' => $typeUid,
        'name' => 'Template Boundary',
        'handle' => 'templateBoundary' . StringHelper::randomString(5),
        'template' => $template,
    ]);
    $type->setFieldLayout(new \craft\models\FieldLayout([
        'uid' => StringHelper::UUID(),
        'type' => \verbb\vizy\elements\Block::class,
    ]));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

    return (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
            [
                'type' => 'vizyBlock',
                'attrs' => ['blockUid' => StringHelper::UUID(), 'blockTypeUid' => $typeUid, 'enabled' => true, 'fieldSlots' => []],
                'content' => [],
            ],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After']]],
        ],
    ], new Entry(['title' => 'Template boundary owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));
}

/**
 * Runs `$callback` with a temporary site templates folder holding `$files`.
 */
function vizyRendererWithTemplates(array $files, callable $callback): void
{
    $view = Craft::$app->getView();
    $previousMode = $view->getTemplateMode();
    $previousPath = $view->getTemplatesPath();
    $path = sys_get_temp_dir() . '/vizy-block-templates-' . StringHelper::randomString(8);
    \craft\helpers\FileHelper::createDirectory($path);

    foreach ($files as $name => $contents) {
        \craft\helpers\FileHelper::writeToFile($path . '/' . $name, $contents);
    }

    $view->setTemplateMode(\craft\web\View::TEMPLATE_MODE_SITE);
    $view->setTemplatesPath($path);

    try {
        $callback($path);
    } finally {
        $view->setTemplatesPath($previousPath);
        $view->setTemplateMode($previousMode);
        \craft\helpers\FileHelper::removeDirectory($path);
    }
}

it('still fails when a Block Type template exists but has a Twig error', function() {
    Vizy::$plugin->getExtensions()->reset();

    vizyRendererWithTemplates(['_vizy/blocks/broken.twig' => '{% if %}broken{% endif %}'], function() {
        $document = vizyRendererTemplateDocument('_vizy/blocks/broken');

        expect(fn() => (string)$document->render())->toThrow(\Twig\Error\SyntaxError::class);
    });
});

it('still fails when a Block Type template includes a missing partial', function() {
    Vizy::$plugin->getExtensions()->reset();
    $partial = '_vizy/partials/missing-' . StringHelper::randomString(8);

    vizyRendererWithTemplates(['_vizy/blocks/includes.twig' => "<div>{% include '{$partial}' %}</div>"], function() use ($partial) {
        $document = vizyRendererTemplateDocument('_vizy/blocks/includes');

        expect(fn() => (string)$document->render())->toThrow(\Twig\Error\LoaderError::class, $partial);
    });
});

it('renders a Block Type template from the current site’s template folder', function() {
    Vizy::$plugin->getExtensions()->reset();
    $site = Craft::$app->getSites()->getCurrentSite()->handle;

    vizyRendererWithTemplates([$site . '/_vizy/blocks/localised.twig' => '<div class="site-block">{{ type.handle }}</div>'], function() {
        $document = vizyRendererTemplateDocument('_vizy/blocks/localised');

        expect((string)$document->render())->toContain('<div class="site-block">templateBoundary');
    });
});

it('renders a Block Type template created after it was found missing in the same process', function() {
    Vizy::$plugin->getExtensions()->reset();

    vizyRendererWithTemplates([], function(string $path) {
        $template = '_vizy/blocks/late-' . StringHelper::randomString(8);
        $document = vizyRendererTemplateDocument($template);

        expect((string)$document->render())->toBe('<p>Before</p><p>After</p>');

        \craft\helpers\FileHelper::writeToFile($path . '/' . $template . '.twig', '<div class="late-block"></div>');

        expect((string)$document->render())->toBe('<p>Before</p><div class="late-block"></div><p>After</p>');
    });
});

it('unwraps Hosted Vizy Block projections to the durable template owner', function() {
    $owner = new Entry(['title' => 'Durable owner']);
    $outerHost = new \verbb\vizy\elements\Block();
    $outerHost->setOwner($owner);
    $innerHost = new \verbb\vizy\elements\Block();
    $innerHost->setOwner($outerHost);
    $node = [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => StringHelper::UUID(),
                'blockTypeUid' => StringHelper::UUID(),
                'enabled' => true,
                'fieldSlots' => [],
            ],
            'content' => [],
        ]],
    ];

    $hosted = (new DocumentParser())->parse($node, $innerHost, new VizyField(['name' => 'Nested body', 'handle' => 'nestedBody']));
    $user = new User(['username' => 'non-entry-owner']);
    $userOwned = (new DocumentParser())->parse($node, $user, new VizyField(['name' => 'User body', 'handle' => 'userBody']));
    $detached = (new DocumentParser())->parse($node);

    expect($hosted->blocks()[0]->owner())->toBe($owner)
        ->and($userOwned->blocks()[0]->owner())->toBe($user)
        ->and($detached->blocks()[0]->owner())->toBeNull();
});

it('renders Vizy 3 per-node renderHtml() calls on all() and query() rows with a deprecation warning', function() {
    Vizy::$plugin->getExtensions()->reset();

    vizyRendererWithTemplates(['_vizy/blocks/per-node.twig' => '<div class="per-node">{{ type.handle }}</div>'], function() {
        $document = vizyRendererTemplateDocument('_vizy/blocks/per-node');
        $view = Craft::$app->getView();
        $deprecator = Craft::$app->getDeprecator();

        // Vizy 3's documented Manual Render and Modular Templates patterns.
        $all = $view->renderString('{% for node in doc.all() %}{{ node.renderHtml() }}{% endfor %}', ['doc' => $document]);
        $query = $view->renderString(
            "{% for node in doc.query().where({ type: 'paragraph' }).all() %}{{ node.renderHtml() }}{% endfor %}",
            ['doc' => $document],
        );
        $keys = array_map(static fn($log) => $log->key, $deprecator->getRequestLogs());

        expect($all)->toBe((string)$document->render())
            ->and($all)->toContain('<p>Before</p><div class="per-node">templateBoundary')
            ->and($query)->toBe('<p>Before</p><p>After</p>')
            ->and($keys)->toContain('verbb\\vizy\\document\\VizyContentNode::renderHtml', 'verbb\\vizy\\document\\VizyBlock::renderHtml');

        // renderNode() returned a plain string in Vizy 3, so Twig escapes it unless it's marked raw.
        $rows = $document->all();
        expect($rows[0]->renderNode())->toBe('<p>Before</p>')
            ->and($rows[1]->renderNode())->toContain('<div class="per-node">templateBoundary');
    });
});
