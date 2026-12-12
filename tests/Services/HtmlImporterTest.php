<?php

declare(strict_types=1);

use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\events\ModifyEditorConfigEvent;
use verbb\vizy\events\RegisterHtmlImportRulesEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\importers\HtmlImportException;
use verbb\vizy\importers\HtmlImportConverter;
use verbb\vizy\importers\HtmlImportOptions;
use verbb\vizy\importers\HtmlImportRule;
use verbb\vizy\services\EditorManifests;
use verbb\vizy\services\HtmlImporter;
use yii\base\Event;

it('converts supported HTML into a canonical document for the destination field', function() {
    $field = VizyFixtureFactory::vizyField();
    $field->linkSettings = ['text', 'newWindow', 'site', 'title', 'classes'];
    $html = <<<'HTML'
        <h2>Welcome <strong>home</strong></h2>
        <p>Read <a href="https://example.com/guide" target="_blank" title="Guide">the guide</a><br>Today</p>
        <blockquote><p>Quoted</p></blockquote>
        <ol start="3"><li>First</li><li><em>Second</em></li></ol>
        <table><thead><tr><th>Heading</th></tr></thead><tbody><tr><td>Value</td></tr></tbody></table>
        HTML;

    $result = Vizy::$plugin->getHtmlImporter()->convert($html, $field);
    $content = $result->document()->content()->nodes();

    expect($result->diagnostics())->toBe([])
        ->and($result->isLossless())->toBeTrue()
        ->and(array_column($content, 'type'))->toBe(['heading', 'paragraph', 'blockquote', 'orderedList', 'table'])
        ->and($content[0])->toMatchArray([
            'type' => 'heading',
            'attrs' => ['level' => 2],
        ])
        ->and($content[0]['content'][1]['marks'])->toBe([['type' => 'bold']])
        ->and($content[1]['content'][1]['marks'][0])->toMatchArray([
            'type' => 'link',
            'attrs' => [
                'type' => 'url',
                'value' => 'https://example.com/guide',
                'siteMode' => 'current',
                'newWindow' => true,
                'title' => 'Guide',
            ],
        ])
        ->and($content[3]['attrs'])->toBe(['start' => 3])
        ->and($content[4]['content'][0]['content'][0]['type'])->toBe('tableHeader');
});

it('keeps a line break inside its enclosing link when importing HTML', function() {
    $field = VizyFixtureFactory::vizyField();
    $html = '<p><a href="/guide">Read<br>more</a><br>Today</p>';
    $result = Vizy::$plugin->getHtmlImporter()->convert($html, $field, new HtmlImportOptions(strict: true));
    $content = $result->document()->content()->nodes()[0]['content'];

    expect($content[1])->toBe(['type' => 'hardBreak', 'marks' => $content[0]['marks']])
        ->and($content[3])->toBe(['type' => 'hardBreak'])
        ->and((string)$result->document()->render())->toBe($html);
});

it('imports list items that start with a block as editable list items', function(string $item, string $blockType) {
    $field = VizyFixtureFactory::vizyField();

    $result = Vizy::$plugin->getHtmlImporter()->convert("<ul><li>One</li><li>{$item}</li><li>Three</li></ul>", $field);
    $items = $result->document()->content()->nodes()[0]['content'];

    expect($result->isLossless())->toBeTrue()
        ->and(array_column($items[0]['content'], 'type'))->toBe(['paragraph'])
        ->and($items[1]['content'][0])->toBe(['type' => 'paragraph'])
        ->and($items[1]['content'][1]['type'])->toBe($blockType)
        ->and(array_column($items[2]['content'], 'type'))->toBe(['paragraph'])
        ->and((string)$result->document()->render())->not->toMatch('/<p>\s*<(h2|pre|blockquote|ul)/');
})->with([
    'a heading' => ['<h2>Two</h2><p>Body</p>', 'heading'],
    'a code block' => ['<pre><code>Two</code></pre>', 'codeBlock'],
    'a quote' => ['<blockquote><p>Two</p></blockquote>', 'blockquote'],
    'a nested list' => ['<ul><li>Nested</li></ul>', 'bulletList'],
]);

