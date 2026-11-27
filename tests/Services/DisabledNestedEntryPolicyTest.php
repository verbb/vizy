<?php

declare(strict_types=1);

use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\errors\InvalidElementException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\Vizy;

/**
 * Craft validates a disabled Matrix entry, and everything nested in it, at
 * essentials only when its owner is saved, then saves it without validation.
 * Its Vizy content still has to satisfy the field's authoring policy, or it
 * would become a trusted baseline once the entry is enabled.
 */
function disabledEntryFixture(): array
{
    $suffix = StringHelper::randomString(6);
    $narrowConfig = 'disabled-entry-' . strtolower($suffix);
    Vizy::$plugin->getEditorConfigs()->saveConfig($narrowConfig, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    $body = new VizyField([
        'name' => 'Disabled Entry Body',
        'handle' => 'disabledEntryBody' . $suffix,
        'editorConfig' => $narrowConfig,
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
    ]);
    expect(Craft::$app->getFields()->saveField($body))->toBeTrue();

    $layout = static function(array $fields): FieldLayout {
        $layout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements(array_map(static fn($field) => new CustomField($field), $fields));
        $layout->setTabs([$tab]);

        return $layout;
    };

    $innerType = new EntryType(['name' => "Disabled Inner {$suffix}", 'handle' => 'disabledInner' . $suffix]);
    $innerType->setFieldLayout($layout([$body]));
    expect(Craft::$app->getEntries()->saveEntryType($innerType))->toBeTrue();

    $inner = new Matrix([
        'name' => 'Disabled Inner Rows',
        'handle' => 'disabledInnerRows' . $suffix,
        'viewMode' => Matrix::VIEW_MODE_BLOCKS,
    ]);
    $inner->setEntryTypes([$innerType]);
    expect(Craft::$app->getFields()->saveField($inner))->toBeTrue();

    $rowType = new EntryType(['name' => "Disabled Row {$suffix}", 'handle' => 'disabledRow' . $suffix]);
    $rowType->setFieldLayout($layout([$body, $inner]));
    expect(Craft::$app->getEntries()->saveEntryType($rowType))->toBeTrue();

    $builder = new Matrix([
        'name' => 'Disabled Builder',
        'handle' => 'disabledBuilder' . $suffix,
        'viewMode' => Matrix::VIEW_MODE_BLOCKS,
    ]);
    $builder->setEntryTypes([$rowType]);
    expect(Craft::$app->getFields()->saveField($builder))->toBeTrue();

    $owner = VizyFixtureFactory::entry("Disabled entries {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), new CustomField($builder)]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('body', 'innerType', 'inner', 'rowType', 'builder', 'owner');
}

function disabledEntryDocument(array $content): string
{
    return Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content]);
}

function disabledEntryHeading(string $text): array
{
    return ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]];
}

function disabledEntryParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

/** A Matrix value keyed by entry UID, so saved entries are posted under their own UID. */
function disabledEntryValue(array $entries): array
{
    $value = [];

    foreach ($entries as $uid => $entry) {
        $value['uid:' . $uid] = $entry;
    }

    return ['entries' => $value, 'sortOrder' => array_keys($entries)];
}

function disabledEntryRow(array $f, array $content, bool $enabled = true, ?array $inner = null): array
{
    $fields = [$f['body']->handle => disabledEntryDocument($content)];

    if ($inner !== null) {
        $fields[$f['inner']->handle] = $inner;
    }

    return ['type' => $f['rowType']->handle, 'enabled' => $enabled, 'fields' => $fields];
}

function disabledEntryInner(array $f, array $content, bool $enabled = true): array
{
    return ['type' => $f['innerType']->handle, 'enabled' => $enabled, 'fields' => [
        $f['body']->handle => disabledEntryDocument($content),
    ]];
}

/** Saves the owner with full validation, as the CP does when an entry is saved. */
function disabledEntrySave(array $f, Entry $owner, array $rows): bool
{
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f['builder']->handle, disabledEntryValue($rows));
    $saved = Craft::$app->getElements()->saveElement($owner);
    Vizy::$plugin->getContentBaselines()->clear();

    return $saved;
}

/** The stored Vizy content of every entry nested anywhere under the owner. */
function disabledEntryStored(array $f, Entry $owner): string
{
    $contents = [];
    $ownerIds = [$owner->id];

    while ($ownerIds) {
        $entries = Entry::find()->ownerId($ownerIds)->siteId($owner->siteId)->status(null)->all();
        $ownerIds = [];

        foreach ($entries as $entry) {
            $contents[] = $entry->getFieldValue($f['body']->handle)->toArray();
            $ownerIds[] = $entry->id;
        }
    }

    return Json::encode($contents);
}

/** Stores content as if it was saved before the Editor Config was tightened. */
function disabledEntryStore(Entry $entry, VizyField $field, array $content): void
{
    $placementUid = FieldPlacements::uid($entry, $field);
    $stored = (new Query())->select('content')->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placementUid] = disabledEntryDocument($content);
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();
}

function disabledEntryReload(Entry $entry): Entry
{
    return Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts(null)->provisionalDrafts(null)->status(null)->one();
}

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

