<?php

declare(strict_types=1);

use craft\base\Element;
use craft\base\Field;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\errors\InvalidElementException;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\events\ModifyEditorConfigEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\services\EditorManifests;
use verbb\vizy\Vizy;
use yii\base\Event;

/**
 * Vizy fields on Matrix rows inside a Vizy Block, when draft content is
 * published without a live check or a Block is saved disabled.
 */
function blockRowsFixture(): MatrixSupportFixture
{
    $f = new MatrixSupportFixture(rowVizy: true);
    $handle = 'block-rows-' . strtolower(StringHelper::randomString(6));
    Vizy::$plugin->getEditorConfigs()->saveConfig($handle, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);
    $f->rowVizy->editorConfig = $handle;
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    return $f;
}

function blockRowsDocument(array $content): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
}

function blockRowsParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

function blockRowsHeading(string $text): array
{
    return ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]];
}

/** A Matrix value with new rows, one per content list. */
function blockRowsNew(MatrixSupportFixture $f, array $rows): array
{
    $entries = [];

    foreach ($rows as $content) {
        $entries[StringHelper::UUID()] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Label',
            $f->rowVizy->handle => Json::encode(blockRowsDocument($content)),
        ]];
    }

    return ['entries' => $entries, 'sortOrder' => array_keys($entries)];
}

function blockRowsCanonical(MatrixSupportFixture $f, string $uid, array $content): Entry
{
    return $f->save([$f->block($uid, blockRowsNew($f, [$content]))]);
}

/**
 * The document an editor posts for a draft: the saved row under its UID with
 * new content, plus any new rows.
 */
function blockRowsPosted(MatrixSupportFixture $f, Entry $owner, string $uid, array $content, array $newRows = [], bool $enabled = true, bool $rowEnabled = true): array
{
    $row = $f->rows($uid, $owner)[0];
    $posted = blockRowsDocument($content);
    $posted['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
    $new = blockRowsNew($f, $newRows);
    $document = $owner->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
    $document['content'][0]['attrs']['enabled'] = $enabled;
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => $rowEnabled ? '1' : '0', 'fields' => [
            $f->text->handle => 'Label',
            $f->rowVizy->handle => Json::encode($posted),
        ]]] + $new['entries'],
        'sortOrder' => [$row->uid, ...$new['sortOrder']],
    ];

    return $document;
}

function blockRowsDraft(MatrixSupportFixture $f, Entry $owner, array $document, bool $provisional = false): Entry
{
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: $provisional);
    $draft->setCanonical($owner);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f->field->handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return $f->reload($draft);
}

function blockRowsContent(MatrixSupportFixture $f, string $uid, Entry $owner): string
{
    return json_encode(array_map(
        static fn(Entry $row) => $row->getFieldValue($f->rowVizy->handle)->toArray(),
        $f->rows($uid, $owner),
    ));
}

afterEach(function() {
    Tests\Support\Fixtures\AssetSpikeFixture::ensureAdminUser();
});

it('rejects applying a draft without live validation when a Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Draft heading')]));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(blockRowsContent($f, $uid, $owner))->not->toContain('Draft heading');
});

it('rejects applying a draft whose new Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Canonical row')], [[blockRowsHeading('New row heading')]]));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(blockRowsContent($f, $uid, $owner))->not->toContain('New row heading');
});

it('rejects duplicating a draft whose Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Duplicated heading')]), true);
    $entries = Entry::find()->sectionId($owner->sectionId)->status(null)->count();

    expect(fn() => Craft::$app->getElements()->duplicateElement($draft, ['isProvisionalDraft' => false, 'draftId' => null]))
        ->toThrow(InvalidElementException::class);
    expect(Entry::find()->sectionId($owner->sectionId)->status(null)->count())->toBe($entries);
});