it('round-trips the safe TextStyle family and reports unsupported inline CSS', function() {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledMarks'][] = 'textStyle';
    $convert = static fn(string $html) => (new HtmlImportConverter(
        $field,
        $manifest,
        new HtmlImportOptions(),
        [],
    ))->convert($html);

    $result = $convert(
            '<p><span style="color: #112233; background-color: #ddeeff; font-family: Georgia, serif; font-size: 18px; line-height: 1.5">Styled</span></p>',
    );
    $mark = $result->document()->content()->nodes()[0]['content'][0]['marks'][0];

    expect($result->isLossless())->toBeTrue()
        ->and($mark)->toBe([
            'type' => 'textStyle',
            'attrs' => [
                'color' => '#112233',
                'backgroundColor' => '#ddeeff',
                'fontFamily' => 'Georgia, serif',
                'fontSize' => '18px',
                'lineHeight' => '1.5',
            ],
        ])
        ->and((string)$result->document()->render())->toContain(
            '<span style="color: #112233; background-color: #ddeeff; font-family: Georgia, serif; font-size: 18px; line-height: 1.5;">Styled</span>',
        );

    $unsafe = $convert(
        '<p><span style="color: red; background-image: url(javascript:alert(1))">Unsafe style</span></p>',
    );
    expect($unsafe->diagnostics()[0]->code)->toBe('unsupportedInlineStyle')
        ->and($unsafe->document()->content()->nodes()[0]['content'][0])->not->toHaveKey('marks');
});

it('keeps multiple ruby readings with their base characters', function(string $ruby) {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledMarks'][] = 'rubyText';
    $converter = new HtmlImportConverter($field, $manifest, new HtmlImportOptions(strict: true), []);
    $result = $converter->convert('<p><em><ruby>' . $ruby . '</ruby></em></p>');

    expect($result->diagnostics())->toBe([])
        ->and((string)$result->document()->render())->toBe('<p><em><ruby><rb>東</rb><rt>とう</rt></ruby><ruby><rb>京</rb><rt>きょう</rt></ruby></em></p>');
})->with([
    'implicit bases' => ['東<rt>とう</rt>京<rt>きょう</rt>'],
    'explicit bases and fallback' => ['<rb>東</rb><rp>(</rp><rt>とう</rt><rp>)</rp><rb>京</rb><rp>(</rp><rt>きょう</rt><rp>)</rp>'],
]);

it('reports when multiple ruby readings would merge and refuses a strict import', function() {
    $field = VizyFixtureFactory::vizyField();
    $enableRuby = static function(ModifyEditorConfigEvent $event) {
        $event->config['capabilities']['marks'][] = 'rubyText';
    };
    Event::on(EditorManifests::class, EditorManifests::EVENT_MODIFY_EDITOR_CONFIG, $enableRuby);

    try {
        $html = '<p><ruby>高<rt>こう</rt>校<rt>こう</rt></ruby></p>';
        $importer = Vizy::$plugin->getHtmlImporter();
        $result = $importer->convert($html, $field);

        expect($result->isLossless())->toBeFalse()
            ->and($result->diagnostics()[0]->code)->toBe('mergedRubyReading')
            ->and((string)$result->document()->render())->toBe('<p><ruby><rb>高校</rb><rt>こう</rt></ruby></p>')
            ->and(fn() => $importer->convert($html, $field, new HtmlImportOptions(strict: true)))
            ->toThrow(HtmlImportException::class, 'Strict HTML import refused');
    } finally {
        Event::off(EditorManifests::class, EditorManifests::EVENT_MODIFY_EDITOR_CONFIG, $enableRuby);
    }
});

it('round-trips ruby text, task lists, details, and highlighted code semantics', function() {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'] = array_values(array_unique([
        ...$manifest['enabledNodes'],
        'taskList',
        'details',
        'emoji',
    ]));
    $manifest['internalNodes'] = array_values(array_unique([
        ...$manifest['internalNodes'],
        'taskItem',
        'detailsSummary',
        'detailsContent',
    ]));
    $manifest['enabledMarks'][] = 'rubyText';
    $result = (new HtmlImportConverter(
        $field,
        $manifest,
        new HtmlImportOptions(),
        [],
    ))->convert(<<<'HTML'
        <p><ruby><rb>東京</rb><rt>とうきょう</rt></ruby> <span data-type="emoji" data-name="rocket" data-emoji="🚀">🚀</span></p>
        <ul data-type="taskList"><li data-type="taskItem" data-checked="true"><label><input type="checkbox" checked disabled></label><div><p>Ship it</p></div></li></ul>
        <details><summary>More</summary><div data-type="detailsContent"><p>Hidden answer</p></div></details>
        <pre><code class="language-javascript">const answer = 42</code></pre>
        HTML);
    $nodes = $result->document()->content()->nodes();
    $html = (string)$result->document()->render();

    expect($result->diagnostics())->toBe([])
        ->and($nodes[0]['content'][0]['marks'][0])->toBe([
            'type' => 'rubyText',
            'attrs' => ['rt' => 'とうきょう'],
        ])
        ->and($nodes[0]['content'][2])->toMatchArray([
            'type' => 'emoji',
            'attrs' => ['name' => 'rocket', 'emoji' => '🚀'],
        ])
        ->and($nodes[1]['type'])->toBe('taskList')
        ->and($nodes[1]['content'][0]['attrs'])->toBe(['checked' => true])
        ->and($nodes[2]['type'])->toBe('details')
        ->and(array_column($nodes[2]['content'], 'type'))->toBe(['detailsSummary', 'detailsContent'])
        ->and($nodes[3]['attrs'])->toBe(['language' => 'javascript'])
        ->and($html)->toContain(
            '<ruby><rb>東京</rb><rt>とうきょう</rt></ruby>',
            '<span data-type="emoji" data-name="rocket">🚀</span>',
            'data-type="taskList"',
            '<details>',
            'class="language-javascript"',
        );
});

