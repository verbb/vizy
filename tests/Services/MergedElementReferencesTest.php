<?php

declare(strict_types=1);

use craft\behaviors\CustomFieldBehavior;
use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries as EntriesField;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\queue\Queue;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\elements\Block;
use verbb\vizy\jobs\UpdateMergedElementReferences;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

/** A Block Type with an Entries field, and the placement UID its values are stored under. */
function mergedReferenceBlockType(): array
{
    $entries = new EntriesField(['name' => 'Merged related', 'handle' => 'mergedRelated' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($entries))->toBeTrue();
    CustomFieldBehavior::$fieldHandles[$entries->handle] = true;
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $entries->uid]]])]);
    $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Merged', 'handle' => 'merged' . StringHelper::randomString(6)]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);

    return ['typeUid' => $type->uid, 'placementUid' => $type->getFieldLayout()->getCustomFieldElements()[0]->uid];
}

/** A Vizy document with an image, a link and a Block whose relation field holds the given IDs. */
function mergedReferenceDocument(array $type, string $uid, array $relatedIds, array $nested = []): array
{
    // An unknown placement isn't a relation field, so its IDs stay as they are.
    $slots = [$type['placementUid'] => $relatedIds, 'plainPlacement' => $relatedIds];

    if ($nested !== []) {
        // A document stored as a JSON string, as some containers keep them.
        $slots['nestedPlacement'] = Json::encode($nested);
    }

    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'image', 'attrs' => ['assetUid' => $uid, 'alt' => 'Photo', 'link' => ['type' => 'asset', 'targetUid' => $uid]]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Linked', 'marks' => [['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $uid]]]],
        ]],
        ['type' => 'vizyBlock', 'attrs' => ['blockUid' => StringHelper::UUID(), 'blockTypeUid' => $type['typeUid'], 'enabled' => true, 'fieldSlots' => $slots]],
    ]];
}

function mergedReferenceRunQueue(): void
{
    $queue = Craft::$app->getQueue();

    if ($queue instanceof Queue) {
        $queue->run();
    }
}

it('points Vizy images, links and Block relations at the prevailing element after a merge', function() {
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $other = VizyFixtureFactory::entry('Other ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $alreadyBoth = VizyFixtureFactory::entry('Both ' . StringHelper::randomString(6));
    $untouched = VizyFixtureFactory::entry('Untouched ' . StringHelper::randomString(6));
    $nested = mergedReferenceDocument($type, $merged->uid, [$merged->id]);
    $placement = StringHelper::UUID();
    $contents = [
        $owner->id => [$placement => mergedReferenceDocument($type, $merged->uid, [$other->id, $merged->id], $nested)],
        $alreadyBoth->id => [$placement => mergedReferenceDocument($type, $merged->uid, [(string)$merged->id, (string)$prevailing->id])],
        $untouched->id => [$placement => mergedReferenceDocument($type, $other->uid, [$other->id, $merged->id + 100000])],
    ];

    foreach ($contents as $elementId => $content) {
        Db::update(Table::ELEMENTS_SITES, ['content' => $content], ['elementId' => $elementId]);
    }

    $untouchedBefore = (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $untouched->id])->scalar();

    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();
    mergedReferenceRunQueue();

    $stored = static fn(int $id): array => Json::decode((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->scalar())[$placement];
    $document = $stored($owner->id);

    expect($document['content'][0]['attrs']['assetUid'])->toBe($prevailing->uid)
        ->and($document['content'][0]['attrs']['link']['targetUid'])->toBe($prevailing->uid)
        ->and($document['content'][1]['content'][0]['marks'][0]['attrs']['targetUid'])->toBe($prevailing->uid)
        ->and($document['content'][2]['attrs']['fieldSlots'][$type['placementUid']])->toBe([$other->id, $prevailing->id])
        ->and($document['content'][2]['attrs']['fieldSlots']['plainPlacement'])->toBe([$other->id, $merged->id]);

    $nestedAfter = Json::decode($document['content'][2]['attrs']['fieldSlots']['nestedPlacement']);

    expect($nestedAfter['content'][0]['attrs']['assetUid'])->toBe($prevailing->uid)
        ->and($nestedAfter['content'][2]['attrs']['fieldSlots'][$type['placementUid']])->toBe([$prevailing->id])
        // Like Craft's relation fields, a field that already selects the prevailing element drops the merged one.
        ->and($stored($alreadyBoth->id)['content'][2]['attrs']['fieldSlots'][$type['placementUid']])->toBe([(string)$prevailing->id])
        ->and((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $untouched->id])->scalar())->toBe($untouchedBefore);
});