it('rejects publishing an unpublished draft whose Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsFixture();
    $publish = static function(array $content) use ($f): Entry {
        $entry = new Entry([
            'sectionId' => $f->owner->sectionId,
            'typeId' => $f->owner->typeId,
            'siteId' => $f->owner->siteId,
            'title' => 'Unpublished ' . StringHelper::randomString(4),
        ]);
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $entry->setFieldValue($f->field->handle, blockRowsDocument([$f->block(StringHelper::UUID(), blockRowsNew($f, [$content]))]));
        expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
        Vizy::$plugin->getContentBaselines()->clear();

        return Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts()->status(null)->one();
    };

    $draft = $publish([blockRowsHeading('Unpublished heading')]);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($draft->id)->drafts()->status(null)->exists())->toBeTrue();

    expect(Craft::$app->getDrafts()->applyDraft($publish([blockRowsParagraph('Allowed row')]))->getIsDraft())->toBeFalse();
});

it('rejects applying a draft whose Matrix row in a Block inside a Hosted field adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $hostUid = StringHelper::UUID();
    $owner = $f->save([$f->hostedBlock($hostUid, [$f->block($uid, blockRowsNew($f, [[blockRowsParagraph('Hosted row')]]))])]);
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $placementUid = $f->hostType->getFieldLayout()->getCustomFieldElements()[0]->uid;
    $hosted = $document['content'][0]['attrs']['fieldSlots'][$placementUid];
    $hosted = is_string($hosted) ? Json::decode($hosted) : $hosted;
    $hosted['content'][] = $f->block(StringHelper::UUID(), blockRowsNew($f, [[blockRowsHeading('Hosted heading')]]));
    $document['content'][0]['attrs']['fieldSlots'][$placementUid] = $hosted;
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f->field->handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    expect(fn() => Craft::$app->getDrafts()->applyDraft($f->reload($draft)))->toThrow(InvalidElementException::class);
    expect(json_encode($f->reload($owner)->getFieldValue($f->field->handle)->toArray()))->not->toContain('Hosted heading');
});

it('still applies a draft without a user when its Matrix rows in a Block keep grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    $row = $f->rows($uid, $owner)[0];
    $placement = verbb\vizy\helpers\FieldPlacements::uid($row, $f->rowVizy);
    $stored = (new craft\db\Query())->select('content')->from(craft\db\Table::ELEMENTS_SITES)
        ->where(['elementId' => $row->id, 'siteId' => $row->siteId])->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placement] = Json::encode(blockRowsDocument([blockRowsHeading('Grandfathered heading')]));
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $row->id, 'siteId' => $row->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();

    // A title-only draft (rows copied with new UIDs) and one that re-posts the row.
    $titleOnly = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $titleOnly->setScenario(Element::SCENARIO_ESSENTIALS);
    $titleOnly->title = 'Retitled';
    expect(Craft::$app->getElements()->saveElement($titleOnly))->toBeTrue(json_encode($titleOnly->getErrors()));
    $reposted = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Grandfathered heading')]));
    Vizy::$plugin->getContentBaselines()->clear();

    Craft::$app->getUser()->setIdentity(null);
    expect(Craft::$app->getDrafts()->applyDraft($f->reload($titleOnly))->getIsDraft())->toBeFalse();
    Vizy::$plugin->getContentBaselines()->clear();
    expect(Craft::$app->getDrafts()->applyDraft($f->reload($reposted))->getIsDraft())->toBeFalse();
    expect(blockRowsContent($f, $uid, $owner))->toContain('Grandfathered heading');
});

it('rejects saving a disabled Block whose posted Matrix row adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);

    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Disabled heading')], enabled: false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
    expect(blockRowsContent($f, $uid, $f->reload($owner)))->not->toContain('Disabled heading');

    // Disabling it with unchanged rows still saves.
    $owner = $f->reload($owner);
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Canonical row')], enabled: false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
});

