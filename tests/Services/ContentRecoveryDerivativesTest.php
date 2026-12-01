<?php

declare(strict_types=1);

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\queue\jobs\PruneRevisions;
use craft\services\Drafts;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\console\controllers\RecoveryController;
use verbb\vizy\db\Table as VizyTable;
use verbb\vizy\migrations\m261202_110100_prune_orphaned_content_recovery;
use verbb\vizy\Vizy;
use yii\base\Event;
use yii\console\ExitCode;

/** Recovery reasons for one owner, oldest first. */
function recoveryDerivativeReasons(int $ownerId): array
{
    return (new Query())->select('reason')->from(VizyTable::CONTENT_RECOVERY)
        ->where(['ownerId' => $ownerId])
        ->orderBy(['id' => SORT_ASC])
        ->column();
}

function recoveryDerivativeIds(int $ownerId, string $reason): array
{
    return array_map('intval', (new Query())->select('id')->from(VizyTable::CONTENT_RECOVERY)
        ->where(['ownerId' => $ownerId, 'reason' => $reason])
        ->orderBy(['id' => SORT_ASC])
        ->column());
}

function recoveryDerivativeSave(Entry $element, string $text): void
{
    $element->setFieldValue(VizyFixtureFactory::vizyField()->handle, VizyFixtureFactory::paragraphDocument($text));
    expect(Craft::$app->getElements()->saveElement($element))->toBeTrue();
}

function recoveryDerivativeText(int $entryId): ?string
{
    $entry = Entry::find()->id($entryId)->status(null)->one();
    $document = $entry->getFieldValue(VizyFixtureFactory::vizyField()->handle);

    return $document->toArray()['content'][0]['content'][0]['text'] ?? null;
}

it('keeps no recovery records for a draft Craft deletes after applying it', function(bool $provisional) {
    $entry = VizyFixtureFactory::entry('Applied draft ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Canonical'));
    $draft = Craft::$app->getDrafts()->createDraft($entry, AssetSpikeFixture::ensureAdminUser()->id, provisional: $provisional);

    foreach (['Draft 1', 'Draft 2'] as $text) {
        recoveryDerivativeSave($draft, $text);
    }

    // While the draft exists, its autosave history is kept as before.
    expect(recoveryDerivativeReasons($draft->id))->toBe(['owner-save', 'owner-save']);

    Craft::$app->getDrafts()->applyDraft($draft);

    // Its content now lives in the canonical entry, and Craft can't bring a deleted draft back.
    expect(recoveryDerivativeReasons($draft->id))->toBe([])
        ->and(recoveryDerivativeText($entry->id))->toBe('Draft 2')
        ->and(recoveryDerivativeReasons($entry->id))->toContain('owner-save');
})->with([
    'draft' => [false],
    'provisional draft' => [true],
]);

it('keeps the deletion record of a draft discarded after applying it failed', function() {
    $entry = VizyFixtureFactory::entry('Failed apply ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Canonical'));
    $draft = Craft::$app->getDrafts()->createDraft($entry, AssetSpikeFixture::ensureAdminUser()->id);
    recoveryDerivativeSave($draft, 'Unapplied draft');

    // Craft fires no after event when applying fails, as in a queue worker or script.
    $refuse = static function(): void {
        throw new RuntimeException('Refused by the test.');
    };
    Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $refuse);

    try {
        expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(RuntimeException::class, 'Refused by the test.');
    } finally {
        Event::off(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $refuse);
    }

    // Later in the same process, the author's discard keeps the draft's content.
    $discarded = Entry::find()->id($draft->id)->drafts()->status(null)->one();
    expect(Craft::$app->getElements()->deleteElement($discarded, true))->toBeTrue()
        ->and(recoveryDerivativeReasons($draft->id))->toBe(['owner-save', 'owner-deletion']);
});