it('migrates legacy Footnotes plugin markers into paired canonical footnotes', function() {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'][] = 'footnoteReference';
    $manifest['internalNodes'] = array_values(array_unique([
        ...$manifest['internalNodes'],
        'footnoteList',
        'footnoteItem',
    ]));
    $result = (new HtmlImportConverter(
        $field,
        $manifest,
        new HtmlImportOptions(),
        [],
    ))->convert('<p>Claim<sup class="footnote" tabindex="0">Supporting source</sup>.</p>');
    $nodes = $result->document()->content()->nodes();
    $reference = $nodes[0]['content'][1];
    $item = $nodes[1]['content'][0];

    expect($reference['type'])->toBe('footnoteReference')
        ->and($reference['attrs']['fallbackText'])->toBe('Supporting source')
        ->and($item['type'])->toBe('footnoteItem')
        ->and($item['attrs']['footnoteUid'])->toBe($reference['attrs']['footnoteUid'])
        ->and($item['content'][0]['content'][0]['text'])->toBe('Supporting source')
        ->and((string)$result->document()->render())->toContain('role="doc-noteref"', 'role="doc-endnotes"');
});

it('round-trips rendered semantic footnotes without changing their identity', function() {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'][] = 'footnoteReference';
    $manifest['internalNodes'] = array_values(array_unique([
        ...$manifest['internalNodes'],
        'footnoteList',
        'footnoteItem',
    ]));
    $uid = '12345678-1234-4234-8234-123456789012';
    $source = (new \verbb\vizy\document\DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => \verbb\vizy\document\VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'Claim'],
                    ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid, 'fallbackText' => 'Supporting source']],
                ],
            ],
            [
                'type' => 'footnoteList',
                'content' => [[
                    'type' => 'footnoteItem',
                    'attrs' => ['footnoteUid' => $uid],
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Supporting source']]]],
                ]],
            ],
        ],
    ], null, $field);
    $result = (new HtmlImportConverter(
        $field,
        $manifest,
        new HtmlImportOptions(),
        [],
    ))->convert((string)$source->render());
    $nodes = $result->document()->content()->nodes();

    expect($result->diagnostics())->toBe([])
        ->and($nodes[0]['content'][1]['attrs']['footnoteUid'])->toBe($uid)
        ->and($nodes[1]['content'][0]['attrs']['footnoteUid'])->toBe($uid)
        ->and($nodes[1]['content'][0]['content'][0]['content'][0]['text'])->toBe('Supporting source');
});

it('reports every lossy boundary and refuses the same conversion in strict mode', function() {
    $field = VizyFixtureFactory::vizyField();
    $html = '<h1 class="hero">Title</h1><p><u>Underlined</u> <a href="javascript:alert(1)">unsafe</a></p><widget data-value="x">Readable</widget>';

    $result = Vizy::$plugin->getHtmlImporter()->convert($html, $field);
    $codes = array_map(static fn($diagnostic): string => $diagnostic->code, $result->diagnostics());

    expect($result->isLossless())->toBeFalse()
        ->and($codes)->toContain('removedAttribute', 'disallowedHeading', 'disallowedMark', 'unsafeLink', 'unsupportedElement')
        ->and(Vizy::$plugin->getContentText()->project($result->document(), 1000))->toContain('Title', 'Underlined', 'unsafe', 'Readable')
        ->and(fn() => Vizy::$plugin->getHtmlImporter()->convert($html, $field, new HtmlImportOptions(strict: true)))
        ->toThrow(HtmlImportException::class, 'Strict HTML import refused');
});