it('updates drafts, revisions, trashed elements and every site', function() {
    $sites = VizyFixtureFactory::ensureSites(2);
    $field = VizyFixtureFactory::vizyField();
    $section = VizyFixtureFactory::multisiteSection($field, 2, $sites);
    $onEverySite = static fn(string $title): \craft\elements\Entry => VizyFixtureFactory::entryOnSite($section, $field, $sites[0], $title . ' ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument($title));
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $owner = $onEverySite('Owner');
    $draft = Craft::$app->getDrafts()->createDraft($owner, 1);
    $revisionId = Craft::$app->getRevisions()->createRevision($owner, 1, force: true);
    $trashed = $onEverySite('Trashed');
    $ids = [$owner->id, $draft->id, $revisionId, $trashed->id];
    $placement = StringHelper::UUID();

    // Every site row of each element.
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => mergedReferenceDocument($type, $merged->uid, [$merged->id])]], ['elementId' => $ids]);
    expect(Craft::$app->getElements()->deleteElement($trashed))->toBeTrue();
    $rows = (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids])->count();

    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();
    mergedReferenceRunQueue();

    $contents = (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids])->column();

    expect($contents)->toHaveCount((int)$rows)
        ->and((int)$rows)->toBeGreaterThan(count($ids));

    foreach ($contents as $content) {
        $document = Json::decode($content)[$placement];
        expect($document['content'][0]['attrs']['assetUid'])->toBe($prevailing->uid)
            ->and($document['content'][2]['attrs']['fieldSlots'][$type['placementUid']])->toBe([$prevailing->id]);
    }
});

it('leaves content alone when the merge rolls back', function() {
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => mergedReferenceDocument($type, $merged->uid, [$merged->id])]], ['elementId' => $owner->id]);
    $before = (new Query())->from('{{%queue}}')->count();
    $transaction = Craft::$app->getDb()->beginTransaction();
    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();
    $transaction->rollBack();

    expect((new Query())->from('{{%queue}}')->count())->toBe($before);
});

it('finds nothing more to change on a second pass', function() {
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => mergedReferenceDocument($type, $merged->uid, [$merged->id])]], ['elementId' => $owner->id]);
    $service = Vizy::$plugin->getMergedElementReferences();
    $rewrite = $service->createRewrite($merged->id, $prevailing->id, $merged->uid, $prevailing->uid);
    expect($service->updateRange($rewrite, 0, null))->toBeGreaterThanOrEqual(1);

    // A second pass finds nothing left to change.
    expect($service->updateRange($rewrite, 0, null))->toBe(0);
});

it('queues one job per merge with the elements’ UIDs', function() {
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $before = (int)(new Query())->from('{{%queue}}')->max('id');

    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();

    $jobs = array_values(array_filter(
        // PostgreSQL returns the binary column as a stream.
        array_map(static fn(mixed $job): mixed => Craft::$app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job), (new Query())->select('job')->from('{{%queue}}')->where(['>', 'id', $before])->column()),
        static fn(mixed $job): bool => $job instanceof UpdateMergedElementReferences,
    ));

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->mergedUid)->toBe($merged->uid)
        ->and($jobs[0]->prevailingUid)->toBe($prevailing->uid);
});