it('keeps no recovery records for revisions Craft prunes', function() {
    $entry = VizyFixtureFactory::entry('Pruned revisions ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Revision 0'));
    $revisionIds = [];

    foreach (range(1, 3) as $index) {
        $revisionIds[] = Craft::$app->getRevisions()->createRevision($entry, force: true);
        recoveryDerivativeSave($entry, "Revision {$index}");
    }

    (new PruneRevisions([
        'elementType' => Entry::class,
        'canonicalId' => $entry->id,
        'siteId' => $entry->siteId,
        'maxRevisions' => 1,
    ]))->execute(Craft::$app->getQueue());

    expect(Entry::find()->revisionOf($entry->id)->status(null)->ids())->toBe([end($revisionIds)]);

    foreach (array_slice($revisionIds, 0, 2) as $revisionId) {
        expect(recoveryDerivativeReasons($revisionId))->toBe([]);
    }
});

it('keeps the deletion record when an author deletes an owner or discards a draft', function() {
    $entry = VizyFixtureFactory::entry('Deleted owner ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Before deletion'));
    $draft = Craft::$app->getDrafts()->createDraft($entry, AssetSpikeFixture::ensureAdminUser()->id);
    recoveryDerivativeSave($draft, 'Discarded draft');

    // A discarded draft holds content that exists nowhere else.
    expect(Craft::$app->getElements()->deleteElement($draft, true))->toBeTrue()
        ->and(recoveryDerivativeReasons($draft->id))->toBe(['owner-save', 'owner-deletion']);

    expect(Craft::$app->getElements()->deleteElement($entry))->toBeTrue()
        ->and(recoveryDerivativeReasons($entry->id))->toBe(['owner-deletion']);

    $hardDeleted = VizyFixtureFactory::entry('Hard deleted owner ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Before deletion'));
    expect(Craft::$app->getElements()->deleteElement($hardDeleted, true))->toBeTrue()
        ->and(recoveryDerivativeReasons($hardDeleted->id))->toBe(['owner-deletion']);
});

it('prunes only automatic records whose owner can never be restored', function() {
    $recovery = Vizy::$plugin->getContentRecovery();
    $field = VizyFixtureFactory::vizyField();
    $suffix = StringHelper::randomString(6);
    $creatorId = AssetSpikeFixture::ensureAdminUser()->id;

    // A live owner and one of its drafts.
    $live = VizyFixtureFactory::entry("Live {$suffix}", VizyFixtureFactory::paragraphDocument('Live 1'));
    recoveryDerivativeSave($live, 'Live 2');
    $draft = Craft::$app->getDrafts()->createDraft($live, $creatorId);
    recoveryDerivativeSave($draft, 'Live draft');

    // A trashed owner can still be restored through Craft, and its records with it.
    $trashed = VizyFixtureFactory::entry("Trashed {$suffix}", VizyFixtureFactory::paragraphDocument('Trashed 1'));
    recoveryDerivativeSave($trashed, 'Trashed 2');
    expect(Craft::$app->getElements()->deleteElement($trashed))->toBeTrue();

    // A discarded draft and a hard-deleted owner are gone for good.
    $discarded = Craft::$app->getDrafts()->createDraft($live, $creatorId);
    recoveryDerivativeSave($discarded, 'Discarded');
    expect(Craft::$app->getElements()->deleteElement($discarded, true))->toBeTrue();

    $gone = VizyFixtureFactory::entry("Gone {$suffix}", VizyFixtureFactory::paragraphDocument('Gone 1'));
    recoveryDerivativeSave($gone, 'Gone 2');
    $recovery->capture($gone, $field, 'before-schema-upgrade');
    // A later change, so the deletion record isn't the same state as the checkpoint.
    recoveryDerivativeSave($gone, 'Gone 3');
    expect(Craft::$app->getElements()->deleteElement($gone, true))->toBeTrue();

    $expected = [
        $live->id => ['owner-save'],
        $draft->id => ['owner-save'],
        $trashed->id => ['owner-save', 'owner-deletion'],
        $discarded->id => ['owner-save', 'owner-deletion'],
        $gone->id => ['owner-save', 'before-schema-upgrade', 'owner-deletion'],
    ];

    foreach ($expected as $ownerId => $reasons) {
        expect(recoveryDerivativeReasons($ownerId))->toBe($reasons);
    }

    // Only the owner-save rows of owners that no longer exist are removed, and
    // restore() refuses exactly those because their owner can't come back.
    $orphaned = [...recoveryDerivativeIds($discarded->id, 'owner-save'), ...recoveryDerivativeIds($gone->id, 'owner-save')];

    foreach ($orphaned as $id) {
        expect(fn() => $recovery->restore($id))->toThrow(RuntimeException::class, 'Restore the original owner');
    }

    expect((new RecoveryController('recovery', Vizy::$plugin))->actionPrune())->toBe(ExitCode::OK)
        ->and((new Query())->from(VizyTable::CONTENT_RECOVERY)->where(['id' => $orphaned])->exists())->toBeFalse();

    $expected[$discarded->id] = ['owner-deletion'];
    $expected[$gone->id] = ['before-schema-upgrade', 'owner-deletion'];

    foreach ($expected as $ownerId => $reasons) {
        expect(recoveryDerivativeReasons($ownerId))->toBe($reasons);
    }

    // The kept record of the trashed owner still restores once the owner is back.
    expect(Craft::$app->getElements()->restoreElement($trashed))->toBeTrue();
    $recovery->restore(recoveryDerivativeIds($trashed->id, 'owner-save')[0]);
    expect(recoveryDerivativeText($trashed->id))->toBe('Trashed 1');
});