it('maps images only through a caller-owned Craft Asset identity resolver', function() {
    $field = VizyFixtureFactory::vizyField();
    $assetUid = '12345678-1234-4234-8234-123456789012';
    $options = new HtmlImportOptions(assetResolver: static fn(string $src): string => $assetUid);

    $resolved = Vizy::$plugin->getHtmlImporter()->convert('<img src="https://example.com/photo.jpg" alt="Photo">', $field, $options);
    $unresolved = Vizy::$plugin->getHtmlImporter()->convert('<img src="https://example.com/photo.jpg" alt="Photo">', $field);
    $forged = Vizy::$plugin->getHtmlImporter()->convert("<img data-asset-uid=\"{$assetUid}\" alt=\"Forged\">", $field);
    $resolvedImage = $resolved->document()->content()->nodes()[0];

    expect($resolved->isLossless())->toBeTrue()
        ->and($resolvedImage['type'])->toBe('image')
        ->and($resolvedImage['attrs'])->toMatchArray([
            'assetUid' => $assetUid,
            'siteMode' => 'current',
            'altMode' => 'custom',
            'alt' => 'Photo',
            'size' => 'default',
        ])
        ->and($unresolved->isLossless())->toBeFalse()
        ->and($unresolved->diagnostics()[0]->code)->toBe('unresolvedImage')
        ->and(Vizy::$plugin->getContentText()->project($unresolved->document(), 1000))->toBe('Photo')
        ->and(array_map(static fn($diagnostic): string => $diagnostic->code, $forged->diagnostics()))->toBe(['removedAttribute', 'unresolvedImage']);
});

it('allows modules to register declarative rules without replacing the importer', function() {
    $handler = function(RegisterHtmlImportRulesEvent $event): void {
        $event->rules[] = HtmlImportRule::mark(['bdi'], 'bold');
    };
    Event::on(HtmlImporter::class, HtmlImporter::EVENT_REGISTER_RULES, $handler);

    try {
        $result = Vizy::$plugin->getHtmlImporter()->convert('<p><bdi>Registered</bdi></p>', VizyFixtureFactory::vizyField());
        $text = $result->document()->content()->nodes()[0]['content'][0];

        expect($result->isLossless())->toBeTrue()
            ->and($text['marks'])->toBe([['type' => 'bold']]);
    } finally {
        Event::off(HtmlImporter::class, HtmlImporter::EVENT_REGISTER_RULES, $handler);
    }
});

it('refuses HTML for a Blocks-only destination field without inventing Block mappings', function() {
    $field = new VizyField([
        'name' => 'Blocks only',
        'handle' => 'blocksOnly',
        'rootContentType' => VizyField::ROOT_CONTENT_BLOCKS,
    ]);

    $prose = Vizy::$plugin->getHtmlImporter()->convert('<p>Not a mapped Block</p>', $field);
    $nonText = Vizy::$plugin->getHtmlImporter()->convert('<hr>', $field);

    expect($prose->isLossless())->toBeFalse()
        ->and($prose->diagnostics()[0]->code)->toBe('rootContentDisallowsProse')
        ->and($prose->document()->content()->nodes())->toBe([])
        ->and($nonText->diagnostics()[0]->code)->toBe('rootContentDisallowsProse')
        ->and($nonText->document()->content()->nodes())->toBe([]);
});

it('bounds the complete parsed tree before conversion', function() {
    $field = VizyFixtureFactory::vizyField();

    expect(fn() => Vizy::$plugin->getHtmlImporter()->convert('<p>Two nodes</p>', $field, new HtmlImportOptions(maxNodes: 1)))
        ->toThrow(HtmlImportException::class, '1-node limit')
        ->and(fn() => Vizy::$plugin->getHtmlImporter()->convert('<div><p>Nested</p></div>', $field, new HtmlImportOptions(maxDepth: 1)))
        ->toThrow(HtmlImportException::class, '1-level depth limit');
});

it('reports link options that the destination field cannot represent', function() {
    $field = VizyFixtureFactory::vizyField();
    $previous = $field->linkSettings;
    $field->linkSettings = [];

    try {
        $result = Vizy::$plugin->getHtmlImporter()->convert('<p><a href="https://example.com" target="_blank" title="Title" class="button">Link</a></p>', $field);
        $removed = array_values(array_map(
            static fn($diagnostic): ?string => $diagnostic->details['attribute'] ?? null,
            array_filter($result->diagnostics(), static fn($diagnostic): bool => $diagnostic->code === 'removedAttribute'),
        ));

        expect($result->isLossless())->toBeFalse()
            ->and($removed)->toBe(['target', 'title', 'class']);
    } finally {
        $field->linkSettings = $previous;
    }
});

