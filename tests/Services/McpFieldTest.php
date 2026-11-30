<?php

declare(strict_types=1);

use craft\base\InputSchemaFieldInterface;
use craft\base\McpOutputFieldInterface;
use craft\behaviors\CustomFieldBehavior;
use craft\controllers\McpController;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\AdminConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries as EntriesField;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\mcp\McpOutputContext;
use craft\mcp\schema\CustomFieldSchema;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Mcp\Exception\ToolCallException;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\integrations\mcp\InputSchemaField;
use verbb\vizy\integrations\mcp\McpOutputField;
use verbb\vizy\models\BlockType;

uses()->group('mcp');

beforeEach(function() {
    $this->identity = Craft::$app->getUser()->getIdentity();
    $this->controller = Craft::$app->controller;
});

afterEach(function() {
    Craft::$app->controller = $this->controller;
    Craft::$app->getUser()->setIdentity($this->identity ?? AssetSpikeFixture::ensureAdminUser());
    Vizy::$plugin->getContentBaselines()->clear();
});

function mcpSkipBeforeCraft512(): void
{
    if (!interface_exists(McpOutputFieldInterface::class)) {
        test()->markTestSkipped('MCP field output needs Craft 5.12.1 or later.');
    }
}

function mcpSavedField(object $field): object
{
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));
    CustomFieldBehavior::$fieldHandles[$field->handle] = true;

    return $field;
}

function mcpAdminCondition(): \craft\elements\conditions\users\UserCondition
{
    $condition = User::createCondition();
    $rule = new AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);

    return $condition;
}

/**
 * The shared Vizy field with one “Callout” Block Type holding a heading, a lightswitch, an
 * Entries field and an admin-only note, and an entry with prose, links and two Blocks.
 */
