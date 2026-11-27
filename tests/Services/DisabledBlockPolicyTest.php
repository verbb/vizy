<?php

declare(strict_types=1);

use craft\base\Element;
use craft\elements\Entry;
use craft\elements\conditions\TitleConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

/**
 * A disabled Block skips Craft field validation, but its Hosted Vizy content is
 * still saved and later trusted as a baseline, so it keeps the nested field's
 * Editor Config and Block Type availability policy.
 */
function disabledPolicyFixture(array $nestedSettings = [], array $rootSettings = []): array
{
    $suffix = StringHelper::randomString(6);
    $narrowConfig = 'disabled-policy-' . strtolower($suffix);
    Vizy::$plugin->getEditorConfigs()->saveConfig($narrowConfig, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    $gatedType = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Gated card',
        'handle' => 'gatedCard' . $suffix,
    ]);
    $gatedType->setFieldLayout(new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($gatedType))->toBeTrue();

    $condition = Entry::createCondition();
    $rule = new TitleConditionRule();
    $rule->value = 'A title no owner has';
    $condition->setConditionRules([$rule]);

    $nestedField = new VizyField([
        'name' => 'Callout Body',
        'handle' => 'calloutBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Nested', 'blockTypeUids' => [$gatedType->uid]]],
        'blockTypeAvailabilityConditions' => [
            $gatedType->uid => ['elementCondition' => $condition->getConfig()],
        ],
        ...$nestedSettings,
    ]);
    expect(Craft::$app->getFields()->saveField($nestedField))->toBeTrue();

    $label = new PlainText(['name' => 'Callout Label', 'handle' => 'calloutLabel' . $suffix]);
    expect(Craft::$app->getFields()->saveField($label))->toBeTrue();

    $calloutType = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Callout',
        'handle' => 'callout' . $suffix,
    ]);
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $tab = new FieldLayoutTab(['uid' => StringHelper::UUID(), 'name' => 'Content', 'layout' => $layout]);
    $nestedPlacement = new CustomField($nestedField);
    $nestedPlacement->uid = StringHelper::UUID();
    $labelPlacement = new CustomField($label);
    $labelPlacement->uid = StringHelper::UUID();
    $labelPlacement->required = true;
    $tab->setElements([$nestedPlacement, $labelPlacement]);
    $layout->setTabs([$tab]);
    $calloutType->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($calloutType))->toBeTrue();

    $rootField = new VizyField([
        'name' => 'Article Body',
        'handle' => 'articleBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$calloutType->uid]]],
        ...$rootSettings,
    ]);
    expect(Craft::$app->getFields()->saveField($rootField))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());

    $owner = VizyFixtureFactory::entry("Disabled policy {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $rootPlacement = new CustomField($rootField);
    $rootPlacement->uid = StringHelper::UUID();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), $rootPlacement]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('narrowConfig', 'gatedType', 'nestedField', 'nestedPlacement', 'labelPlacement', 'calloutType', 'rootField', 'owner');
}

/**
 * A disabled Block holding an enabled Block whose own Hosted field has a
 * narrower Editor Config.
 */
function disabledPolicyDeepFixture(): array
{
    $suffix = StringHelper::randomString(6);
    $narrowConfig = 'disabled-deep-' . strtolower($suffix);
    Vizy::$plugin->getEditorConfigs()->saveConfig($narrowConfig, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    $blockType = function(string $name, VizyField $field) use ($suffix): array {
        $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => $name, 'handle' => lcfirst($name) . $suffix]);
        $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
        $tab = new FieldLayoutTab(['uid' => StringHelper::UUID(), 'name' => 'Content', 'layout' => $layout]);
        $placement = new CustomField($field);
        $placement->uid = StringHelper::UUID();
        $tab->setElements([$placement]);
        $layout->setTabs([$tab]);
        $type->setFieldLayout($layout);
        expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

        return [$type, $placement->uid];
    };

    $innerField = new VizyField([
        'name' => 'Leaf Body',
        'handle' => 'leafBody' . $suffix,
        'editorConfig' => $narrowConfig,
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
    ]);
    expect(Craft::$app->getFields()->saveField($innerField))->toBeTrue();
    [$leafType, $leafPlacementUid] = $blockType('Leaf', $innerField);

    $middleField = new VizyField([
        'name' => 'Section Body',
        'handle' => 'sectionBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Leaves', 'blockTypeUids' => [$leafType->uid]]],
    ]);
    expect(Craft::$app->getFields()->saveField($middleField))->toBeTrue();
    [$sectionType, $sectionPlacementUid] = $blockType('Section', $middleField);

    $rootField = new VizyField([
        'name' => 'Deep Body',
        'handle' => 'deepBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$sectionType->uid]]],
    ]);
    expect(Craft::$app->getFields()->saveField($rootField))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());

    $owner = VizyFixtureFactory::entry("Disabled deep policy {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), new CustomField($rootField)]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('leafType', 'leafPlacementUid', 'sectionType', 'sectionPlacementUid', 'rootField', 'owner');
}

