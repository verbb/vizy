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
use craft\fields\Date;
use craft\fields\Entries as EntriesField;
use craft\fields\Json as JsonField;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mcp\McpOutputContext;
use craft\mcp\schema\CustomFieldSchema;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Mcp\Exception\ToolCallException;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use Tests\Support\WebControllerHarness;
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

/**
 * The shared Vizy field with one Block Type holding a JSON field, a Date field that shows its
 * time zone and a Plain Text field, and an entry with one empty Block of that type.
 */
function mcpValuesFixture(): array
{
    $suffix = StringHelper::randomString(5);
    $json = mcpSavedField(new JsonField(['name' => 'Data', 'handle' => 'mcpData' . $suffix]));
    $starts = mcpSavedField(new Date([
        'name' => 'Starts',
        'handle' => 'mcpStarts' . $suffix,
        'showDate' => true,
        'showTime' => true,
        'showTimeZone' => true,
    ]));
    $label = mcpSavedField(new PlainText(['name' => 'Label', 'handle' => 'mcpLabel' . $suffix]));

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Fields',
        'elements' => array_map(
            static fn($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid],
            [$json, $starts, $label],
        ),
    ])]);
    $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Values', 'handle' => 'values' . $suffix]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    [$jsonSlot, $startsSlot, $labelSlot] = array_map(
        static fn($placement) => $placement->uid,
        $type->getFieldLayout()->getCustomFieldElements(),
    );

    $field = VizyFixtureFactory::vizyField();
    $field->richTextOnly = false;
    $field->blockTypePickerGroups = [['name' => 'Root', 'blockTypeUids' => [$type->uid]]];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $field = Craft::$app->getFields()->getFieldByUid($field->uid);
    $owner = VizyFixtureFactory::entry('MCP values ' . $suffix);

    // The entry type's layout keeps its own copy of the field, from before it changed.
    foreach ($owner->getFieldLayout()->getCustomFieldElements() as $placement) {
        $layoutField = $placement->getField();

        if ($layoutField instanceof VizyField && $layoutField->uid === $field->uid) {
            $layoutField->richTextOnly = false;
            $layoutField->blockTypePickerGroups = $field->blockTypePickerGroups;
        }
    }

    $f = [
        'admin' => AssetSpikeFixture::ensureAdminUser(),
        'type' => $type,
        'field' => $field,
        'owner' => $owner,
        'blockUid' => StringHelper::UUID(),
        'handles' => ['json' => $json->handle, 'starts' => $starts->handle, 'label' => $label->handle],
        'slots' => ['json' => $jsonSlot, 'starts' => $startsSlot, 'label' => $labelSlot],
    ];
    $owner->setFieldValue($field->handle, mcpValuesDocument($f, []));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $f['owner'] = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one();

    return $f;
}

function mcpValuesDocument(array $f, array $fieldSlots): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'vizyBlock', 'attrs' => [
            'blockUid' => $f['blockUid'],
            'blockTypeUid' => $f['type']->uid,
            'enabled' => true,
            'fieldSlots' => $fieldSlots,
        ]],
    ]];
}

function mcpValuesBlockValue(array $f, Entry $entry, string $key): mixed
{
    $document = $entry->getFieldValue($f['field']->handle);

    return $document->blockElement($document->blocks()[0])->getFieldValue($f['handles'][$key]);
}

/**
 * Saves the Block's Show Time Zone date as the control panel posts 10:00 AM on 18 Nov 2026 in Asia/Tokyo.
 */