function mcpFixture(): array
{
    $suffix = StringHelper::randomString(5);
    $heading = mcpSavedField(new PlainText(['name' => 'Heading', 'handle' => 'mcpHeading' . $suffix]));
    $featured = mcpSavedField(new Lightswitch(['name' => 'Featured', 'handle' => 'mcpFeatured' . $suffix]));
    $related = mcpSavedField(new EntriesField(['name' => 'Related', 'handle' => 'mcpRelated' . $suffix]));
    $note = mcpSavedField(new PlainText(['name' => 'Legal Note', 'handle' => 'mcpNote' . $suffix]));

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Fields',
        'elements' => array_map(
            static fn($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid],
            [$heading, $featured, $related, $note],
        ),
    ])]);
    $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Callout', 'handle' => 'callout' . $suffix]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $type->getFieldLayout()->getCustomFieldElements()[3]->setEditCondition(mcpAdminCondition());
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    [$headingSlot, $featuredSlot, $relatedSlot, $noteSlot] = array_map(
        static fn($placement) => $placement->uid,
        $type->getFieldLayout()->getCustomFieldElements(),
    );

    $field = VizyFixtureFactory::vizyField();
    $field->richTextOnly = false;
    $field->blockTypePickerGroups = [['name' => 'Root', 'blockTypeUids' => [$type->uid]]];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $field = Craft::$app->getFields()->getFieldByUid($field->uid);

    $target = VizyFixtureFactory::entry('MCP target ' . $suffix);
    $asset = AssetSpikeFixture::createTempAsset('mcp-' . $suffix . '.txt');
    $owner = VizyFixtureFactory::entry('MCP owner ' . $suffix);

    // The entry type's layout keeps its own copy of the field, from before it changed.
    foreach ($owner->getFieldLayout()->getCustomFieldElements() as $placement) {
        $layoutField = $placement->getField();

        if ($layoutField instanceof VizyField && $layoutField->uid === $field->uid) {
            $layoutField->richTextOnly = false;
            $layoutField->blockTypePickerGroups = $field->blockTypePickerGroups;
        }
    }

    $blockUid = StringHelper::UUID();
    $disabledUid = StringHelper::UUID();
    $owner->setFieldValue($field->handle, [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Read our '],
                ['type' => 'text', 'text' => 'guide', 'marks' => [
                    ['type' => 'bold'],
                    ['type' => 'link', 'attrs' => ['type' => 'url', 'value' => 'https://example.com/guide', 'newWindow' => false]],
                ]],
                ['type' => 'text', 'text' => ', the '],
                ['type' => 'text', 'text' => 'target entry', 'marks' => [
                    ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'suffix' => '#top']],
                ]],
                ['type' => 'text', 'text' => ' and a '],
                ['type' => 'text', 'text' => 'file', 'marks' => [
                    ['type' => 'link', 'attrs' => ['type' => 'asset', 'targetUid' => $asset->uid]],
                ]],
            ]],
            ['type' => 'vizyBlock', 'attrs' => [
                'blockUid' => $blockUid,
                'blockTypeUid' => $type->uid,
                'enabled' => true,
                'fieldSlots' => [
                    $headingSlot => 'Hello from a block',
                    $featuredSlot => true,
                    $relatedSlot => [$target->id],
                    $noteSlot => 'Approved by legal',
                ],
            ]],
            ['type' => 'vizyBlock', 'attrs' => [
                'blockUid' => $disabledUid,
                'blockTypeUid' => $type->uid,
                'enabled' => false,
                'fieldSlots' => [$headingSlot => 'Hidden draft block'],
            ]],
        ],
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    $author = new User([
        'username' => 'mcp' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    $section = VizyFixtureFactory::section();
    // Earlier tests can add sites, and Craft checks the site of every entry the author reads or saves.
    // Craft only saves permissions it has registered, and it registered them before those sites existed.
    $permissions = Craft::$app->getUserPermissions();

    foreach (['_allPermissions', '_allPermissionNames'] as $property) {
        (new ReflectionProperty($permissions, $property))->setValue($permissions, null);
    }

    $permissions->saveUserPermissions($author->id, [
        'accessCp',
        ...array_map(static fn($site) => "editSite:$site->uid", Craft::$app->getSites()->getAllSites()),
        "viewEntries:$section->uid",
        "saveEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);
    $author = User::find()->id($author->id)->one();

    return [
        'admin' => AssetSpikeFixture::ensureAdminUser(),
        'author' => $author,
        'type' => $type,
        'field' => $field,
        'owner' => Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one(),
        'target' => $target,
        'asset' => $asset,
        'blockUid' => $blockUid,
        'disabledUid' => $disabledUid,
        'handles' => [
            'heading' => $heading->handle,
            'featured' => $featured->handle,
            'related' => $related->handle,
            'note' => $note->handle,
        ],
        'slots' => [
            'heading' => $headingSlot,
            'featured' => $featuredSlot,
            'related' => $relatedSlot,
            'note' => $noteSlot,
        ],
    ];
}

function mcpEntries(): \craft\mcp\elements\ElementAdapter
{
    return Craft::$app->get('mcp')->getElementAdapterRegistry()->find('entries');
}

function mcpRead(array $f, User $user): ?array
{
    Craft::$app->getUser()->setIdentity($user);
    $entry = Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();

    // Craft leaves out fields whose value is null, such as an empty Vizy field.
    return mcpEntries()->serialize($entry, [$f['field']->handle])[$f['field']->handle] ?? null;
}

/**
 * Turns a document read over MCP back into one the field accepts, as a client following the
 * input schema would: blocks swap `blockType` and `fields` for placement-keyed `fieldSlots`.
 */
function mcpWritable(array $f, array $document): array
{
    $slotsByHandle = array_combine(array_values($f['handles']), array_values($f['slots']));
    $strip = function(array $nodes) use (&$strip, $slotsByHandle): array {
        foreach ($nodes as &$node) {
            if ($node['type'] === 'vizyBlock') {
                $slots = [];

                foreach ($node['fields'] ?? [] as $handle => $value) {
                    $slots[$slotsByHandle[$handle]] = $value;
                }

                $node['attrs']['fieldSlots'] = $slots;
                unset($node['blockType'], $node['fields']);

                continue;
            }

            foreach ($node['marks'] ?? [] as $index => $mark) {
                unset($node['marks'][$index]['href'], $node['marks'][$index]['elementId']);
            }

            if (isset($node['content'])) {
                $node['content'] = $strip($node['content']);
            }
        }

        return $nodes;
    };
    $document['content'] = $strip($document['content']);

    return $document;
}

function mcpUpdate(array $f, User $user, ?array $document): Entry
{
    Craft::$app->getUser()->setIdentity($user);
    $controller = Craft::$app->controller;
    // Vizy recognises MCP writes by Craft's MCP controller, which runs the tool call.
    Craft::$app->controller = new McpController('mcp', Craft::$app);

    try {
        $entry = Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();
        mcpEntries()->update($entry, [], [$f['field']->handle => $document], $user);
    } finally {
        Craft::$app->controller = $controller;
    }

    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();
}

function mcpStoredBlock(array $f, Entry $entry, string $blockUid): ?array
{
    foreach ($entry->getFieldValue($f['field']->handle)->toArray()['content'] as $node) {
        if (($node['attrs']['blockUid'] ?? null) === $blockUid) {
            return $node['attrs'];
        }
    }

    return null;
}

it('implements Craft’s MCP field interfaces only where Craft has them', function() {
    $field = new VizyField();

    expect($field)->toBeInstanceOf(McpOutputField::class)
        ->and($field)->toBeInstanceOf(InputSchemaField::class)
        ->and($field instanceof McpOutputFieldInterface)->toBe(interface_exists(McpOutputFieldInterface::class))
        ->and($field instanceof InputSchemaFieldInterface)->toBe(interface_exists(InputSchemaFieldInterface::class));
});

it('reads prose with its marks and resolved links', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $value = mcpRead($f, $f['admin']);
    $text = $value['content'][0]['content'];

    expect($value['type'])->toBe('doc')
        ->and($value['attrs'])->toBe(['schemaVersion' => 2])
        ->and($value['content'][0]['type'])->toBe('paragraph')
        ->and(array_column($text, 'text'))->toBe(['Read our ', 'guide', ', the ', 'target entry', ' and a ', 'file'])
        ->and($text[1]['marks'][0])->toBe(['type' => 'bold'])
        ->and($text[1]['marks'][1]['href'])->toBe('https://example.com/guide')
        ->and($text[1]['marks'][1]['attrs']['value'])->toBe('https://example.com/guide')
        ->and($text[3]['marks'][0]['elementId'])->toBe($f['target']->id)
        ->and($text[3]['marks'][0]['href'])->toBe($f['target']->getUrl() . '#top')
        ->and($text[3]['marks'][0]['attrs']['targetUid'])->toBe($f['target']->uid);
});

it('reads Blocks by Block Type handle with field values keyed by handle', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $block = mcpRead($f, $f['admin'])['content'][1];

    expect($block['type'])->toBe('vizyBlock')
        ->and($block['blockType'])->toBe($f['type']->handle)
        ->and($block['attrs'])->toBe(['blockUid' => $f['blockUid'], 'blockTypeUid' => $f['type']->uid, 'enabled' => true])
        ->and($block['fields'][$f['handles']['heading']])->toBe('Hello from a block')
        ->and($block['fields'][$f['handles']['featured']])->toBeTrue()
        ->and($block['fields'][$f['handles']['related']])->toBe([$f['target']->id])
        ->and($block['fields'][$f['handles']['note']])->toBe('Approved by legal');
});

it('includes disabled Blocks for editors and leaves them out of public output', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $value = mcpRead($f, $f['admin']);

    expect($value['content'][2]['attrs']['enabled'])->toBeFalse()
        ->and($value['content'][2]['fields'][$f['handles']['heading']])->toBe('Hidden draft block');

    $public = $f['field']->getMcpValue(
        $f['owner']->getFieldValue($f['field']->handle),
        $f['owner'],
        new McpOutputContext(public: true),
    );

    expect(array_column(array_column($public['content'], 'attrs'), 'blockUid'))->toBe([$f['blockUid']]);
});