it('reports and preserves a table caption outside the canonical table', function() {
    $result = Vizy::$plugin->getHtmlImporter()->convert(
        '<table><caption>Quarterly totals</caption><tr><td>42</td></tr></table>',
        VizyFixtureFactory::vizyField(),
    );
    $content = $result->document()->content()->nodes();

    expect($result->diagnostics()[0]->code)->toBe('unsupportedTableCaption')
        ->and(array_column($content, 'type'))->toBe(['paragraph', 'table'])
        ->and(Vizy::$plugin->getContentText()->project($result->document(), 1000))->toContain('Quarterly totals', '42');
});

it('preserves a code language while reporting unrelated classes', function() {
    $result = Vizy::$plugin->getHtmlImporter()->convert(
        '<pre><code class="language-php legacy-code">echo true;</code></pre>',
        VizyFixtureFactory::vizyField(),
    );
    $node = $result->document()->content()->nodes()[0];

    expect($result->diagnostics()[0]->code)->toBe('removedAttribute')
        ->and($result->diagnostics()[0]->details['attribute'])->toBe('class')
        ->and($node['type'])->toBe('codeBlock')
        ->and($node['attrs'])->toBe(['language' => 'php'])
        ->and($node['content'][0]['text'])->toBe('echo true;');
});

it('keeps CKEditor and Redactor reference tag links resolvable', function() {
    $field = VizyFixtureFactory::vizyField();
    $target = VizyFixtureFactory::entry('Reference target');
    $entryRef = "{entry:{$target->id}@{$target->siteId}:url||https://example.com/old-about}";
    $missingRef = '{asset:999999999:url||https://example.com/file.pdf}';
    $html = '<p><a href="' . $entryRef . '">About</a> <a href="' . $entryRef . '#team">Team</a> <a href="' . $missingRef . '">File</a></p>';

    $result = Vizy::$plugin->getHtmlImporter()->convert($html, $field, new HtmlImportOptions(strict: true));
    $links = array_values(array_filter(array_map(
        static fn(array $node): ?array => $node['marks'][0]['attrs'] ?? null,
        $result->document()->content()->nodes()[0]['content'],
    )));
    $rendered = (string)$result->document()->render();

    expect($result->diagnostics())->toBe([])
        ->and(array_column($links, 'type'))->toBe(['url', 'url', 'url'])
        ->and(array_column($links, 'value'))->toBe([$entryRef, $entryRef . '#team', $missingRef])
        ->and($rendered)->toContain(
            'href="' . $target->getUrl() . '"',
            'href="' . $target->getUrl() . '#team"',
            'href="https://example.com/file.pdf"',
        )
        ->and($rendered)->not->toContain('%7B');
});

it('keeps other reference tag links as written and renders them as before', function(string $href, string $stored) {
    $field = VizyFixtureFactory::vizyField();
    $result = Vizy::$plugin->getHtmlImporter()->convert('<p><a href="' . $href . '">Linked</a></p>', $field, new HtmlImportOptions(strict: true));
    $attrs = $result->document()->content()->nodes()[0]['content'][0]['marks'][0]['attrs'];

    // 4.1.1 stored the sanitised href and resolved that when rendering.
    $before = \verbb\vizy\marks\Link::resolveHref(['type' => 'url', 'value' => \verbb\vizy\helpers\SafeHtml::sanitizeUri($href, \verbb\vizy\helpers\SafeHtml::LINK_SCHEMES)]);

    expect($result->diagnostics())->toBe([])
        ->and($attrs['type'])->toBe('url')
        ->and($attrs['value'])->toBe($stored === 'raw' ? $href : $before)
        ->and(\verbb\vizy\marks\Link::resolveHref($attrs))->toBe($before)
        ->and((string)$result->document()->render())->toContain('href="' . \craft\helpers\Html::encode($before) . '"');
})->with([
    'Commerce product' => ['{product:12@1:url||https://example.com/shop/product}', 'raw'],
    'Commerce variant' => ['{variant:34:url||https://example.com/shop/variant}', 'raw'],
    'user email' => ['{user:1:email}', 'raw'],
    'entry slug' => ['{entry:about-us:url||https://example.com/about}', 'raw'],
    'entry attribute other than url' => ['{entry:12:title}', 'sanitised'],
]);