function mcpValuesSaveTokyoDate(array $f, array $fieldSlots = []): Entry
{
    $owner = Entry::find()->id($f['owner']->id)->siteId($f['owner']->siteId)->status(null)->one();
    $owner->setFieldValue($f['field']->handle, mcpValuesDocument($f, [
        ...$fieldSlots,
        $f['slots']['starts'] => ['date' => '11/18/2026', 'locale' => 'en-US', 'time' => '10:00 AM', 'timezone' => 'Asia/Tokyo'],
    ]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one();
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
 * Turns a document read over MCP into the stored form, with Block values in `attrs.fieldSlots`
 * keyed by placement UID, which clients can also send.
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

it('describes each Block Type’s fields by handle and placement UID in its input schema', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    $schema = $f['field']->getInputSchema();
    $variant = collect($schema['properties']['content']['items']['anyOf'])
        ->first(fn(array $variant) => ($variant['properties']['attrs']['properties']['blockTypeUid']['const'] ?? null) === $f['type']->uid);
    $fields = $variant['properties']['fields']['properties'];
    $slots = $variant['properties']['attrs']['properties']['fieldSlots']['properties'];

    expect($schema['required'])->toBe(['type', 'attrs', 'content'])
        ->and($variant['title'])->toBe('Callout')
        ->and(array_keys($fields))->toBe(array_values($f['handles']))
        ->and($fields[$f['handles']['heading']]['title'])->toBe('Heading')
        ->and($fields[$f['handles']['featured']]['type'])->toContain('boolean')
        ->and($fields[$f['handles']['related']]['type'])->toContain('array')
        ->and(array_keys($slots))->toBe(array_values($f['slots']))
        ->and($slots[$f['slots']['heading']]['description'])->toContain("`{$f['handles']['heading']}`");
});

it('round-trips a document read over MCP through elements_update, keyed by handle', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    $before = $f['owner']->getFieldValue($f['field']->handle)->toArray();

    // Sending back exactly what was read changes nothing.
    $document = mcpRead($f, $f['admin']);
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect($saved->getFieldValue($f['field']->handle)->toArray()['content'])->toBe($before['content']);

    $document['content'][0]['content'][0]['text'] = 'Please read our ';
    $document['content'][1]['fields'][$f['handles']['heading']] = 'Edited by handle';
    $document['content'][] = [
        'type' => 'vizyBlock',
        'attrs' => ['blockUid' => $newUid = StringHelper::UUID(), 'blockTypeUid' => $f['type']->uid, 'enabled' => true],
        'blockType' => $f['type']->handle,
        'fields' => [$f['handles']['heading'] => 'Added over MCP', $f['handles']['related'] => []],
    ];
    $saved = mcpUpdate($f, $f['admin'], $document);
    $value = mcpRead($f, $f['admin']);

    expect($value['content'][0]['content'][0]['text'])->toBe('Please read our ')
        ->and($value['content'][0]['content'][1]['marks'][1]['href'])->toBe('https://example.com/guide')
        ->and($value['content'][1]['fields'][$f['handles']['heading']])->toBe('Edited by handle')
        ->and($value['content'][1]['fields'][$f['handles']['related']])->toBe([$f['target']->id])
        ->and($value['content'][1]['fields'][$f['handles']['note']])->toBe('Approved by legal')
        ->and($value['content'][3]['attrs']['blockUid'])->toBe($newUid)
        ->and($value['content'][3]['fields'][$f['handles']['heading']])->toBe('Added over MCP')
        ->and(mcpStoredBlock($f, $saved, $f['disabledUid'])['enabled'])->toBeFalse()
        ->and(mcpStoredBlock($f, $saved, $newUid)['fieldSlots'][$f['slots']['heading']])->toBe('Added over MCP');
});

it('still saves Block values keyed by placement UID', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    $before = $f['owner']->getFieldValue($f['field']->handle)->toArray();

    $document = mcpWritable($f, mcpRead($f, $f['admin']));
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect($saved->getFieldValue($f['field']->handle)->toArray()['content'])->toBe($before['content']);

    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['heading']] = 'Edited by placement UID';
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['heading']])->toBe('Edited by placement UID');
});