it('points Vizy 3 content not yet saved since the upgrade at the prevailing element', function() {
    $type = mergedReferenceBlockType();
    $field = new \verbb\vizy\fields\VizyField(['name' => 'Merged legacy', 'handle' => 'mergedLegacy' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Vizy::$plugin->getLegacySchemaMaps()->saveProvenance($field->uid, [
        'fieldUid' => $field->uid,
        'sourceFingerprint' => 'merged-legacy-' . StringHelper::randomString(6),
        'schemaMap' => ['type-merged' => ['blockTypeUid' => $type['typeUid'], 'placementUids' => ['related' => $type['placementUid'], 'plain' => 'plainPlacement']]],
    ]);
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    $id = $merged->id;
    // Vizy 3 stored a list of nodes, named elements by ID, and kept a Block's values by its own keys.
    $legacy = [
        ['type' => 'image', 'attrs' => ['src' => "/photo.jpg#asset:{$id}:url", 'id' => $id]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Linked', 'marks' => [['type' => 'link', 'attrs' => ['href' => "{entry:{$id}@1:url}"]]]],
            ['type' => 'text', 'text' => 'Other', 'marks' => [['type' => 'link', 'attrs' => ['href' => "#entry:{$id}0:url"]]]],
        ]],
        ['type' => 'vizyBlock', 'attrs' => ['id' => 'vizy-block-1', 'values' => ['type' => 'type-merged', 'content' => ['fields' => ['related' => [(string)$id], 'plain' => [(string)$id]]]]]],
    ];
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => $legacy]], ['elementId' => $owner->id]);

    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();
    mergedReferenceRunQueue();

    $after = Json::decode((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id])->scalar())[$placement];

    expect($after[0]['attrs'])->toEqual(['src' => "/photo.jpg#asset:{$prevailing->id}:url", 'id' => $prevailing->id])
        ->and($after[1]['content'][0]['marks'][0]['attrs']['href'])->toBe("{entry:{$prevailing->id}@1:url}")
        // A longer ID that starts with the merged one is another element.
        ->and($after[1]['content'][1]['marks'][0]['attrs']['href'])->toBe("#entry:{$id}0:url")
        ->and($after[2]['attrs']['values']['content']['fields'])->toEqual(['related' => [(string)$prevailing->id], 'plain' => [(string)$id]]);
});

it('leaves content alone when the merged element is live when the job runs', function() {
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => mergedReferenceDocument($type, $merged->uid, [$merged->id])]], ['elementId' => $owner->id]);
    $before = (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id])->scalar();

    // As when a queue outside the database keeps the job of a merge that rolled back.
    (new UpdateMergedElementReferences([
        'mergedElementId' => $merged->id,
        'prevailingElementId' => $prevailing->id,
        'mergedUid' => $merged->uid,
        'prevailingUid' => $prevailing->uid,
    ]))->execute(Craft::$app->getQueue());

    expect((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id])->scalar())->toBe($before);
});