it('still resolves category reference tag links', function() {
    $href = '{category:999999999@1:url||https://example.com/category}';
    $result = Vizy::$plugin->getHtmlImporter()->convert('<p><a href="' . $href . '">Category</a></p>', VizyFixtureFactory::vizyField(), new HtmlImportOptions(strict: true));

    expect($result->document()->content()->nodes()[0]['content'][0]['marks'][0]['attrs']['value'])->toBe($href)
        ->and((string)$result->document()->render())->toContain('href="https://example.com/category"');
});

function htmlImporterDetailsConverter(): Closure
{
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'] = array_values(array_unique([...$manifest['enabledNodes'], 'details']));
    $manifest['internalNodes'] = array_values(array_unique([...$manifest['internalNodes'], 'detailsSummary', 'detailsContent']));

    return static fn(string $html) => (new HtmlImportConverter($field, $manifest, new HtmlImportOptions(), []))->convert($html);
}

function htmlImporterSpacedParagraph(): array
{
    return ['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'Phone:', 'marks' => [['type' => 'bold']]],
        ['type' => 'text', 'text' => ' '],
        ['type' => 'text', 'text' => '123', 'marks' => [['type' => 'italic']]],
    ]];
}

function htmlImporterTextParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

it('keeps the space between inline elements in block containers', function(string $html, Closure $expected) {
    $result = htmlImporterDetailsConverter()($html);

    expect($result->diagnostics())->toBe([])
        ->and($result->document()->content()->nodes())->toBe($expected(htmlImporterSpacedParagraph()));
})->with([
    'list item' => ['<ul><li><strong>Phone:</strong> <em>123</em></li></ul>', static fn(array $p): array => [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$p]]]]]],
    'formatted list item' => ["<ul>\n  <li>\n    <strong>Phone:</strong>\n    <em>123</em>\n  </li>\n</ul>", static fn(array $p): array => [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$p]]]]]],
    'table cell' => ['<table><tr><td><strong>Phone:</strong> <em>123</em></td></tr></table>', static fn(array $p): array => [['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [$p]]]]]]]],
    'div' => ['<div><b>Phone:</b> <i>123</i></div>', static fn(array $p): array => [$p]],
    'blockquote' => ['<blockquote><b>Phone:</b> <i>123</i></blockquote>', static fn(array $p): array => [['type' => 'blockquote', 'content' => [$p]]]],
    'root fragment' => ['<b>Phone:</b> <i>123</i>', static fn(array $p): array => [$p]],
    'details without a content wrapper' => ['<details><summary>More</summary><b>Phone:</b> <i>123</i></details>', static fn(array $p): array => [[
        'type' => 'details',
        'content' => [
            ['type' => 'detailsSummary', 'content' => [['type' => 'text', 'text' => 'More']]],
            ['type' => 'detailsContent', 'content' => [$p]],
        ],
    ]]],
]);

it('still drops formatting whitespace between blocks and around inline content', function(string $html, Closure $expected) {
    $result = htmlImporterDetailsConverter()($html);

    expect($result->diagnostics())->toBe([])
        ->and($result->document()->content()->nodes())->toBe($expected());
})->with([
    'blocks in a list item' => ["<ul><li>\n  <p>One</p>\n  <p>Two</p>\n</li></ul>", static fn(): array => [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [htmlImporterTextParagraph('One'), htmlImporterTextParagraph('Two')]]]]]],
    'blocks in a table cell' => ["<table><tr><td>\n<p>One</p>\n</td></tr></table>", static fn(): array => [['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [htmlImporterTextParagraph('One')]]]]]]]],
    'blocks in a div' => ["<div>\n  <p>One</p>\n  <p>Two</p>\n</div>", static fn(): array => [htmlImporterTextParagraph('One'), htmlImporterTextParagraph('Two')]],
    'inline content edges' => ["<div>\n  <b>Bold</b>\n</div>", static fn(): array => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]]]]]],
    'inline run before a block' => ['<div><b>Bold</b> <p>One</p></div>', static fn(): array => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]]]], htmlImporterTextParagraph('One')]],
    'inline run after a block' => ['<div><p>One</p> <b>Bold</b></div>', static fn(): array => [htmlImporterTextParagraph('One'), ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]]]]]],
    'line break edges' => ["<div>\n  <br>\n</div>", static fn(): array => [['type' => 'paragraph', 'content' => [['type' => 'hardBreak']]]]],
    'after a line break' => ['<div>Line<br> <b>Next</b></div>', static fn(): array => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'Line'],
        ['type' => 'hardBreak'],
        ['type' => 'text', 'text' => 'Next', 'marks' => [['type' => 'bold']]],
    ]]]],
    'after a space' => ['<div><b>A </b> <i>B</i></div>', static fn(): array => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'A ', 'marks' => [['type' => 'bold']]],
        ['type' => 'text', 'text' => 'B', 'marks' => [['type' => 'italic']]],
    ]]]],
    'whitespace only' => ["<blockquote>\n  \n</blockquote>", static fn(): array => [['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => []]]]]],
    'details blocks' => ["<details>\n  <summary>More</summary>\n  <p>One</p>\n</details>", static fn(): array => [[
        'type' => 'details',
        'content' => [
            ['type' => 'detailsSummary', 'content' => [['type' => 'text', 'text' => 'More']]],
            ['type' => 'detailsContent', 'content' => [htmlImporterTextParagraph('One')]],
        ],
    ]]],
    'text with its own spaces' => ['<ul><li>Phone: <b>123</b> today</li></ul>', static fn(): array => [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'Phone: '],
        ['type' => 'text', 'text' => '123', 'marks' => [['type' => 'bold']]],
        ['type' => 'text', 'text' => ' today'],
    ]]]]]]]],
]);