it('explains why a Block’s values can’t be saved', function(Closure $change, string $message) {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    $document = $change($f, mcpRead($f, $f['admin']));

    expect(fn() => mcpUpdate($f, $f['admin'], $document))->toThrow(ToolCallException::class, $message);
})->with([
    'an unknown handle' => [function(array $f, array $document) {
        $document['content'][1]['fields']['headng'] = 'Typo';

        return $document;
    }, 'has no field with the handle `headng` that can be set'],
    'values in fields and fieldSlots' => [function(array $f, array $document) {
        $document['content'][1]['attrs']['fieldSlots'] = [$f['slots']['heading'] => 'Twice'];

        return $document;
    }, 'has both `fields` and `attrs.fieldSlots`'],
    'a different blockType' => [function(array $f, array $document) {
        $document['content'][1]['blockType'] = 'somethingElse';

        return $document;
    }, 'Change `blockTypeUid` to change a block’s type'],
]);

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
    'an unknown property on a block' => [function(array $f, array $document) {
        $document['content'][1]['values'] = [];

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

it('accepts documents as they were read', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();
    Craft::$app->getUser()->setIdentity($f['admin']);
    $document = mcpRead($f, $f['admin']);

    expect((new CustomFieldSchema())->prepareValues($f['owner'], [$f['field']->handle => $document]))
        ->toBe([$f['field']->handle => $document]);
});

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
        ['type' => 'vizyBlock', 'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $f['type']->uid,
            'enabled' => true,
        ], 'fields' => []],
    ]];

    expect((new CustomFieldSchema())->prepareValues($f['owner'], [$f['field']->handle => $document]))
        ->toHaveKey($f['field']->handle);
});

it('keeps Block fields the user can’t edit at their stored values over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpFixture();

    // Values keyed by handle are filtered once they're keyed by placement UID.
    $document = mcpRead($f, $f['author']);
    $document['content'][1]['fields'][$f['handles']['note']] = 'Tampered';
    $document['content'][1]['fields'][$f['handles']['heading']] = 'Changed by the author';
    $saved = mcpUpdate($f, $f['author'], $document);
    $slots = mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'];

    expect($slots[$f['slots']['note']])->toBe('Approved by legal')
        ->and($slots[$f['slots']['heading']])->toBe('Changed by the author');

    $document = mcpWritable($f, mcpRead($f, $f['author']));
    $document['content'][1]['attrs']['fieldSlots'][$f['slots']['note']] = 'Tampered by UID';
    $saved = mcpUpdate($f, $f['author'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['note']])->toBe('Approved by legal');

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

    // The Block goes back as it was read. Its Matrix rows can't be set this way, so they're kept.
    $value['content'][0]['fields'][$fixture->matrix->handle] = [];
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

it('saves JSON field values in Blocks over MCP as they were sent', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();

    // A JSON field accepts any value over MCP, including a JSON string.
    foreach (['1.10', '123', 'hello', '{"kept":"text"}', ['enabled' => true, 'literal' => '{"kept":"string"}'], [1, 2]] as $value) {
        $saved = mcpUpdate($f, $f['admin'], mcpValuesDocument($f, [$f['slots']['json'] => $value]));

        expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['json']] ?? null)->toBe($value)
            ->and(mcpValuesBlockValue($f, $saved, 'json')?->getValue())->toBe($value)
            ->and(mcpRead($f, $f['admin'])['content'][0]['fields'][$f['handles']['json']] ?? null)->toBe($value);
    }
});

it('keeps emoji shortcodes in Plain Text fields in Blocks over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $text = 'Use :smile: to react, Size:m:Blue';

    $saved = mcpUpdate($f, $f['admin'], mcpValuesDocument($f, [$f['slots']['label'] => $text]));

    expect(mcpValuesBlockValue($f, $saved, 'label'))->toBe($text)
        ->and(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['label']])->toBe('Use \\:smile\\: to react, Size\\:m\\:Blue');

    // Sending back what was read keeps the text, as Craft reads Plain Text in its stored form.
    $read = mcpRead($f, $f['admin'])['content'][0]['fields'][$f['handles']['label']];
    $saved = mcpUpdate($f, $f['admin'], mcpValuesDocument($f, [$f['slots']['label'] => $read]));

    expect(mcpValuesBlockValue($f, $saved, 'label'))->toBe($text);
});