it('still duplicates a draft whose Matrix rows in a Block are allowed', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Draft row')]), true);
    $entries = Entry::find()->sectionId($owner->sectionId)->status(null)->count();

    $duplicate = Craft::$app->getElements()->duplicateElement($draft, ['isProvisionalDraft' => false, 'draftId' => null]);

    expect((int)Entry::find()->sectionId($owner->sectionId)->status(null)->count())->toBe((int)$entries + 1)
        ->and(blockRowsContent($f, $uid, $duplicate))->toContain('Draft row');
});

it('judges Block Type availability on Matrix rows in a Block as the draft creator when published without a user', function() {
    $creator = Tests\Support\Fixtures\AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture(rowVizy: true);
    $types = [];
    $conditions = [];

    foreach (['allowed' => $creator->username, 'denied' => 'nobody' . strtolower(StringHelper::randomString(6))] as $key => $username) {
        $type = new verbb\vizy\models\BlockType([
            'uid' => StringHelper::UUID(),
            'name' => "Row gated {$key}",
            'handle' => 'rowGated' . ucfirst($key) . StringHelper::randomString(6),
        ]);
        $type->setFieldLayout(new craft\models\FieldLayout(['uid' => StringHelper::UUID(), 'type' => verbb\vizy\elements\Block::class]));
        expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
        $condition = craft\elements\User::createCondition();
        $rule = new craft\elements\conditions\users\UsernameConditionRule();
        $rule->value = $username;
        $condition->setConditionRules([$rule]);
        $types[$key] = $type;
        $conditions[$type->uid] = ['userCondition' => $condition->getConfig()];
    }

    $f->rowVizy->blockTypePickerGroups = [['name' => 'Gated', 'blockTypeUids' => array_column($types, 'uid')]];
    $f->rowVizy->blockTypeAvailabilityConditions = $conditions;
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $gated = static fn(string $key): array => ['type' => 'vizyBlock', 'attrs' => [
        'blockUid' => StringHelper::UUID(), 'blockTypeUid' => $types[$key]->uid, 'enabled' => true, 'fieldSlots' => [],
    ]];
    $allowed = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Canonical row')], [[$gated('allowed')]]));
    $denied = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Canonical row')], [[$gated('denied')]]));

    Craft::$app->getUser()->setIdentity(null);

    expect(fn() => Craft::$app->getDrafts()->applyDraft($denied))->toThrow(InvalidElementException::class);
    expect(json_encode($denied->getErrors()))->toContain('is not available for this entry or user');
    Vizy::$plugin->getContentBaselines()->clear();
    expect(Craft::$app->getDrafts()->applyDraft($f->reload($allowed))->getIsDraft())->toBeFalse();
    expect(blockRowsContent($f, $uid, $owner))->toContain($types['allowed']->uid);
});

it('still applies a title-only draft when a disabled Matrix row in a Block holds grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    $row = $f->rows($uid, $owner)[0];
    $placement = verbb\vizy\helpers\FieldPlacements::uid($row, $f->rowVizy);
    $stored = (new craft\db\Query())->select('content')->from(craft\db\Table::ELEMENTS_SITES)
        ->where(['elementId' => $row->id, 'siteId' => $row->siteId])->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placement] = Json::encode(blockRowsDocument([blockRowsHeading('Grandfathered heading')]));
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $row->id, 'siteId' => $row->siteId,
    ])->execute();
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS, ['enabled' => false], ['id' => $row->id])->execute();
    Vizy::$plugin->getContentBaselines()->clear();

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->title = 'Retitled';
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    Craft::$app->getUser()->setIdentity(null);
    expect(Craft::$app->getDrafts()->applyDraft($f->reload($draft))->getIsDraft())->toBeFalse();
});


/** Stores content as if it was saved before the Editor Config was tightened. */
function blockRowsStore(Entry $entry, VizyField $field, array $content): void
{
    $placement = FieldPlacements::uid($entry, $field);
    $stored = (new Query())->select('content')->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placement] = Json::encode(blockRowsDocument($content));
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $entry->id, 'siteId' => $entry->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();
}

