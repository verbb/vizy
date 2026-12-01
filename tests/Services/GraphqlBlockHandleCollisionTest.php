<?php

declare(strict_types=1);

use craft\behaviors\CustomFieldBehavior;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Dropdown;
use craft\fields\PlainText;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Deprecator;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\gql\GqlHelpers;
use verbb\vizy\gql\interfaces\VizyBlockInterface;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\Vizy;

function collisionLayout(string $type, array $elements): FieldLayout
{
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => $type]);
    $layout->setTabs([new FieldLayoutTab([
        'uid' => StringHelper::UUID(), 'layout' => $layout, 'name' => 'Content', 'elements' => $elements,
    ])]);

    return $layout;
}

function collisionField(string $class, array $config = []): craft\base\FieldInterface
{
    $field = new $class([
        'name' => 'Collision ' . StringHelper::randomString(6),
        'handle' => 'collision' . StringHelper::randomString(8),
        ...$config,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));

    return $field;
}

function collisionDropdown(): Dropdown
{
    return collisionField(Dropdown::class, ['options' => [
        ['label' => 'Info', 'value' => 'info', 'default' => true],
        ['label' => 'Warn', 'value' => 'warn'],
    ]]);
}

/**
 * Stores a Block Type straight to the project config, as a Block Type saved before
 * colliding handles were refused would be.
 */
function collisionStoredBlockType(string $name, array $placements): BlockType
{
    $blockType = new BlockType([
        'uid' => StringHelper::UUID(), 'name' => $name, 'handle' => lcfirst(str_replace(' ', '', $name)) . StringHelper::randomString(6),
    ]);
    $blockType->setFieldLayout(collisionLayout(Block::class, $placements));
    Craft::$app->getProjectConfig()->set(
        BlockTypes::PROJECT_CONFIG_PATH . '.' . $blockType->uid,
        ProjectConfigHelper::packAssociativeArrays($blockType->toConfig()),
    );
    $saved = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($blockType->uid);
    expect($saved)->not->toBeNull();

    return $saved;
}

function collisionFixture(): array
{
    foreach (['text', 'html', 'blockTypeHandle'] as $handle) {
        CustomFieldBehavior::$fieldHandles[$handle] = true;
    }

    $one = collisionStoredBlockType('Collision one', [
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'text']),
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'html']),
        new CustomField(collisionDropdown(), ['uid' => StringHelper::UUID(), 'handle' => 'blockTypeHandle']),
    ]);
    $two = collisionStoredBlockType('Collision two', [
        new CustomField(collisionDropdown(), ['uid' => StringHelper::UUID(), 'handle' => 'text']),
    ]);

    $suffix = StringHelper::randomString(6);
    $field = new VizyField([
        'name' => 'Collision body', 'handle' => 'collisionBody' . $suffix, 'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_BLOCKS,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$one->uid, $two->uid]]],
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $ownerType = new EntryType(['name' => 'Collision owner', 'handle' => 'collisionOwner' . $suffix]);
    $ownerType->setFieldLayout(collisionLayout(Entry::class, [new CustomField($field)]));
    expect(Craft::$app->getEntries()->saveEntryType($ownerType))->toBeTrue();
    $section = new Section([
        'name' => 'Collision ' . $suffix, 'handle' => 'collision' . $suffix, 'type' => Section::TYPE_CHANNEL, 'enableVersioning' => false,
    ]);
    $section->setEntryTypes([$ownerType]);
    $section->setSiteSettings(array_map(static fn($site) => new Section_SiteSettings([
        'siteId' => $site->id, 'enabledByDefault' => true, 'hasUrls' => false,
    ]), Craft::$app->getSites()->getAllSites()));
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    Craft::$app->getFields()->refreshFields();

    $placements = [];
    foreach ($one->getFieldLayout()->getCustomFieldElements() as $element) {
        $placements[$element->attribute()] = $element->uid;
    }
    $twoPlacement = $two->getFieldLayout()->getCustomFieldElements()[0]->uid;

    $owner = new Entry([
        'sectionId' => $section->id, 'typeId' => $ownerType->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'title' => 'Collision owner',
    ]);
    $owner->setFieldValue($field->handle, ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'vizyBlock', 'attrs' => ['blockUid' => 'collision-1', 'blockTypeUid' => $one->uid, 'enabled' => true, 'fieldSlots' => [
            $placements['text'] => 'Hello', $placements['html'] => 'Custom html', $placements['blockTypeHandle'] => 'warn',
        ]]],
        ['type' => 'vizyBlock', 'attrs' => ['blockUid' => 'collision-2', 'blockTypeUid' => $two->uid, 'enabled' => true, 'fieldSlots' => [
            $twoPlacement => 'warn',
        ]]],
    ]]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    return [$owner, $field, $ownerType, $one, $two];
}

function collisionQuery(array $fixture, string $selection): array
{
    [$owner, $field, $ownerType] = $fixture;
    $gql = Craft::$app->getGql();
    $typeName = Entry::gqlTypeName($ownerType);
    $result = $gql->executeQuery(
        GqlHelper::createFullAccessSchema(),
        "{ entries(id: {$owner->id}) { ... on {$typeName} { {$field->handle} { {$selection} } } } }",
        debugMode: true,
    );
    expect($result['errors'] ?? [])->toBe([], json_encode($result));

    // Fragments that don't match a block come back as empty objects.
    return json_decode(json_encode($result['data']['entries'][0][$field->handle]), true);
}

function collisionFreshSchema(): void
{
    $gql = Craft::$app->getGql();
    $gql->flushCaches();
    // Craft's flushCaches() keeps the field layout arguments an earlier test built, which
    // reference a QueryArgument type from the flushed registry and fail schema validation.
    (fn() => $this->_fieldArguments = [])->call($gql);
}