it('reads Date fields that show their time zone in Blocks over MCP in that zone', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $owner = $f['owner'];
    $owner->setFieldValue($f['field']->handle, mcpValuesDocument($f, [
        $f['slots']['starts'] => ['date' => '11/18/2026', 'locale' => 'en-US', 'time' => '10:00 AM', 'timezone' => 'Asia/Tokyo'],
    ]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $saved = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one();

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe(['date' => '2026-11-18 01:00:00', 'tz' => 'Asia/Tokyo'])
        ->and(mcpRead($f, $f['admin'])['content'][0]['fields'][$f['handles']['starts']])->toBe('2026-11-18T10:00:00+09:00');

    // A date written over MCP keeps its moment in time. Craft reads its UTC offset into the system
    // time zone, as it does for an entry's own Date field.
    $saved = mcpUpdate($f, $f['admin'], mcpValuesDocument($f, [$f['slots']['starts'] => '2026-11-20T09:30:00+09:00']));
    $read = mcpRead($f, $f['admin'])['content'][0]['fields'][$f['handles']['starts']];

    expect(mcpValuesBlockValue($f, $saved, 'starts')->getTimestamp())->toBe((new DateTime('2026-11-20T09:30:00+09:00'))->getTimestamp())
        ->and((new DateTime($read))->getTimestamp())->toBe((new DateTime('2026-11-20T09:30:00+09:00'))->getTimestamp())
        ->and(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toHaveKeys(['date', 'tz']);
});

it('keeps the time zone of Block dates sent back unchanged over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $tokyo = ['date' => '2026-11-18 01:00:00', 'tz' => 'Asia/Tokyo'];
    mcpValuesSaveTokyoDate($f, [$f['slots']['label'] => 'Launch']);

    // MCP reads the date as an ISO-8601 string, which can't name its zone.
    $document = mcpWritable($f, mcpRead($f, $f['admin']));
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe($tokyo)
        ->and(mcpValuesBlockValue($f, $saved, 'starts')->format('Y-m-d H:i e'))->toBe('2026-11-18 10:00 Asia/Tokyo');

    $document['content'][0]['attrs']['fieldSlots'][$f['slots']['label']] = 'Launch party';
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe($tokyo)
        ->and(mcpValuesBlockValue($f, $saved, 'label'))->toBe('Launch party');

    // A different moment is saved as sent, in the system time zone as for an entry's own Date field.
    $document['content'][0]['attrs']['fieldSlots'][$f['slots']['starts']] = '2026-11-20T09:30:00+09:00';
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe(['date' => '2026-11-20 00:30:00', 'tz' => 'UTC']);
});

it('lets a control panel save change the time zone of a Block date', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $entry = mcpValuesSaveTokyoDate($f);
    Craft::$app->getUser()->setIdentity($f['admin']);

    // The same moment in another zone.
    $document = $entry->getFieldValue($f['field']->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($entry, $f['field']);
    $document['content'][0]['attrs']['fieldSlots'][$f['slots']['starts']] = ['date' => '11/18/2026', 'locale' => 'en-US', 'time' => '1:00 AM', 'timezone' => 'Europe/London'];
    WebControllerHarness::beginWebRequest(['fields' => [$f['field']->handle => Json::encode($document)]], ensureAdmin: false);

    try {
        $entry->setFieldValuesFromRequest('fields');
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
    } finally {
        WebControllerHarness::endWebRequest();
    }

    Vizy::$plugin->getContentBaselines()->clear();
    $saved = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe(['date' => '2026-11-18 01:00:00', 'tz' => 'Europe/London']);
});

it('keeps emoji shortcodes in Plain Text fields in Blocks sent by handle over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $text = 'Use :smile: to react, Size:m:Blue';
    $document = mcpValuesDocument($f, []);
    unset($document['content'][0]['attrs']['fieldSlots']);
    $document['content'][0]['fields'] = [$f['handles']['label'] => $text];

    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpValuesBlockValue($f, $saved, 'label'))->toBe($text)
        ->and(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['label']])->toBe('Use \\:smile\\: to react, Size\\:m\\:Blue');

    // Sending back exactly what was read keeps the text.
    $saved = mcpUpdate($f, $f['admin'], mcpRead($f, $f['admin']));

    expect(mcpValuesBlockValue($f, $saved, 'label'))->toBe($text);
});