/** How many stored element rows hold some text, in any site, draft or row. */
function blockRowsStoredCount(string $text): int
{
    return (int)(new Query())->from(Table::ELEMENTS_SITES)->where(['like', 'content', $text])->count();
}

/** Narrows a fixture field's Editor Config to paragraphs, and resaves the layouts that copy it. */
function blockRowsNarrow(VizyField $field, array $entryTypes): void
{
    $handle = 'block-rows-' . strtolower(StringHelper::randomString(6));
    Vizy::$plugin->getEditorConfigs()->saveConfig($handle, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);
    $field->editorConfig = $handle;
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getFields()->refreshFields();

    foreach ($entryTypes as $entryType) {
        expect(Craft::$app->getFields()->saveLayout($entryType->getFieldLayout()))->toBeTrue();
    }

    Craft::$app->getEntries()->refreshEntryTypes();
}

/** A Block whose Matrix rows have their own Matrix field, with a narrowed Vizy field on its entries. */
function blockRowsNestedFixture(): MatrixSupportFixture
{
    $f = new MatrixSupportFixture(nested: true, rowVizy: true, nestedVizy: true);
    blockRowsNarrow($f->innerVizy, [$f->innerType, $f->rowType]);

    return $f;
}

function blockRowsInnerValue(MatrixSupportFixture $f, array $entries): array
{
    return ['entries' => $entries, 'sortOrder' => array_map(
        static fn(string $key): string => str_starts_with($key, 'uid:') ? substr($key, 4) : $key,
        array_keys($entries),
    )];
}

function blockRowsInnerEntry(MatrixSupportFixture $f, array $content, ?Entry $saved = null, bool $enabled = true): array
{
    $document = blockRowsDocument($content);

    if ($saved) {
        $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($saved, $f->innerVizy);
    }

    return ['type' => $f->innerType->handle, 'enabled' => $enabled ? '1' : '0', 'fields' => [
        $f->text->handle => 'Inner',
        $f->innerVizy->handle => Json::encode($document),
    ]];
}

function blockRowsNestedCanonical(MatrixSupportFixture $f, string $uid, array $content): Entry
{
    $rowUid = StringHelper::UUID();

    return $f->save([$f->block($uid, ['entries' => [$rowUid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
        $f->text->handle => 'Label',
        $f->nestedMatrix->handle => blockRowsInnerValue($f, [StringHelper::UUID() => blockRowsInnerEntry($f, $content)]),
    ]]], 'sortOrder' => [$rowUid]])]);
}

function blockRowsInnerEntries(MatrixSupportFixture $f, string $uid, Entry $owner): array
{
    return $f->rows($uid, $owner)[0]->getFieldValue($f->nestedMatrix->handle)->status(null)->all();
}

/** The posted document with the saved row and its saved nested entry under their UIDs, with new nested content. */
/** A draft that changes the content of its own copy of the nested entry, as the CP posts it. */
function blockRowsNestedDraft(MatrixSupportFixture $f, Entry $owner, string $uid, array $content): Entry
{
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId()));
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f->field->handle, blockRowsNestedPosted($f, $draft, $uid, $content));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return $f->reload($draft);
}

function blockRowsNestedPosted(MatrixSupportFixture $f, Entry $owner, string $uid, array $content, bool $enabled = true): array
{
    $row = $f->rows($uid, $owner)[0];
    $inner = blockRowsInnerEntries($f, $uid, $owner)[0];
    $document = $owner->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
    $document['content'][0]['attrs']['enabled'] = $enabled;
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Label',
            $f->nestedMatrix->handle => blockRowsInnerValue($f, ['uid:' . $inner->uid => blockRowsInnerEntry($f, $content, $inner)]),
        ]]],
        'sortOrder' => [$row->uid],
    ];

    return $document;
}