it('lists every Vizy Block field name a Block Type field handle can collide with', function() {
    expect(GqlHelpers::BLOCK_FIELD_NAMES)->toEqualCanonicalizing(array_keys(VizyBlockInterface::getFieldDefinitions()));
});

it('adds `_<handle>` fields for colliding Block field handles without changing existing results', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $caching = $general->enableGraphqlCaching;
    $general->enableGraphqlCaching = false;

    try {
        $fixture = collisionFixture();
        [, , , $one, $two] = $fixture;
        collisionFreshSchema();
        $oneType = GqlHelpers::blockTypeName($one);
        $twoType = GqlHelpers::blockTypeName($two);

        // Existing collision results stay exactly as they were.
        expect(collisionQuery($fixture, "blocks { ... on {$oneType} { text html blockTypeHandle } }"))
            ->toBe(['blocks' => [['text' => null, 'html' => 'Custom html', 'blockTypeHandle' => 'warn'], []]])
            ->and(collisionQuery($fixture, "blocks { ... on {$twoType} { text label: text(label: true) } }"))
            ->toBe(['blocks' => [[], ['text' => 'warn', 'label' => 'Warn']]])
            ->and(collisionQuery($fixture, 'nodes { type text html ... on VizyBlockInterface { blockTypeHandle } }'))
            ->toBe(['nodes' => [
                ['type' => 'vizyBlock', 'text' => null, 'html' => 'Custom html', 'blockTypeHandle' => 'warn'],
                ['type' => 'vizyBlock', 'text' => 'warn', 'html' => '', 'blockTypeHandle' => $two->handle],
            ]]);

        // `_<handle>` always returns the custom field, with its own arguments.
        expect(collisionQuery($fixture, "blocks { ... on {$oneType} { _text _html _blockTypeHandle label: _blockTypeHandle(label: true) } ... on {$twoType} { _text label: _text(label: true) } }"))
            ->toBe(['blocks' => [
                ['_text' => 'Hello', '_html' => 'Custom html', '_blockTypeHandle' => 'warn', 'label' => 'Warn'],
                ['_text' => 'warn', 'label' => 'Warn'],
            ]]);
    } finally {
        $general->enableGraphqlCaching = $caching;
        // Leave a clean schema for later tests.
        collisionFreshSchema();
    }
});

it('logs one deprecation for each colliding Block field handle', function() {
    $original = Craft::$app->getDeprecator();
    $deprecator = new class(['logTarget' => false]) extends Deprecator {
        public array $keys = [];

        public function log(string $key, string $message, ?string $file = null, ?int $line = null): void
        {
            $this->keys[] = $key;
        }
    };

    try {
        [, , , $one, $two] = collisionFixture();
        Craft::$app->set('deprecator', $deprecator);

        // Build the schema twice, as two requests would.
        foreach ([1, 2] as $build) {
            collisionFreshSchema();
            Craft::$app->getGql()->getSchemaDef(GqlHelper::createFullAccessSchema(), true);
        }

        $ours = array_values(array_filter($deprecator->keys, static fn(string $key): bool => str_contains($key, $one->uid) || str_contains($key, $two->uid)));
        sort($ours);
        $expected = [
            "verbb\\vizy\\gql\\blockFieldHandle:{$one->uid}:blockTypeHandle",
            "verbb\\vizy\\gql\\blockFieldHandle:{$one->uid}:html",
            "verbb\\vizy\\gql\\blockFieldHandle:{$one->uid}:text",
            "verbb\\vizy\\gql\\blockFieldHandle:{$two->uid}:text",
        ];
        sort($expected);
        expect($ours)->toBe($expected);
    } finally {
        Craft::$app->set('deprecator', $original);
        // Leave a clean schema for later tests.
        collisionFreshSchema();
    }
});

it('refuses colliding handles for newly added Block Type fields but keeps saving existing ones', function() {
    $service = Vizy::$plugin->getBlockTypes();

    // A new Block Type can't use a colliding handle, as a layout override or a field handle.
    $new = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Collision new', 'handle' => 'collisionNew' . StringHelper::randomString(6)]);
    $new->setFieldLayout(collisionLayout(Block::class, [
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'text']),
    ]));
    expect($service->saveBlockType($new))->toBeFalse()
        ->and(implode(' ', $new->getErrors('fieldLayout')))->toContain('text');

    // A Block Type already stored with one keeps saving.
    $existing = collisionStoredBlockType('Collision existing', [
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'type']),
    ]);
    $existing->name = 'Collision existing renamed';
    expect($service->saveBlockType($existing))->toBeTrue(json_encode($existing->getErrors()));

    // Duplicating it copies the existing field, so that's allowed too.
    $copy = $service->duplicateBlockType($existing);
    expect($copy->getFieldLayout()->getCustomFieldElements()[0]->attribute())->toBe('type');

    // Adding another colliding field to it is refused.
    $existing = $service->getBlockTypeByUid($existing->uid);
    $layout = $existing->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([
        ...$tab->getElements(),
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'marks']),
    ]);
    $existing->setFieldLayout($layout);
    expect($service->saveBlockType($existing))->toBeFalse()
        ->and(implode(' ', $existing->getErrors('fieldLayout')))->toContain('marks');

    // Renaming an existing field to a colliding handle is refused as well.
    $renamed = collisionStoredBlockType('Collision renamed', [
        new CustomField(collisionField(PlainText::class), ['uid' => StringHelper::UUID(), 'handle' => 'plainCopy']),
    ]);
    $layout = $renamed->getFieldLayout();
    $layout->getCustomFieldElements()[0]->handle = 'raw';
    $renamed->setFieldLayout($layout);
    expect($service->saveBlockType($renamed))->toBeFalse();
});