it('keeps the time zone of Block dates sent back by handle over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpValuesFixture();
    $tokyo = ['date' => '2026-11-18 01:00:00', 'tz' => 'Asia/Tokyo'];
    mcpValuesSaveTokyoDate($f, [$f['slots']['label'] => 'Launch']);

    // Sending back exactly what was read, with the date as an ISO-8601 string in `fields`.
    $document = mcpRead($f, $f['admin']);
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe($tokyo)
        ->and(mcpValuesBlockValue($f, $saved, 'starts')->format('Y-m-d H:i e'))->toBe('2026-11-18 10:00 Asia/Tokyo');

    $document['content'][0]['fields'][$f['handles']['label']] = 'Launch party';
    $saved = mcpUpdate($f, $f['admin'], $document);

    expect(mcpStoredBlock($f, $saved, $f['blockUid'])['fieldSlots'][$f['slots']['starts']])->toBe($tokyo)
        ->and(mcpValuesBlockValue($f, $saved, 'label'))->toBe('Launch party');
});

/**
 * A Vizy field copied to two sites, an entry using it on the first site and an author who can
 * edit that entry on both sites.
 */
function mcpMultisiteFixture(): array
{
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $field = mcpSavedField(new VizyField([
        'name' => 'MCP Multisite',
        'handle' => 'mcpMultisite' . StringHelper::randomString(5),
        'editorConfig' => 'standard',
    ]));
    $section = VizyFixtureFactory::multisiteSection($field, 2, [$siteA, $siteB]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $siteA, 'MCP multisite owner', VizyFixtureFactory::paragraphDocument('Intro'));
    Vizy::$plugin->getContentBaselines()->clear();

    $author = new User([
        'username' => 'mcpsites' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    $permissions = Craft::$app->getUserPermissions();

    foreach (['_allPermissions', '_allPermissionNames'] as $property) {
        (new ReflectionProperty($permissions, $property))->setValue($permissions, null);
    }

    $permissions->saveUserPermissions($author->id, [
        'accessCp',
        "editSite:$siteA->uid",
        "editSite:$siteB->uid",
        "viewEntries:$section->uid",
        "saveEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);

    return [
        'admin' => AssetSpikeFixture::ensureAdminUser(),
        'author' => User::find()->id($author->id)->one(),
        'field' => $field,
        'owner' => $owner,
        'siteA' => $siteA,
        'siteB' => $siteB,
    ];
}

function mcpLinkDocument(array $linkAttrs, string $text = 'regional news'): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Read the '],
            ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => $linkAttrs]]],
        ]],
    ]];
}

it('saves a link to an entry in one site only over MCP', function() {
    mcpSkipBeforeCraft512();
    $f = mcpMultisiteFixture();
    $target = VizyFixtureFactory::entryInSiteOnlySection($f['siteA'], 'MCP regional news');

    $saved = mcpUpdate($f, $f['admin'], mcpLinkDocument(['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']));

    expect(json_encode($saved->getFieldValue($f['field']->handle)->toArray()))->toContain($target->uid);
});

it('still refuses new links to entries that are unavailable over MCP', function(Closure $link) {
    mcpSkipBeforeCraft512();
    $f = mcpMultisiteFixture();
    $target = VizyFixtureFactory::entryInSiteOnlySection($f['siteA'], 'MCP private news');
    [$user, $attrs] = $link($f, $target);

    expect(fn() => mcpUpdate($f, $f[$user], mcpLinkDocument($attrs)))
        ->toThrow(ToolCallException::class, 'unavailable for this field or user');
    expect(json_encode(Entry::find()->id($f['owner']->id)->siteId($f['siteA']->id)->status(null)->one()->getFieldValue($f['field']->handle)->toArray()))
        ->not->toContain($target->uid);
})->with([
    'an entry the author can’t view' => [fn(array $f, Entry $target) => [
        'author',
        ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current'],
    ]],
    'an entry fixed to a site it isn’t in' => [fn(array $f, Entry $target) => [
        'admin',
        ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'fixed', 'siteUid' => $f['siteB']->uid],
    ]],
]);