it('rejects a disabled Matrix row in an enabled Block that adds disabled nodes when the entry is saved', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);

    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Disabled row heading')], rowEnabled: false));
    // The rows are in card view, so Craft reports a summary of the row's error.
    // The same row with allowed content saves below.
    expect(Craft::$app->getElements()->saveElement($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('Validation errors found in one nested entry');
    expect(blockRowsContent($f, $uid, $f->reload($owner)))->not->toContain('Disabled row heading');

    // Allowed content in a disabled row still saves.
    $owner = $f->reload($owner);
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Disabled row paragraph')], rowEnabled: false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
});

it('still saves a disabled Matrix row in a Block that keeps grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    blockRowsStore($f->rows($uid, $owner)[0], $f->rowVizy, [blockRowsHeading('Grandfathered heading')]);

    $owner = $f->reload($owner);
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Grandfathered heading')], rowEnabled: false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    expect(blockRowsContent($f, $uid, $f->reload($owner)))->toContain('Grandfathered heading');
});

it('still saves a disabled Block that re-posts a Matrix row with grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    blockRowsStore($f->rows($uid, $owner)[0], $f->rowVizy, [blockRowsHeading('Grandfathered heading')]);

    $owner = $f->reload($owner);
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Grandfathered heading')], enabled: false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    expect(blockRowsContent($f, $uid, $f->reload($owner)))->toContain('Grandfathered heading');
});

it('rejects applying a draft whose disabled Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsHeading('Disabled draft heading')], rowEnabled: false));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(blockRowsContent($f, $uid, $owner))->not->toContain('Disabled draft heading');
});

it('rejects applying a draft that adds a top-level Block whose Matrix row adds disabled nodes', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $document = blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Canonical row')]);
    $document['content'][] = $f->block(StringHelper::UUID(), blockRowsNew($f, [[blockRowsHeading('New Block heading')]]));
    $draft = blockRowsDraft($f, $owner, $document);
    $stored = blockRowsStoredCount('New Block heading');

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(blockRowsStoredCount('New Block heading'))->toBe($stored);
});

// Publishing an unpublished draft, since creating a draft of this shape fails on its own.
it('rejects publishing an unpublished draft whose Matrix row in a Block nested in a Matrix row adds disabled nodes', function() {
    $f = blockRowsFixture();
    $f->rowVizy->blockTypePickerGroups = [['name' => 'Content', 'blockTypeUids' => [$f->blockType->uid]]];
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    $publish = static function(array $content) use ($f): Entry {
        $entry = new Entry([
            'sectionId' => $f->owner->sectionId,
            'typeId' => $f->owner->typeId,
            'siteId' => $f->owner->siteId,
            'title' => 'Unpublished ' . StringHelper::randomString(4),
        ]);
        $deep = $f->block(StringHelper::UUID(), blockRowsNew($f, [$content]));
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $entry->setFieldValue($f->field->handle, blockRowsDocument([$f->block(StringHelper::UUID(), blockRowsNew($f, [[$deep]]))]));
        expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
        Vizy::$plugin->getContentBaselines()->clear();

        return Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts()->status(null)->one();
    };

    $denied = $publish([blockRowsHeading('Deep heading')]);
    expect(blockRowsStoredCount('Deep heading'))->toBeGreaterThan(0);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($denied))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($denied->id)->drafts()->status(null)->exists())->toBeTrue();

    Vizy::$plugin->getContentBaselines()->clear();
    expect(Craft::$app->getDrafts()->applyDraft($publish([blockRowsParagraph('Deep paragraph')]))->getIsDraft())->toBeFalse();
});

it('rejects applying a draft whose Matrix entry nested in a Matrix row in a Block adds disabled nodes', function() {
    $f = blockRowsNestedFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsNestedCanonical($f, $uid, [blockRowsParagraph('Inner paragraph')]);

    $denied = blockRowsNestedDraft($f, $owner, $uid, [blockRowsHeading('Inner heading')]);
    $stored = blockRowsStoredCount('Inner heading');
    expect(fn() => Craft::$app->getDrafts()->applyDraft($denied))->toThrow(InvalidElementException::class);
    expect(blockRowsStoredCount('Inner heading'))->toBe($stored);

    Vizy::$plugin->getContentBaselines()->clear();
    $allowed = blockRowsNestedDraft($f, $f->reload($owner), $uid, [blockRowsParagraph('Changed inner paragraph')]);
    expect(Craft::$app->getDrafts()->applyDraft($allowed)->getIsDraft())->toBeFalse();
});

