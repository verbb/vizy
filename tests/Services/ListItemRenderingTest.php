<?php

declare(strict_types=1);

use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\View;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\DocumentSerializer;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\events\ModifyRenderedNodeEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\gql\GqlNode;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\legacy\Vizy3DocumentAdapter;
use verbb\vizy\nodes\ListItem;
use verbb\vizy\nodes\Paragraph;
use verbb\vizy\Vizy;
use yii\base\Event;

/**
 * List items are output without the paragraph TipTap needs inside them. Vizy 3 did this by changing
 * the nodes themselves, so a later save could store items without a paragraph, which the editor
 * couldn't open or edit (#205, #231, #351). Rendering must never change what is stored.
 */
function listItemCases(): array
{
    $cases = Json::decode(file_get_contents(dirname(__DIR__) . '/Fixtures/list-items.json'));

    return array_combine(array_column($cases, 'name'), array_map(static fn(array $case): array => [$case], $cases));
}

function listItemData(array $content): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => $content];
}

function listItemDocument(array $content, array $fieldConfig = []): VizyDocument
{
    return (new DocumentParser())->parse(listItemData($content), null, new VizyField($fieldConfig));
}

function listItemParagraph(string $text = '', array $attrs = []): array
{
    return array_filter([
        'type' => 'paragraph',
        'attrs' => $attrs,
        'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
    ]);
}

function listItemList(array ...$items): array
{
    return ['type' => 'bulletList', 'content' => array_map(static fn(array $content): array => [
        'type' => 'listItem',
        'content' => $content,
    ], $items)];
}

/** Leaves out what an importer or parser adds to a node without changing its content. */
function listItemComparable(array $nodes): array
{
    return array_map(static function(array $node): array {
        $node['content'] = listItemComparable($node['content'] ?? []);
        ksort($node);

        return array_filter($node, static fn(mixed $value): bool => $value !== []);
    }, $nodes);
}

function listItemStored(Entry $entry): array
{
    $content = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
        ->scalar();
    $content = is_string($content) ? Json::decode($content) : $content;
    $value = $content[FieldPlacements::uid($entry, VizyFixtureFactory::vizyField())];

    return is_string($value) ? Json::decode($value) : $value;
}

/** Checks the grammar TipTap uses for a list item, which is a paragraph and then any blocks. */
function expectListItemsStartWithParagraph(array $nodes): int
{
    $count = 0;

    foreach ($nodes as $node) {
        if (($node['type'] ?? null) === 'listItem') {
            $count++;
            expect($node['content'][0]['type'] ?? null)->toBe('paragraph')
                ->and(array_intersect(array_column($node['content'], 'type'), ['text', 'hardBreak']))->toBe([]);
        }

        $count += expectListItemsStartWithParagraph($node['content'] ?? []);
    }

    return $count;
}

it('renders list items without changing the document', function(array $case) {
    $data = listItemData($case['content']);
    $document = (new DocumentParser())->parse($data, null, new VizyField());
    $before = $document->toArray();

    expect((string)$document->render())->toBe($case['html'])
        ->and((string)$document->render())->toBe($case['html'])
        ->and($document->toArray())->toBe($before)
        ->and((new DocumentSerializer())->serialize($document))->toBe($data);
})->with(listItemCases());

it('stores the same content when an element is saved after rendering', function(array $case) {
    $field = VizyFixtureFactory::vizyField();
    $entry = VizyFixtureFactory::entry('List items ' . StringHelper::randomString(8), Json::encode(listItemData($case['content'])));
    $stored = listItemStored($entry);
    expect(expectListItemsStartWithParagraph($stored['content']))->toBeGreaterThan(0);

    // Vizy 3 lost the paragraph when a console, queue or front-end request rendered and then saved.
    for ($save = 0; $save < 3; $save++) {
        $loaded = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
        $value = $loaded->getFieldValue($field->handle);
        expect((string)$value->render())->toBe($case['html']);

        foreach ($value->query()->all() as $node) {
            (string)$node->renderHtml();
        }

        $loaded->setFieldValue($field->handle, $save === 1 ? $value->toArray() : $value);
        expect(Craft::$app->getElements()->saveElement($loaded))->toBeTrue()
            ->and(listItemStored($entry))->toBe($stored);
    }

    $copy = Craft::$app->getElements()->duplicateElement($loaded, ['title' => 'Copy', 'slug' => 'copy-' . StringHelper::randomString(8)]);
    expect(listItemStored($copy))->toBe($stored);
})->with(listItemCases());

it('imports the rendered HTML back to the same list items', function(array $case) {
    if (!$case['parsesBack']) {
        $this->markTestSkipped('Alignment isn’t read from HTML classes.');
    }

    $result = Vizy::$plugin->getHtmlImporter()->convert($case['html'], VizyFixtureFactory::vizyField());
    $nodes = $result->document()->content()->nodes();
    expectListItemsStartWithParagraph($nodes);

    expect(listItemComparable($nodes))->toBe(listItemComparable($case['content']))
        ->and((string)$result->document()->render())->toBe($case['html']);
})->with(listItemCases());