it('saves a line break inside a link to a trashed entry over MCP and refuses a new link to it', function() {
    mcpSkipBeforeCraft512();
    $target = VizyFixtureFactory::entry('MCP trashed target');
    $link = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']];
    $f = [
        'field' => VizyFixtureFactory::vizyField(),
        'owner' => VizyFixtureFactory::entry('MCP split link owner', Json::encode(mcpLinkDocument($link['attrs'], 'Read the report'))),
    ];
    expect(Craft::$app->getElements()->deleteElement($target))->toBeTrue();
    $paragraph = static fn(array $content) => ['type' => 'paragraph', 'content' => $content];
    $document = static fn(array $content) => ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
    $split = $paragraph([
        ['type' => 'text', 'text' => 'Read the '],
        ['type' => 'text', 'text' => 'Read the ', 'marks' => [$link]],
        ['type' => 'hardBreak'],
        ['type' => 'text', 'text' => 'report', 'marks' => [$link]],
    ]);

    $saved = mcpUpdate($f, AssetSpikeFixture::ensureAdminUser(), $document([$split]));
    expect(json_encode($saved->getFieldValue($f['field']->handle)->toArray()))->toContain('hardBreak');

    expect(fn() => mcpUpdate($f, AssetSpikeFixture::ensureAdminUser(), $document([
        $split,
        $paragraph([['type' => 'text', 'text' => 'Copied report', 'marks' => [$link]]]),
    ])))->toThrow(ToolCallException::class, 'unavailable for this field or user');
});

it('saves an edit to a heading at a level the Editor Config no longer allows over MCP and refuses a new one', function() {
    mcpSkipBeforeCraft512();
    $configs = Vizy::$plugin->getEditorConfigs();
    $id = 'mcplevels' . strtolower(StringHelper::randomString(8));
    $config = fn(array $levels) => [
        'label' => 'MCP levels',
        'capabilities' => ['nodes' => ['paragraph', 'heading'], 'marks' => []],
        'headings' => ['levels' => $levels],
    ];
    $configs->saveConfig($id, $config([1, 2, 3]));
    Vizy::$plugin->getEditorManifests()->invalidate();
    $field = mcpSavedField(new VizyField([
        'name' => 'MCP Levels',
        'handle' => 'mcpLevels' . StringHelper::randomString(5),
        'editorConfig' => $id,
    ]));
    $site = VizyFixtureFactory::ensureSites(1)[0];
    $section = VizyFixtureFactory::multisiteSection($field, 1, [$site]);
    $heading = static fn(string $text) => ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => $text]]];
    $document = static fn(array $content) => ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
    $f = [
        'field' => $field,
        'owner' => VizyFixtureFactory::entryOnSite($section, $field, $site, 'MCP grandfathered heading', Json::encode($document([$heading('Welcom')]))),
    ];
    $configs->saveConfig($id, $config([2, 3]));
    Vizy::$plugin->getEditorManifests()->invalidate();

    try {
        $saved = mcpUpdate($f, AssetSpikeFixture::ensureAdminUser(), $document([$heading('Welcome')]));
        expect($saved->getFieldValue($field->handle)->toArray()['content'][0])->toMatchArray([
            'attrs' => ['level' => 1],
            'content' => [['type' => 'text', 'text' => 'Welcome']],
        ]);

        expect(fn() => mcpUpdate($f, AssetSpikeFixture::ensureAdminUser(), $document([$heading('Welcome'), $heading('Another')])))
            ->toThrow(ToolCallException::class, 'New or changed node heading1 is not enabled by Editor Config');
    } finally {
        $configs->removeConfig($id);
        Vizy::$plugin->getEditorManifests()->invalidate();
    }
});