it('rejects saving a disabled Block whose posted Matrix row holds a nested Matrix entry that adds disabled nodes', function() {
    $f = blockRowsNestedFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsNestedCanonical($f, $uid, [blockRowsParagraph('Inner paragraph')]);

    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsNestedPosted($f, $owner, $uid, [blockRowsHeading('Inner heading')], false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');

    $owner = $f->reload($owner);
    $owner->setScenario(Element::SCENARIO_LIVE);
    $owner->setFieldValue($f->field->handle, blockRowsNestedPosted($f, $owner, $uid, [blockRowsParagraph('Changed inner paragraph')], false));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
});

it('refuses a title-only draft when a Matrix entry nested in a Matrix row in a Block holds grandfathered content, as the live check does', function() {
    $f = blockRowsNestedFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsNestedCanonical($f, $uid, [blockRowsParagraph('Inner paragraph')]);
    blockRowsStore(blockRowsInnerEntries($f, $uid, $owner)[0], $f->innerVizy, [blockRowsHeading('Grandfathered heading')]);

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->title = 'Retitled';
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    $live = $f->reload($draft);
    $live->setScenario(Element::SCENARIO_LIVE);
    expect($live->validate())->toBeFalse();

    Vizy::$plugin->getContentBaselines()->clear();
    Craft::$app->getUser()->setIdentity(null);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($f->reload($draft)))->toThrow(InvalidElementException::class);
});

it('never publishes other-site Matrix row content in a Block that adds disabled nodes', function() {
    // The document is shared across sites, and its rows' Vizy content is translated.
    [, $siteB] = VizyFixtureFactory::ensureSites(2);
    $f = new MatrixSupportFixture(fieldTranslationMethod: Field::TRANSLATION_METHOD_NONE, rowVizy: true);
    $f->rowVizy->translationMethod = Field::TRANSLATION_METHOD_SITE;
    blockRowsNarrow($f->rowVizy, [$f->rowType]);

    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $draftB = Entry::find()->id($draft->id)->siteId($siteB->id)->drafts()->status(null)->one();
    expect($draftB)->not->toBeNull();
    blockRowsStore($f->rows($uid, $draftB)[0], $f->rowVizy, [blockRowsHeading('Other-site heading')]);

    // Publishing currently copies the published site's rows to the other sites,
    // so the draft's other-site rows don't reach the canonical entry either way.
    try {
        Craft::$app->getDrafts()->applyDraft($f->reload($draft));
    } catch (InvalidElementException) {
    }

    $ownerB = Entry::find()->id($owner->id)->siteId($siteB->id)->status(null)->one();
    expect(blockRowsContent($f, $uid, $ownerB))->not->toContain('Other-site heading');
});

it('rejects publishing an unpublished draft whose other-site Matrix row in a Block adds disabled nodes', function() {
    [, $siteB] = VizyFixtureFactory::ensureSites(2);
    $f = blockRowsFixture();
    $f->rowVizy->translationMethod = Field::TRANSLATION_METHOD_SITE;
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    $uid = StringHelper::UUID();
    $entry = new Entry([
        'sectionId' => $f->owner->sectionId,
        'typeId' => $f->owner->typeId,
        'siteId' => $f->owner->siteId,
        'title' => 'Unpublished ' . StringHelper::randomString(4),
    ]);
    $entry->setScenario(Element::SCENARIO_ESSENTIALS);
    $entry->setFieldValue($f->field->handle, blockRowsDocument([$f->block($uid, blockRowsNew($f, [[blockRowsParagraph('Row')]]))]));
    expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    $draftB = Entry::find()->id($entry->id)->siteId($siteB->id)->drafts()->status(null)->one();
    expect($draftB)->not->toBeNull();
    blockRowsStore($f->rows($uid, $draftB)[0], $f->rowVizy, [blockRowsHeading('Other-site heading')]);

    $draft = Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts()->status(null)->one();
    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($entry->id)->drafts()->status(null)->exists())->toBeTrue();
});