it('rejects a disabled Matrix entry that adds disabled nodes when its owner is saved', function() {
    $f = disabledEntryFixture();
    $owner = $f['owner'];

    expect(disabledEntrySave($f, $owner, [StringHelper::UUID() => disabledEntryRow($f, [disabledEntryHeading('Disabled heading')], false)]))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
    expect(disabledEntryStored($f, disabledEntryReload($owner)))->not->toContain('Disabled heading');

    // Allowed content in a disabled entry still saves.
    $owner = disabledEntryReload($owner);
    expect(disabledEntrySave($f, $owner, [StringHelper::UUID() => disabledEntryRow($f, [disabledEntryParagraph('Disabled paragraph')], false)]))->toBeTrue(json_encode($owner->getErrors()));
});

it('rejects a Matrix entry nested in a disabled Matrix entry that adds disabled nodes', function() {
    $f = disabledEntryFixture();
    $owner = $f['owner'];
    $inner = disabledEntryValue([StringHelper::UUID() => disabledEntryInner($f, [disabledEntryHeading('Inner heading')])]);

    expect(disabledEntrySave($f, $owner, [StringHelper::UUID() => disabledEntryRow($f, [disabledEntryParagraph('Row')], false, $inner)]))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
    expect(disabledEntryStored($f, disabledEntryReload($owner)))->not->toContain('Inner heading');
});

it('rejects a disabled Matrix entry nested in an enabled one that adds disabled nodes', function() {
    $f = disabledEntryFixture();
    $owner = $f['owner'];
    $inner = disabledEntryValue([StringHelper::UUID() => disabledEntryInner($f, [disabledEntryHeading('Inner heading')], false)]);

    expect(disabledEntrySave($f, $owner, [StringHelper::UUID() => disabledEntryRow($f, [disabledEntryParagraph('Row')], true, $inner)]))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
});

it('still saves a disabled Matrix entry that keeps grandfathered content', function() {
    $f = disabledEntryFixture();
    $owner = $f['owner'];
    $uid = StringHelper::UUID();
    expect(disabledEntrySave($f, $owner, [$uid => disabledEntryRow($f, [disabledEntryParagraph('Row')])]))->toBeTrue(json_encode($owner->getErrors()));
    $row = Entry::find()->ownerId($owner->id)->fieldId($f['builder']->id)->siteId($owner->siteId)->status(null)->one();
    disabledEntryStore($row, $f['body'], [disabledEntryHeading('Grandfathered heading')]);

    $owner = disabledEntryReload($owner);
    expect(disabledEntrySave($f, $owner, [$uid => disabledEntryRow($f, [disabledEntryHeading('Grandfathered heading')], false)]))->toBeTrue(json_encode($owner->getErrors()));
    expect(disabledEntryStored($f, disabledEntryReload($owner)))->toContain('Grandfathered heading');
});

it('still resaves a disabled Matrix entry in a draft that holds new content', function() {
    $f = disabledEntryFixture();
    $draft = Craft::$app->getDrafts()->createDraft($f['owner'], Craft::$app->getUser()->getId());
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, disabledEntryValue([
        StringHelper::UUID() => disabledEntryRow($f, [disabledEntryHeading('Draft heading')], false),
    ]));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    // A resave validates the entry on its own at essentials, with its owner loaded fresh.
    $row = Entry::find()->ownerId($draft->id)->fieldId($f['builder']->id)->siteId($draft->siteId)->status(null)->one();
    $row->setScenario(Element::SCENARIO_ESSENTIALS);
    $row->resaving = true;
    expect(Craft::$app->getElements()->saveElement($row))->toBeTrue(json_encode($row->getErrors()));
});

it('still checks a disabled Matrix entry that holds new content when it is resaved on its own', function() {
    $f = disabledEntryFixture();
    $owner = $f['owner'];
    expect(disabledEntrySave($f, $owner, [StringHelper::UUID() => disabledEntryRow($f, [disabledEntryParagraph('Row')], false)]))->toBeTrue(json_encode($owner->getErrors()));
    $row = Entry::find()->ownerId($owner->id)->fieldId($f['builder']->id)->siteId($owner->siteId)->status(null)->one();

    $row->setScenario(Element::SCENARIO_ESSENTIALS);
    $row->setFieldValue($f['body']->handle, disabledEntryDocument([disabledEntryHeading('Resaved heading')]));
    expect(Craft::$app->getElements()->saveElement($row))->toBeFalse()
        ->and(json_encode($row->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
});

it('still saves a draft whose disabled Matrix entry adds disabled nodes, and checks it before the draft is applied', function() {
    $f = disabledEntryFixture();
    $draft = Craft::$app->getDrafts()->createDraft($f['owner'], Craft::$app->getUser()->getId());
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, disabledEntryValue([
        StringHelper::UUID() => disabledEntryRow($f, [disabledEntryHeading('Draft heading')], false),
    ]));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    // The CP's live check before applying it.
    $live = disabledEntryReload($draft);
    $live->setScenario(Element::SCENARIO_LIVE);
    expect($live->validate())->toBeFalse()
        ->and(json_encode($live->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');

    // Applying it without that check.
    Vizy::$plugin->getContentBaselines()->clear();
    expect(fn() => Craft::$app->getDrafts()->applyDraft(disabledEntryReload($draft)))->toThrow(InvalidElementException::class);
    expect(disabledEntryStored($f, disabledEntryReload($f['owner'])))->not->toContain('Draft heading');
});
