<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\conditions\SlugConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

/** An entry in a section of its own, so the field isn't added to the shared test entry type. */
function baselineCacheOwner(VizyField $field, string $suffix): Entry
{
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'uid' => StringHelper::UUID(), 'layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)],
    ])]);
    $entryType = new EntryType(['name' => 'Page ' . $suffix, 'handle' => 'baselinePage' . $suffix]);
    $entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $section = new Section([
        'name' => 'Pages ' . $suffix, 'handle' => 'baselinePages' . $suffix,
        'type' => Section::TYPE_CHANNEL, 'enableVersioning' => false,
    ]);
    $section->setEntryTypes([$entryType]);
    $section->setSiteSettings(array_map(static fn($site) => new Section_SiteSettings([
        'siteId' => $site->id, 'enabledByDefault' => true, 'hasUrls' => false,
    ]), Craft::$app->getSites()->getAllSites()));
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $owner = new Entry([
        'sectionId' => $section->id, 'typeId' => $entryType->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'title' => 'Owner ' . $suffix,
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    return Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);
}

/**
 * A long-running process, such as a queue worker, saves the same owner more than
 * once. Each save must read the baseline the previous committed save left.
 */
function baselineCacheFixture(): array
{
    $suffix = StringHelper::randomString(6);

    $gatedType = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Premium card',
        'handle' => 'premiumCard' . $suffix,
    ]);
    $gatedType->setFieldLayout(new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($gatedType))->toBeTrue();

    $condition = Entry::createCondition();
    $rule = new SlugConditionRule();
    $rule->operator = 'bw';
    $rule->value = 'premium';
    $condition->setConditionRules([$rule]);

    $field = new VizyField([
        'name' => 'Baseline Body',
        'handle' => 'baselineBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$gatedType->uid]]],
        'blockTypeAvailabilityConditions' => [
            $gatedType->uid => ['elementCondition' => $condition->getConfig()],
        ],
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());

    $owner = baselineCacheOwner($field, $suffix);

    // Start from a fresh process state; every later save keeps the cache.
    Vizy::$plugin->getContentBaselines()->clear();

    return compact('suffix', 'gatedType', 'field', 'owner');
}

function baselineCacheDocument(array $f, ?string $blockUid): array
{
    $content = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]]];

    if ($blockUid) {
        $content[] = ['type' => 'vizyBlock', 'attrs' => [
            'blockUid' => $blockUid,
            'blockTypeUid' => $f['gatedType']->uid,
            'enabled' => true,
            'fieldSlots' => [],
        ]];
    }

    return ['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => $content];
}

function baselineCacheSave(array $f, int $ownerId, string $slug, array $document): array
{
    $owner = Craft::$app->getElements()->getElementById($ownerId, Entry::class);
    $owner->slug = $slug;
    $owner->setFieldValue($f['field']->handle, $document);
    $saved = Craft::$app->getElements()->saveElement($owner);

    return [$saved, json_encode($owner->getErrors())];
}

it('keeps a Block saved earlier in the same process editable after the owner changes', function(bool $newOwner) {
    $f = baselineCacheFixture();
    $blockUid = StringHelper::UUID();
    $ownerId = $f['owner']->id;

    if ($newOwner) {
        $owner = new Entry([
            'sectionId' => $f['owner']->sectionId,
            'typeId' => $f['owner']->typeId,
            'title' => "Premium new {$f['suffix']}",
            'slug' => "premium-new-{$f['suffix']}",
        ]);
        $owner->setFieldValue($f['field']->handle, baselineCacheDocument($f, $blockUid));
        expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
        $ownerId = $owner->id;
    } else {
        [$saved, $errors] = baselineCacheSave($f, $ownerId, "premium-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
        expect($saved)->toBeTrue($errors);
    }

    // The Block now exists, so the renamed owner keeps it as existing content.
    [$saved, $errors] = baselineCacheSave($f, $ownerId, "basic-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
    expect($saved)->toBeTrue($errors);
})->with([
    'existing owner' => [false],
    'new owner' => [true],
]);

it('stops grandfathering a Block removed earlier in the same process', function() {
    $f = baselineCacheFixture();
    $blockUid = StringHelper::UUID();

    [$saved, $errors] = baselineCacheSave($f, $f['owner']->id, "premium-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
    expect($saved)->toBeTrue($errors);
    Vizy::$plugin->getContentBaselines()->clear();

    [$saved, $errors] = baselineCacheSave($f, $f['owner']->id, "basic-{$f['suffix']}", baselineCacheDocument($f, null));
    expect($saved)->toBeTrue($errors);

    [$saved, $errors] = baselineCacheSave($f, $f['owner']->id, "basic-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('is not available for this entry or user');
});

it('does not trust a Block from a save whose outer transaction rolled back', function() {
    $f = baselineCacheFixture();
    $blockUid = StringHelper::UUID();
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        [$saved, $errors] = baselineCacheSave($f, $f['owner']->id, "premium-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
        expect($saved)->toBeTrue($errors);
    } finally {
        $transaction->rollBack();
    }

    [$saved, $errors] = baselineCacheSave($f, $f['owner']->id, "basic-{$f['suffix']}", baselineCacheDocument($f, $blockUid));
    expect($saved)->toBeFalse()
        ->and($errors)->toContain('is not available for this entry or user');
});