it('still reverts to a revision whose Matrix rows in a Block hold grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    $row = $f->rows($uid, $owner)[0];
    blockRowsStore($row, $f->rowVizy, [blockRowsHeading('Grandfathered heading')]);
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $row->id])->execute();
    $user = AssetSpikeFixture::ensureAdminUser();
    $section = Craft::$app->getEntries()->getSectionById($owner->sectionId);
    $section->enableVersioning = true;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $revisionId = Craft::$app->getRevisions()->createRevision($f->reload($owner), $user->id, force: true);
    $revision = Entry::find()->id($revisionId)->siteId($owner->siteId)->revisions()->status(null)->one();

    $owner = $f->save([$f->block($uid, blockRowsNew($f, [[blockRowsParagraph('Changed')]]))], $f->reload($owner));
    expect(blockRowsContent($f, $uid, $owner))->not->toContain('Grandfathered heading');
    Vizy::$plugin->getContentBaselines()->clear();

    $restored = Craft::$app->getRevisions()->revertToRevision($revision, $user->id);
    expect(blockRowsContent($f, $uid, $restored))->toContain('Grandfathered heading');
});

it('resets the promoted row depth when checking a row throws', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Canonical row')]);
    $draft = blockRowsDraft($f, $owner, blockRowsPosted($f, $owner, $uid, [blockRowsParagraph('Draft row')]));
    $handler = static function(ModifyEditorConfigEvent $event) use ($f): void {
        if ($event->field->handle === $f->rowVizy->handle) {
            throw new RuntimeException('Row check failed');
        }
    };
    $thrown = null;

    Event::on(EditorManifests::class, EditorManifests::EVENT_MODIFY_EDITOR_CONFIG, $handler);

    try {
        Craft::$app->getDrafts()->applyDraft($draft);
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        Event::off(EditorManifests::class, EditorManifests::EVENT_MODIFY_EDITOR_CONFIG, $handler);
    }

    expect($thrown?->getMessage())->toContain('Row check failed')
        ->and((new ReflectionProperty(VizyField::class, '_promotedRowDepth'))->getValue())->toBe(0);
});

it('still applies a draft from the control panel when its Matrix rows in a Block keep grandfathered content', function() {
    $f = blockRowsFixture();
    $uid = StringHelper::UUID();
    $owner = blockRowsCanonical($f, $uid, [blockRowsParagraph('Row')]);
    blockRowsStore($f->rows($uid, $owner)[0], $f->rowVizy, [blockRowsHeading('Grandfathered heading')]);
    $owner = $f->reload($owner);

    // The control panel posts the draft's own rows, saves the draft at live,
    // then applies that same draft object.
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId()));
    $draftRow = $f->rows($uid, $draft)[0];
    $posted = blockRowsDocument([blockRowsHeading('Grandfathered heading'), blockRowsParagraph('Added in the draft')]);
    $posted['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($draftRow, $f->rowVizy);
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($draft, $f->field);
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $draftRow->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Label',
            $f->rowVizy->handle => Json::encode($posted),
        ]]],
        'sortOrder' => [$draftRow->uid],
    ];
    $draft->setFieldValue($f->field->handle, $document);
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->applyingDraft = true;
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    $draft->applyingDraft = false;

    expect(Craft::$app->getDrafts()->applyDraft($draft)->getIsDraft())->toBeFalse();
    expect(blockRowsContent($f, $uid, $owner))->toContain('Grandfathered heading')
        ->and(blockRowsContent($f, $uid, $owner))->toContain('Added in the draft');
});