it('prunes existing unrestorable automatic records in batches when updating, and can run again', function() {
    $db = Craft::$app->getDb();
    $live = VizyFixtureFactory::entry('Migration live ' . StringHelper::randomString(6), VizyFixtureFactory::paragraphDocument('Live'));
    $goneOwnerId = (int)(new Query())->from('{{%elements}}')->max('id') + 1000000;
    $fieldUid = VizyFixtureFactory::vizyField()->uid;
    $rows = [];
    $row = static function(int $ownerId, string $reason, int $index) use ($fieldUid): array {
        $snapshot = Json::encode(['ownerId' => $ownerId, 'reason' => $reason, 'index' => $index]);

        return [$ownerId, $fieldUid, hash('sha256', $snapshot), $snapshot, $reason, gmdate('Y-m-d H:i:s')];
    };

    // More orphans than one batch holds, interleaved with rows that must stay.
    foreach (range(1, 1201) as $index) {
        $rows[] = $row($goneOwnerId, 'owner-save', $index);

        if ($index % 400 === 0) {
            $rows[] = $row($goneOwnerId, 'owner-deletion', $index);
            $rows[] = $row($goneOwnerId, 'before-schema-upgrade', $index);
            $rows[] = $row((int)$live->id, 'owner-save', $index);
        }
    }

    try {
        $db->createCommand()->batchInsert(VizyTable::CONTENT_RECOVERY, ['ownerId', 'fieldUid', 'snapshotHash', 'snapshotJson', 'reason', 'dateCreated'], $rows)->execute();
        $migration = new m261202_110100_prune_orphaned_content_recovery();

        expect($migration->safeUp())->toBeTrue()
            ->and(recoveryDerivativeIds($goneOwnerId, 'owner-save'))->toBe([])
            ->and(recoveryDerivativeIds($goneOwnerId, 'owner-deletion'))->toHaveCount(3)
            ->and(recoveryDerivativeIds($goneOwnerId, 'before-schema-upgrade'))->toHaveCount(3)
            ->and(recoveryDerivativeIds($live->id, 'owner-save'))->toHaveCount(3);

        $remaining = (int)(new Query())->from(VizyTable::CONTENT_RECOVERY)->count();

        expect($migration->safeUp())->toBeTrue()
            ->and((int)(new Query())->from(VizyTable::CONTENT_RECOVERY)->count())->toBe($remaining);
    } finally {
        $db->createCommand()->delete(VizyTable::CONTENT_RECOVERY, ['ownerId' => [$goneOwnerId, $live->id]])->execute();
    }
});