it('keeps links to elements the user can’t view without revealing them', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    // The author can view entries in the section, but not the asset's volume.
    $text = mcpRead($f, $f['author'])['content'][0]['content'];
    $stored = $f['owner']->getFieldValue($f['field']->handle)->toArray()['content'][0]['content'][5]['marks'][0];

    expect($text[3]['marks'][0]['elementId'])->toBe($f['target']->id)
        ->and($text[5]['marks'][0])->toBe($stored)
        ->and($stored['attrs']['targetUid'])->toBe($f['asset']->uid);

    $text = mcpRead($f, $f['admin'])['content'][0]['content'];

    expect($text[5]['marks'][0]['elementId'])->toBe($f['asset']->id);
});

it('describes each Block Type’s field slots in its input schema', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $schema = $f['field']->getInputSchema();
    $variant = collect($schema['properties']['content']['items']['anyOf'])
        ->first(fn(array $variant) => ($variant['properties']['attrs']['properties']['blockTypeUid']['const'] ?? null) === $f['type']->uid);
    $slots = $variant['properties']['attrs']['properties']['fieldSlots']['properties'];

    expect($schema['required'])->toBe(['type', 'attrs', 'content'])
        ->and($variant['title'])->toBe('Callout')
        ->and(array_keys($slots))->toBe(array_values($f['slots']))
        ->and($slots[$f['slots']['heading']]['description'])->toContain("`{$f['handles']['heading']}`")
        ->and($slots[$f['slots']['featured']]['type'])->toContain('boolean')
        ->and($slots[$f['slots']['related']]['type'])->toContain('array');
});