it('converts content after a stray closing tag', function(string $html, array $texts) {
    $result = Vizy::$plugin->getHtmlImporter()->convert($html, VizyFixtureFactory::vizyField(), new HtmlImportOptions(strict: true));
    $text = static function(array $node) use (&$text): string {
        return ($node['text'] ?? '') . implode('', array_map($text, $node['content'] ?? []));
    };

    expect($result->diagnostics())->toBe([])
        ->and(array_map($text, $result->document()->content()->nodes()))->toBe($texts);
})->with([
    'stray div' => ['<p>One</p></div><p>Two</p>', ['One', 'Two']],
    'several stray divs' => ['<p>One</p></div></div><p>Two</p> <b>Three</b>', ['One', 'Two', 'Three']],
    'stray body' => ['<p>One</p></body><p>Two</p>', ['One', 'Two']],
    'stray html' => ['<p>One</p></html><p>Two</p>', ['One', 'Two']],
    'stray body and html' => ['<p>One</p></body></html><p>Two</p><p>Three</p>', ['One', 'Two', 'Three']],
    'stray div in a list item' => ['<ul><li>One</div>Two</li></ul><p>Three</p>', ['One', 'Two', 'Three']],
]);

it('still reports lossy markup after a stray closing tag', function() {
    $result = Vizy::$plugin->getHtmlImporter()->convert('<div class="intro"><p>One</p></div></div><p>Two</p><h1 class="hero">Three</h1>', VizyFixtureFactory::vizyField());

    expect(array_map(static fn($diagnostic): string => $diagnostic->code . ' ' . $diagnostic->path, $result->diagnostics()))->toBe([
        'removedAttribute /div[1]',
        'removedAttribute /h1[1]',
        'disallowedHeading /h1[1]',
    ])
        ->and(Vizy::$plugin->getContentText()->project($result->document(), 1000))->toContain('One', 'Two', 'Three');
});

it('moves resolved inline images to the nearest block boundary', function(string $html, array $types, array $texts) {
    $assetUid = '12345678-1234-4234-8234-123456789012';
    $options = new HtmlImportOptions(assetResolver: static fn(string $src): string => $assetUid);
    $result = Vizy::$plugin->getHtmlImporter()->convert($html, VizyFixtureFactory::vizyField(), $options);
    $nodes = $result->document()->content()->nodes();
    $images = array_values(array_filter($nodes, static fn(array $node): bool => $node['type'] === 'image'));
    $text = static function(array $node) use (&$text): string {
        return ($node['text'] ?? '') . implode('', array_map($text, $node['content'] ?? []));
    };

    expect(array_map(static fn($diagnostic): string => $diagnostic->code, $result->diagnostics()))->toBe(['inlineImageMoved'])
        ->and(array_column($nodes, 'type'))->toBe($types)
        ->and(array_map($text, $nodes))->toBe($texts)
        ->and($images[0]['attrs'])->toMatchArray([
            'assetUid' => $assetUid,
            'altMode' => 'custom',
            'alt' => 'Photo',
        ]);
})->with([
    'paragraph' => ['<p><img src="/photo.jpg" alt="Photo"></p>', ['image'], ['']],
    'between text' => ['<p>Intro <img src="/photo.jpg" alt="Photo"> text</p>', ['paragraph', 'image', 'paragraph'], ['Intro', '', 'text']],
    'link' => ['<p><a href="https://example.com/"><img src="/photo.jpg" alt="Photo"></a></p>', ['image'], ['']],
    'mark' => ['<p><strong><img src="/photo.jpg" alt="Photo"></strong></p>', ['image'], ['']],
    'heading' => ['<h2>Title <img src="/photo.jpg" alt="Photo"></h2>', ['heading', 'image'], ['Title', '']],
    'div' => ['<div>Intro <a href="https://example.com/"><img src="/photo.jpg" alt="Photo"></a> text</div>', ['paragraph', 'image', 'paragraph'], ['Intro', '', 'text']],
]);