it('updates rows in every range of row IDs and resumes where an earlier job stopped', function() {
    $type = mergedReferenceBlockType();
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $earlier = VizyFixtureFactory::entry('Earlier ' . StringHelper::randomString(6));
    $owner = VizyFixtureFactory::entry('Owner ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    $content = [$placement => mergedReferenceDocument($type, $merged->uid, [$merged->id])];
    Db::update(Table::ELEMENTS_SITES, ['content' => $content], ['elementId' => [$earlier->id, $owner->id]]);
    $rowId = (int)(new Query())->select('id')->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id])->min('id');
    $service = Vizy::$plugin->getMergedElementReferences();
    $range = \verbb\vizy\services\MergedElementReferences::RANGE_SIZE;
    $rewrite = $service->createRewrite($merged->id, $prevailing->id, $merged->uid, $prevailing->uid);
    $earlierRowId = (int)(new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $earlier->id])->max('id');
    expect($earlierRowId)->toBeLessThan($rowId);

    // A range that ends just before the row leaves it, and the next one updates it.
    expect($service->updateRange($rewrite, $earlierRowId, $rowId - 1))->toBe(0)
        ->and($service->updateRange($rewrite, $rowId - 1, $rowId - 1 + $range))->toBeGreaterThanOrEqual(1);

    // A job carrying on from an earlier one starts after the rows that one updated.
    Db::update(Table::ELEMENTS_SITES, ['content' => $content], ['elementId' => $owner->id]);
    $maxId = (int)(new Query())->from(Table::ELEMENTS_SITES)->max('id');
    expect(Craft::$app->getElements()->deleteElement($merged))->toBeTrue();
    (new UpdateMergedElementReferences([
        'mergedElementId' => $merged->id,
        'prevailingElementId' => $prevailing->id,
        'mergedUid' => $merged->uid,
        'prevailingUid' => $prevailing->uid,
        'afterRowId' => $rowId - 1,
    ]))->execute(Craft::$app->getQueue());

    $document = static fn(int $elementId): array => Json::decode((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $elementId])->scalar())[$placement];
    expect($document($owner->id)['content'][0]['attrs']['assetUid'])->toBe($prevailing->uid)
        // The earlier job already read the rows up to where this one starts.
        ->and($document($earlier->id)['content'][0]['attrs']['assetUid'])->toBe($merged->uid)
        ->and($maxId)->toBeGreaterThanOrEqual($rowId);
});

it('points Vizy 3 content stored as an encoded string at the prevailing element', function() {
    $type = mergedReferenceBlockType();
    $field = new \verbb\vizy\fields\VizyField(['name' => 'Merged encoded', 'handle' => 'mergedEncoded' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Vizy::$plugin->getLegacySchemaMaps()->saveProvenance($field->uid, [
        'fieldUid' => $field->uid,
        'sourceFingerprint' => 'merged-encoded-' . StringHelper::randomString(6),
        'schemaMap' => ['type-encoded' => ['blockTypeUid' => $type['typeUid'], 'placementUids' => ['related' => $type['placementUid']]]],
    ]);
    $merged = VizyFixtureFactory::entry('Merged ' . StringHelper::randomString(6));
    $prevailing = VizyFixtureFactory::entry('Prevailing ' . StringHelper::randomString(6));
    $relationOnly = VizyFixtureFactory::entry('Relation only ' . StringHelper::randomString(6));
    $imageOnly = VizyFixtureFactory::entry('Image only ' . StringHelper::randomString(6));
    $placement = StringHelper::UUID();
    $id = (string)$merged->id;
    // Vizy 3 saved its document as a JSON string, with no reference tag or UID to find it by.
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => Json::encode([
        ['type' => 'vizyBlock', 'attrs' => ['id' => 'vizy-block-1', 'values' => ['type' => 'type-encoded', 'content' => ['fields' => ['related' => [$id]]]]]],
    ])]], ['elementId' => $relationOnly->id]);
    Db::update(Table::ELEMENTS_SITES, ['content' => [$placement => Json::encode([
        ['type' => 'image', 'attrs' => ['src' => '/photo.jpg', 'id' => $id]],
    ])]], ['elementId' => $imageOnly->id]);

    expect(Craft::$app->getElements()->mergeElementsByIds($merged->id, $prevailing->id))->toBeTrue();
    mergedReferenceRunQueue();

    $stored = static fn(int $elementId): array => Json::decode(Json::decode((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $elementId])->scalar())[$placement]);

    expect($stored($relationOnly->id)[0]['attrs']['values']['content']['fields']['related'])->toBe([(string)$prevailing->id])
        ->and($stored($imageOnly->id)[0]['attrs']['id'])->toBe((string)$prevailing->id);
});