it('round-trips a document read over MCP through elements_update', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    $before = $f['owner']->getFieldValue($f['field']->handle)->toArray();

    $document = mcpWritable($f, mcpRead($f, $f['admin']));
    $saved = mcpUpdate($f, $f['admin'], $document);
    $after = $saved->getFieldValue($f['field']->handle)->toArray();

    // Sending back what was read changes nothing.
    expect($after['content'])->toBe($before['content']);

    $document['content'][0]['content'][0]['text'] = 'Please read our ';
    $document['content'][] = ['type' => 'vizyBlock', 'attrs' => [
        'blockUid' => $newUid = StringHelper::UUID(),
        'blockTypeUid' => $f['type']->uid,
        'enabled' => true,
        'fieldSlots' => [$f['slots']['heading'] => 'Added over MCP', $f['slots']['related'] => []],
    ]];
    $saved = mcpUpdate($f, $f['admin'], $document);
    $value = mcpRead($f, $f['admin']);

    expect($value['content'][0]['content'][0]['text'])->toBe('Please read our ')
        ->and($value['content'][0]['content'][1]['marks'][1]['href'])->toBe('https://example.com/guide')
        ->and($value['content'][1]['fields'][$f['handles']['related']])->toBe([$f['target']->id])
        ->and($value['content'][3]['attrs']['blockUid'])->toBe($newUid)
        ->and($value['content'][3]['fields'][$f['handles']['heading']])->toBe('Added over MCP')
        ->and(mcpStoredBlock($f, $saved, $f['disabledUid'])['enabled'])->toBeFalse();
});

it('clears the field when given null', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $saved = mcpUpdate($f, $f['admin'], null);

    expect($saved->getFieldValue($f['field']->handle)->isEmpty())->toBeTrue()
        ->and(mcpRead($f, $f['admin']))->toBeNull();
});

it('rejects documents that don’t match the input schema', function(Closure $change, string $message) {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    Craft::$app->getUser()->setIdentity($f['admin']);
    $document = $change($f, mcpRead($f, $f['admin']));

    expect(fn() => (new CustomFieldSchema())->prepareValues($f['owner'], [$f['field']->handle => $document]))
        ->toThrow(ToolCallException::class, $message);
})->with([
    'a Block as it was read' => [fn(array $f, array $document) => $document, 'Invalid fields'],
    'a read-only link href' => [function(array $f, array $document) {
        $document = mcpWritable($f, $document);
        $document['content'][0]['content'][1]['marks'][1]['href'] = 'https://example.com/guide';

        return $document;
    }, 'Invalid fields'],
    'an unknown field slot' => [function(array $f, array $document) {
        $document = mcpWritable($f, $document);
        $document['content'][1]['attrs']['fieldSlots'][StringHelper::UUID()] = 'Stray';

        return $document;
    }, 'Invalid fields'],
    'a Block Type the field doesn’t allow' => [function(array $f, array $document) {
        $document = mcpWritable($f, $document);
        $document['content'][1]['attrs']['blockTypeUid'] = StringHelper::UUID();

        return $document;
    }, 'Invalid fields'],
    'a missing schema version' => [function(array $f, array $document) {
        $document = mcpWritable($f, $document);
        unset($document['attrs']);

        return $document;
    }, 'Invalid fields'],
]);