it('keeps the alternative text of resolved inline images that cannot be moved', function() {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'] = array_values(array_unique([...$manifest['enabledNodes'], 'details']));
    $manifest['internalNodes'] = array_values(array_unique([...$manifest['internalNodes'], 'detailsSummary', 'detailsContent']));
    $options = new HtmlImportOptions(assetResolver: static fn(string $src): string => '12345678-1234-4234-8234-123456789012');
    $result = (new HtmlImportConverter($field, $manifest, $options, []))->convert(
        '<details><summary>More <img src="/icon.jpg" alt="Icon"></summary><p>Answer</p></details>',
    );
    $summary = $result->document()->content()->nodes()[0]['content'][0];

    expect($summary['content'])->toBe([
        ['type' => 'text', 'text' => 'More '],
        ['type' => 'text', 'text' => 'Icon'],
    ]);
});

it('keeps the alternative text of unresolved inline images in place', function() {
    $result = Vizy::$plugin->getHtmlImporter()->convert('<p>Intro <img src="/photo.jpg" alt="Photo"> text</p>', VizyFixtureFactory::vizyField());

    expect(array_map(static fn($diagnostic): string => $diagnostic->code, $result->diagnostics()))->toBe(['inlineImageMoved', 'unresolvedImage'])
        ->and($result->document()->content()->nodes())->toBe([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Intro '],
                ['type' => 'text', 'text' => 'Photo'],
                ['type' => 'text', 'text' => ' text'],
            ]],
        ]);
});

it('starts list items with a paragraph when a resolved inline image comes first', function(string $html, array $types, array $texts) {
    $field = VizyFixtureFactory::vizyField();
    $manifest = Vizy::$plugin->getEditorManifests()->build($field);
    $manifest['enabledNodes'] = array_values(array_unique([...$manifest['enabledNodes'], 'taskList']));
    $manifest['internalNodes'] = array_values(array_unique([...$manifest['internalNodes'], 'taskItem']));
    $options = new HtmlImportOptions(assetResolver: static fn(string $src): string => '12345678-1234-4234-8234-123456789012');
    $result = (new HtmlImportConverter($field, $manifest, $options, []))->convert($html);
    $text = static function(array $node) use (&$text): string {
        return ($node['text'] ?? '') . implode('', array_map($text, $node['content'] ?? []));
    };

    // The stored JSON is parsed again, with the upgrader, whenever it's loaded.
    $stored = (new \verbb\vizy\document\DocumentParser())->parse(json_decode($result->document()->toJson(), true), null, $field);
    $item = $stored->content()->nodes()[0]['content'][0];

    expect(array_map(static fn($diagnostic): string => $diagnostic->code, $result->diagnostics()))->toBe(['inlineImageMoved'])
        ->and($stored->toArray())->toBe($result->document()->toArray())
        ->and(array_column($item['content'], 'type'))->toBe($types)
        ->and($item['content'][0]['content'] ?? [])->toBe([])
        ->and(array_map($text, $item['content']))->toBe($texts)
        ->and($item['content'][1]['attrs']['alt'])->toBe('Photo');
})->with([
    'image paragraph' => ['<ul><li><p><img src="/photo.jpg" alt="Photo"></p></li></ul>', ['paragraph', 'image'], ['', '']],
    'linked logo' => ['<ul><li><a href="https://example.com/"><img src="/photo.jpg" alt="Photo"></a></li></ul>', ['paragraph', 'image'], ['', '']],
    'image followed by text' => ['<ol><li><p><img src="/photo.jpg" alt="Photo"> caption</p></li></ol>', ['paragraph', 'image', 'paragraph'], ['', '', 'caption']],
    'task item' => ['<ul data-type="taskList"><li data-type="taskItem" data-checked="false"><div><p><img src="/photo.jpg" alt="Photo"></p></div></li></ul>', ['paragraph', 'image'], ['', '']],
]);