it('opens and renders list items that Vizy 3 damaged', function(array $item, string $html) {
    $field = VizyFixtureFactory::vizyField();
    $upgraded = (new Vizy3DocumentAdapter())->convert([['type' => 'bulletList', 'content' => [$item]]], []);
    $entry = VizyFixtureFactory::entry('Damaged list ' . StringHelper::randomString(8), Json::encode($upgraded));
    $document = $entry->getFieldValue($field->handle);

    expect((string)$document->render())->toBe("<ul>{$html}</ul>")
        ->and(expectListItemsStartWithParagraph($document->toArray()['content']))->toBeGreaterThan(0)
        ->and(expectListItemsStartWithParagraph(listItemStored($entry)['content']))->toBeGreaterThan(0);
})->with([
    'bare text' => [['type' => 'listItem', 'content' => [['type' => 'text', 'text' => 'One']]], '<li>One</li>'],
    'bare text with marks' => [['type' => 'listItem', 'content' => [['type' => 'text', 'text' => 'One '], ['type' => 'text', 'text' => 'two', 'marks' => [['type' => 'bold']]]]], '<li>One <strong>two</strong></li>'],
    'bare text and a nested list' => [['type' => 'listItem', 'content' => [['type' => 'text', 'text' => 'One'], listItemList([listItemParagraph('Two')])]], '<li>One<ul><li>Two</li></ul></li>'],
    'an old node name' => [['type' => 'list_item', 'content' => [listItemParagraph('One')]], '<li>One</li>'],
    'a null child' => [['type' => 'listItem', 'content' => [null], 'text' => ''], '<li></li>'],
    'no content' => [['type' => 'listItem'], '<li></li>'],
    'empty text on the item' => [['type' => 'listItem', 'content' => [listItemParagraph('One')], 'text' => ''], '<li>One</li>'],
]);

it('renders stored list items that contain null children', function() {
    $document = VizyDocument::fromCanonicalData(listItemData([listItemList(
        [listItemParagraph('One'), null],
        [null, listItemParagraph('Two')],
        [null],
        [],
    )]));

    expect((string)$document->render())->toBe('<ul><li>One</li><li>Two</li><li></li><li></li></ul>');
});

it('ignores trimmed paragraphs when choosing whether to output the tag', function() {
    $content = [listItemList(
        [listItemParagraph('One'), listItemParagraph()],
        [listItemParagraph(), listItemParagraph(' ')],
        [listItemParagraph('Two'), listItemParagraph(), listItemParagraph('Three')],
    )];

    expect((string)listItemDocument($content, ['trimEmptyParagraphs' => true])->render())
        ->toBe('<ul><li>One</li><li><p></p></li><li><p>Two</p><p>Three</p></li></ul>')
        ->and((string)listItemDocument($content, ['trimEmptyParagraphs' => false])->render())
        ->toBe('<ul><li><p>One</p><p></p></li><li><p></p><p> </p></li><li><p>Two</p><p></p><p>Three</p></li></ul>');
});

it('keeps the paragraph tag beside anything other than a nested list', function(array $sibling, string $html) {
    $document = VizyDocument::fromCanonicalData(listItemData([listItemList([listItemParagraph('One'), $sibling])]));

    expect((string)$document->render())->toBe("<ul><li><p>One</p>{$html}</li></ul>");
})->with([
    'divider' => [['type' => 'horizontalRule'], '<hr>'],
    'quote' => [['type' => 'blockquote', 'content' => [listItemParagraph('Two')]], '<blockquote><p>Two</p></blockquote>'],
    'code block' => [['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => 'Two']]], '<pre><code>Two</code></pre>'],
    'stray text' => [['type' => 'text', 'text' => 'Two'], 'Two'],
    'image without an asset' => [['type' => 'image', 'attrs' => ['assetUid' => StringHelper::UUID()]], ''],
    'block without a type' => [['type' => 'vizyBlock', 'attrs' => ['blockUid' => StringHelper::UUID(), 'blockTypeUid' => StringHelper::UUID(), 'enabled' => true, 'fieldSlots' => []]], ''],
    'unknown node' => [['type' => 'removedPluginNode'], ''],
]);

it('keeps the paragraph tag when it has something to output', function(array $attrs, string $html) {
    $document = VizyDocument::fromCanonicalData(listItemData([listItemList([listItemParagraph('One', $attrs)])]));

    expect((string)$document->render())->toBe("<ul><li>{$html}</li></ul>");
})->with([
    'alignment' => [['textAlign' => 'right'], '<p class="text-right">One</p>'],
    'a class from Vizy 3' => [['class' => 'intro'], '<p class="intro">One</p>'],
    'an ID from Vizy 3' => [['id' => 'start'], '<p id="start">One</p>'],
    'an empty class' => [['class' => ''], 'One'],
    'default alignment' => [['textAlign' => 'start'], 'One'],
    'no alignment' => [['textAlign' => null], 'One'],
]);

it('keeps the paragraph tag when unknown content leaves nothing before a nested list', function() {
    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'removedInlineNode']]];
    $document = VizyDocument::fromCanonicalData(listItemData([listItemList([$paragraph, listItemList([listItemParagraph('Two')])])]));

    expect((string)$document->render())->toBe('<ul><li><p></p><ul><li>Two</li></ul></li></ul>');
});