it('accepts empty attrs and field slots sent as JSON objects', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    Craft::$app->getUser()->setIdentity($f['admin']);

    // JSON decoding turns `{}` into `[]`, which Craft converts back by following the schema.
    $document = ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'paragraph', 'attrs' => [], 'content' => [['type' => 'text', 'text' => 'Plain']]],
        ['type' => 'vizyBlock', 'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $f['type']->uid,
            'enabled' => true,
            'fieldSlots' => [],
        ]],
    ]];

    expect((new CustomFieldSchema())->prepareValues($f['owner'], [$f['field']->handle => $document]))
        ->toHaveKey($f['field']->handle);
});

it('keeps Block fields the user can’t edit at their stored values over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $document = mcpWritable($f, mcpRead($f, $f['author']));
    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['note']] = 'Tampered';
    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['heading']] = 'Changed by the author';
    $saved = mcpUpdate($f, $f['author'], $document);
    $slots = mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'];

    expect($slots[$f['slots']['note']])->toBe('Approved by legal')
        ->and($slots[$f['slots']['heading']])->toBe('Changed by the author');

    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['note']] = 'Changed by an admin';
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['note']])->toBe('Changed by an admin');
});

it('leaves values set from PHP outside MCP unfiltered', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    Craft::$app->getUser()->setIdentity($f['author']);

    $entry = Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();
    $document = $entry->getFieldValue($f['field']->handle)->toArray();
    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['note']] = 'Set by a migration';
    $entry->setFieldValue($f['field']->handle, $document);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    $saved = Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['note']])->toBe('Set by a migration');
});

it('reads Matrix rows in Blocks as nested entries and keeps them when the Block is sent back', function() {
    mcpSkipBeforeCraft512();
    $admin = AssetSpikeFixture::ensureAdminUser();
    Craft::$app->getUser()->setIdentity($admin);
    $fixture = new MatrixSupportFixture();
    $blockUid = StringHelper::UUID();
    $owner = $fixture->save([$fixture->block($blockUid, $fixture->payload(['First row', 'Second row']))]);
    $handle = $fixture->field->handle;
    $rowIds = array_map(fn(Entry $row) => $row->id, $fixture->rows($blockUid));

    $value = mcpEntries()->serialize($owner, [$handle])[$handle];
    $rows = $value['content'][0]['fields'][$fixture->matrix->handle];

    expect(array_column($rows, 'id'))->toBe($rowIds)
        ->and($rows[0][$fixture->text->handle] ?? null)->toBe('First row');

    // Matrix fields aren't part of `fieldSlots`, so the Block is sent back without them.
    $block = $value['content'][0];
    $block['attrs']['fieldSlots'] = [];
    unset($block['blockType'], $block['fields']);
    $value['content'][0] = $block;
    Craft::$app->controller = new McpController('mcp', Craft::$app);

    try {
        mcpEntries()->update($fixture->reload($owner), [], [$handle => $value], $admin);
    } finally {
        Craft::$app->controller = $this->controller;
    }

    Vizy::$plugin->getContentBaselines()->clear();
    $rows = $fixture->rows($blockUid, $owner);

    expect(array_map(fn(Entry $row) => $row->id, $rows))->toBe($rowIds)
        ->and(array_map(fn(Entry $row) => $row->getFieldValue($fixture->text->handle), $rows))->toBe(['First row', 'Second row']);
});
