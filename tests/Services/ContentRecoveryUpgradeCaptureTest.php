<?php

declare(strict_types=1);

use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\events\PopulateElementEvent;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\db\Table;
use verbb\vizy\fields\VizyField;
use verbb\vizy\Vizy;
use yii\base\Event;

it('snapshots every owner of the upgraded fields without loading unrelated elements', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $field = new VizyField(['name' => 'Upgraded body', 'handle' => 'upgradedBody' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $section = VizyFixtureFactory::multisiteSection($field, 1, [$site]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Upgrade owner', VizyFixtureFactory::paragraphDocument('Owner'));
    $draft = Craft::$app->getDrafts()->createDraft($owner);
    $revisionId = Craft::$app->getRevisions()->createRevision($owner, force: true);
    $trashed = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Trashed owner', VizyFixtureFactory::paragraphDocument('Trashed'));
    expect(Craft::$app->getElements()->deleteElement($trashed))->toBeTrue();

    // An element on a layout without the upgraded field, holding another Vizy field.
    $otherField = new VizyField(['name' => 'Other body', 'handle' => 'otherBody' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($otherField))->toBeTrue();
    $otherSection = VizyFixtureFactory::multisiteSection($otherField, 1, [$site]);
    $unrelated = VizyFixtureFactory::entryOnSite($otherSection, $otherField, $site, 'Unrelated', VizyFixtureFactory::paragraphDocument('Other'));

    // Saving and deleting the fixtures took their own snapshots. Clear this test field's rows so
    // every row below comes from the upgrade capture.
    Craft::$app->getDb()->createCommand()->delete(Table::CONTENT_RECOVERY, ['fieldUid' => [$field->uid, $otherField->uid]])->execute();
    $hydrated = [];
    $handler = static function(PopulateElementEvent $event) use (&$hydrated): void {
        $hydrated[] = (int)$event->element->id;
    };
    Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $handler);

    try {
        Vizy::$plugin->getContentRecovery()->captureUpgrade([$field->uid]);
    } finally {
        Event::off(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $handler);
    }

    $snapshotted = (new Query())->select('ownerId')->from(Table::CONTENT_RECOVERY)
        ->where(['fieldUid' => $field->uid, 'reason' => 'before-schema-upgrade'])->column();
    $expected = [(int)$owner->id, (int)$draft->id, $revisionId, (int)$trashed->id];
    sort($expected);
    $snapshotted = array_map('intval', $snapshotted);
    sort($snapshotted);

    expect($snapshotted)->toBe($expected)
        ->and((new Query())->from(Table::CONTENT_RECOVERY)->where(['fieldUid' => $otherField->uid, 'reason' => 'before-schema-upgrade'])->exists())->toBeFalse()
        ->and($hydrated)->not->toContain((int)$unrelated->id)
        ->and(array_diff(array_unique($hydrated), $expected))->toBe([]);
});

it('snapshots owners whose stored field layout was soft-deleted, as an entry type merge leaves them', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $field = new VizyField(['name' => 'Merged body', 'handle' => 'mergedBody' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $section = VizyFixtureFactory::multisiteSection($field, 1, [$site]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Merged owner', VizyFixtureFactory::paragraphDocument('Merged'));

    // Craft's entry type merge moves entries to the kept type and soft-deletes the other type's
    // layout, but leaves `elements.fieldLayoutId` pointing at it.
    $mergedLayout = new craft\models\FieldLayout(['type' => Entry::class]);
    $mergedLayout->setTabs([new craft\models\FieldLayoutTab([
        'layout' => $mergedLayout,
        'name' => 'Content',
        'elements' => [['type' => craft\fieldlayoutelements\CustomField::class, 'fieldUid' => $field->uid]],
    ])]);
    expect(Craft::$app->getFields()->saveLayout($mergedLayout))->toBeTrue()
        ->and(Craft::$app->getFields()->deleteLayout($mergedLayout))->toBeTrue();
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS, ['fieldLayoutId' => $mergedLayout->id], ['id' => $owner->id])->execute();
    Craft::$app->getDb()->createCommand()->delete(Table::CONTENT_RECOVERY, ['fieldUid' => $field->uid])->execute();

    Vizy::$plugin->getContentRecovery()->captureUpgrade([$field->uid]);

    $snapshotted = (new Query())->select('ownerId')->from(Table::CONTENT_RECOVERY)
        ->where(['fieldUid' => $field->uid, 'reason' => 'before-schema-upgrade'])->column();

    expect(array_map('intval', $snapshotted))->toBe([(int)$owner->id]);
});

it('snapshots owners whose stored field layout is gone, from the content they hold', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $field = new VizyField(['name' => 'Orphaned body', 'handle' => 'orphanedBody' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $section = VizyFixtureFactory::multisiteSection($field, 1, [$site]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Orphaned owner', VizyFixtureFactory::paragraphDocument('Orphaned'));
    $other = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Empty owner', VizyFixtureFactory::paragraphDocument('Empty'));

    // Garbage collection hard-deletes a merged type's soft-deleted layout, and the foreign key
    // then clears `elements.fieldLayoutId`. Only the stored content still points at the field.
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS, ['fieldLayoutId' => null], ['id' => [$owner->id, $other->id]])->execute();
    $row = (new Query())->select(['id', 'content'])->from(craft\db\Table::ELEMENTS_SITES)->where(['elementId' => $other->id])->one();
    $content = is_string($row['content']) ? craft\helpers\Json::decode($row['content']) : (array)$row['content'];
    $content = array_diff_key($content, array_flip(array_map(
        static fn($placement) => $placement->uid,
        array_filter($other->getFieldLayout()->getCustomFieldElements(), static fn($placement) => $placement->getFieldUid() === $field->uid),
    )));
    Craft::$app->getDb()->createCommand()->update(craft\db\Table::ELEMENTS_SITES, ['content' => $content ?: null], ['id' => $row['id']])->execute();
    Craft::$app->getDb()->createCommand()->delete(Table::CONTENT_RECOVERY, ['fieldUid' => $field->uid])->execute();

    Vizy::$plugin->getContentRecovery()->captureUpgrade([$field->uid]);

    $snapshotted = (new Query())->select('ownerId')->from(Table::CONTENT_RECOVERY)
        ->where(['fieldUid' => $field->uid, 'reason' => 'before-schema-upgrade'])->column();

    expect(array_map('intval', $snapshotted))->toBe([(int)$owner->id]);
});