it('keeps paragraphs in task items, footnotes and converted content', function() {
    $uid = StringHelper::UUID();
    $document = listItemDocument([
        ['type' => 'taskList', 'content' => [['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [
            listItemParagraph('Task'),
            listItemList([listItemParagraph('Nested')]),
        ]]]],
        ['type' => 'paragraph', 'content' => [['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid, 'fallbackText' => 'Source']]]],
        listItemList([listItemParagraph('Item')]),
        ['type' => 'footnoteList', 'content' => [['type' => 'footnoteItem', 'attrs' => ['footnoteUid' => $uid], 'content' => [listItemParagraph('Note')]]]],
    ]);

    expect((string)$document->render())->toContain('<div><p>Task</p><ul><li>Nested</li></ul></div>', '<li>Item</li>', '<p>Note</p>')
        ->and(Vizy::$plugin->getRenderer()->renderPortableDocument($document))
        ->toContain('<p>Task</p>', '<li><p>Nested</p></li>', '<li><p>Item</p></li>', '<p>Note</p>');
});

it('returns the same list HTML for GraphQL nodes and keeps their raw paragraphs', function() {
    $list = listItemList([listItemParagraph('One'), listItemList([listItemParagraph('Two')])]);
    $document = listItemDocument([$list]);
    $node = GqlNode::fromRaw($document, $list, 'content.0');
    $item = $node->children()[0];
    $paragraph = $item->children()[0];
    $html = static fn(GqlNode $node): string => (string)Vizy::$plugin->getRenderer()->renderNode($node->document(), $node->node());

    expect($html($node))->toBe((string)$document->render())
        ->and($html($item))->toBe('<li>One<ul><li>Two</li></ul></li>')
        // Selected on its own, the paragraph is still a paragraph.
        ->and($html($paragraph))->toBe('<p>One</p>')
        ->and($item->node())->toBe($list['content'][0])
        ->and($paragraph->type())->toBe('paragraph');
});

it('passes the unwrapped content to list item templates and events', function() {
    $view = Craft::$app->getView();
    $settings = Vizy::$plugin->getSettings();
    [$mode, $path, $renderPath] = [$view->getTemplateMode(), $view->getTemplatesPath(), $settings->renderTemplatesPath];
    $templates = sys_get_temp_dir() . '/vizy-list-items-' . StringHelper::randomString(6);
    FileHelper::writeToFile("{$templates}/_vizy/nodes/listItem.twig", '<li class="item">{{ content }}</li>');
    FileHelper::writeToFile("{$templates}/_vizy/nodes/paragraph.twig", '<p class="prose">{{ content }}</p>');
    // The template given to people who needed this before Vizy did it.
    FileHelper::writeToFile("{$templates}/workaround.twig", <<<'TWIG'
        {%- set paragraphs = node.content|filter(child => child.type == 'paragraph') -%}
        <li>{{ (paragraphs|length == 1 ? content|replace('/^<p[^>]*>(.*?)<\\/p>/s', '$1') : content)|raw }}</li>
        TWIG);

    $items = [];
    $paragraphs = 0;
    $onItem = static function(ModifyRenderedNodeEvent $event) use (&$items): void {
        $items[] = $event->renderedNode;
    };
    $onParagraph = static function() use (&$paragraphs): void {
        $paragraphs++;
    };
    Event::on(ListItem::class, ListItem::EVENT_MODIFY_RENDERED_NODE, $onItem);
    Event::on(Paragraph::class, Paragraph::EVENT_MODIFY_RENDERED_NODE, $onParagraph);

    try {
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $view->setTemplatesPath($templates);
        $document = listItemDocument([listItemParagraph('Intro'), listItemList([listItemParagraph('One')], [listItemParagraph('Two'), listItemParagraph('Three')])]);

        expect((string)$document->render())->toBe('<p>Intro</p><ul><li>One</li><li><p>Two</p><p>Three</p></li></ul>')
            ->and($items)->toBe(['<li>One</li>', '<li><p>Two</p><p>Three</p></li>'])
            ->and($paragraphs)->toBe(3)
            ->and((string)$document->render(['nodeTemplates' => ['listItem' => 'workaround']]))
            ->toBe('<p>Intro</p><ul><li>One</li><li><p>Two</p><p>Three</p></li></ul>');

        $settings->renderTemplatesPath = '_vizy';
        expect((string)$document->render())
            ->toBe('<p class="prose">Intro</p><ul><li class="item">One</li><li class="item"><p class="prose">Two</p><p class="prose">Three</p></li></ul>');
    } finally {
        Event::off(ListItem::class, ListItem::EVENT_MODIFY_RENDERED_NODE, $onItem);
        Event::off(Paragraph::class, Paragraph::EVENT_MODIFY_RENDERED_NODE, $onParagraph);
        $settings->renderTemplatesPath = $renderPath;
        $view->setTemplatesPath($path);
        $view->setTemplateMode($mode);
        FileHelper::removeDirectory($templates);
    }
});