function disabledPolicyDocument(array $f, string $blockUid, bool $enabled, array $nested, ?string $label = 'Label'): array
{
    $slots = [
        $f['nestedPlacement']->uid => [
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => $nested,
        ],
    ];

    if ($label !== null) {
        $slots[$f['labelPlacement']->uid] = $label;
    }

    return [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => $blockUid,
                'blockTypeUid' => $f['calloutType']->uid,
                'enabled' => $enabled,
                'fieldSlots' => $slots,
            ],
        ]],
    ];
}

function disabledPolicyHeading(): array
{
    return [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Heading']]]];
}

function disabledPolicyNarrow(array $f): void
{
    $nestedField = Craft::$app->getFields()->getFieldById($f['nestedField']->id);
    $nestedField->editorConfig = $f['narrowConfig'];
    expect(Craft::$app->getFields()->saveField($nestedField))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());
    Vizy::$plugin->getContentBaselines()->clear();
}

function disabledPolicySave(array $f, array $document, string $scenario = Element::SCENARIO_DEFAULT): array
{
    Vizy::$plugin->getContentBaselines()->clear();
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setScenario($scenario);
    $owner->setFieldValue($f['rootField']->handle, $document);
    $saved = Craft::$app->getElements()->saveElement($owner);

    return [$saved, json_encode($owner->getErrors())];
}

it('rejects nodes the nested Editor Config does not enable beneath a disabled Block', function() {
    $f = disabledPolicyFixture();
    disabledPolicyNarrow($f);
    $blockUid = StringHelper::UUID();

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, $blockUid, true, disabledPolicyHeading()));
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('is not enabled by Editor Config');

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, $blockUid, false, disabledPolicyHeading()));
    expect($saved)->toBeFalse($errors)
        ->and($errors)->toContain('New or changed node heading is not enabled by Editor Config');
});

it('rejects a new unavailable Block Type beneath a disabled Block', function() {
    $f = disabledPolicyFixture();
    $gated = [[
        'type' => 'vizyBlock',
        'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $f['gatedType']->uid,
            'enabled' => true,
            'fieldSlots' => [],
        ],
    ]];

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), false, $gated));
    expect($saved)->toBeFalse($errors)
        ->and($errors)->toContain('is not available for this entry or user');
});

it('still skips Craft field validation inside a disabled Block', function() {
    $f = disabledPolicyFixture();
    $paragraph = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Allowed']]]];

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), true, $paragraph, null), Element::SCENARIO_LIVE);
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('cannot be blank');

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), false, $paragraph, null), Element::SCENARIO_LIVE);
    expect($saved)->toBeTrue($errors);
});

it('keeps grandfathered nested content saveable when its Block is disabled and enabled again', function() {
    $f = disabledPolicyFixture();
    $blockUid = StringHelper::UUID();

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, $blockUid, true, disabledPolicyHeading()));
    expect($saved)->toBeTrue($errors);
    disabledPolicyNarrow($f);

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, $blockUid, false, disabledPolicyHeading()));
    expect($saved)->toBeTrue($errors);

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, $blockUid, true, disabledPolicyHeading()));
    expect($saved)->toBeTrue($errors);
});

it('rejects nodes a deeper nested Editor Config does not enable beneath a disabled Block', function() {
    $f = disabledPolicyDeepFixture();
    $doc = static fn(array $content): array => [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => $content,
    ];
    $document = $doc([[
        'type' => 'vizyBlock',
        'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $f['sectionType']->uid,
            'enabled' => false,
            'fieldSlots' => [$f['sectionPlacementUid'] => $doc([[
                'type' => 'vizyBlock',
                'attrs' => [
                    'blockUid' => StringHelper::UUID(),
                    'blockTypeUid' => $f['leafType']->uid,
                    'enabled' => true,
                    'fieldSlots' => [$f['leafPlacementUid'] => $doc(disabledPolicyHeading())],
                ],
            ]])],
        ],
    ]]);

    [$saved, $errors] = disabledPolicySave(['owner' => $f['owner'], 'rootField' => $f['rootField']], $document);
    expect($saved)->toBeFalse($errors)
        ->and($errors)->toContain('New or changed node heading is not enabled by Editor Config');
});

it('rejects a nested Block Type outside the nested allowlist beneath a disabled Block', function() {
    $f = disabledPolicyFixture();
    $outside = [[
        'type' => 'vizyBlock',
        'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $f['calloutType']->uid,
            'enabled' => true,
            'fieldSlots' => [],
        ],
    ]];

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), false, $outside));
    expect($saved)->toBeFalse($errors)
        ->and($errors)->toContain("Block Type {$f['calloutType']->uid} is not allowed in this Vizy field.");
});

it('skips nested Block counts beneath a disabled Block while root Block counts still apply', function() {
    $f = disabledPolicyFixture(['minBlocks' => 1], ['maxBlocks' => 1]);
    $paragraph = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'No Blocks']]]];

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), true, $paragraph));
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('should contain at least 1 block');

    [$saved, $errors] = disabledPolicySave($f, disabledPolicyDocument($f, StringHelper::UUID(), false, $paragraph));
    expect($saved)->toBeTrue($errors);

    $disabled = disabledPolicyDocument($f, StringHelper::UUID(), false, $paragraph);
    $disabled['content'][] = disabledPolicyDocument($f, StringHelper::UUID(), false, $paragraph)['content'][0];
    [$saved, $errors] = disabledPolicySave($f, $disabled);
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('should contain at most 1 block');
});
