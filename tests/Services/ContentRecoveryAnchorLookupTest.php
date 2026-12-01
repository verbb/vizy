<?php

declare(strict_types=1);

use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\MatrixSupportFixture;
use verbb\vizy\db\Table as VizyTable;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\migrations\m261202_110200_element_uid_index;
use verbb\vizy\Vizy;

function anchorLookupUidIndexes(): array
{
    Craft::$app->getDb()->getSchema()->refreshTableSchema(Table::ELEMENTS);

    return array_keys(array_filter(
        Craft::$app->getDb()->getSchema()->findIndexes(Table::ELEMENTS),
        static fn(array $index): bool => $index['columns'] === ['uid'],
    ));
}

/** Rows MySQL has read by scanning, as opposed to looking up by key. */
function anchorLookupScannedRows(): int
{
    $rows = Craft::$app->getDb()->createCommand(
        "SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_next', 'Handler_read_prev', 'Handler_read_rnd_next')",
    )->queryAll();

    return (int)array_sum(array_map('intval', array_column($rows, 'Value')));
}

it('indexes element UIDs once, on install and when updating', function() {
    $ours = Craft::$app->getDb()->getSchema()->getRawTableName(m261202_110200_element_uid_index::INDEX);
    expect(anchorLookupUidIndexes())->toBe([$ours]);

    $migration = new m261202_110200_element_uid_index();

    expect($migration->safeUp())->toBeTrue()
        ->and($migration->safeUp())->toBeTrue()
        ->and(anchorLookupUidIndexes())->toBe([$ours]);

    // A site updating from 4.1 has no index yet.
    try {
        expect($migration->safeDown())->toBeTrue()
            ->and(anchorLookupUidIndexes())->toBe([]);
    } finally {
        expect($migration->safeUp())->toBeTrue()
            ->and(anchorLookupUidIndexes())->toBe([$ours]);
    }
});

it('leaves a UID index it didn’t create in place', function() {
    $migration = new m261202_110200_element_uid_index();
    $other = '{{%idx_other_elements_uid}}';

    try {
        expect($migration->safeDown())->toBeTrue();
        $migration->createIndex($other, Table::ELEMENTS, ['uid'], false);
        $otherName = Craft::$app->getDb()->getSchema()->getRawTableName($other);

        // Updating skips it because a UID index exists, and rolling back keeps it.
        expect($migration->safeUp())->toBeTrue()
            ->and(anchorLookupUidIndexes())->toBe([$otherName])
            ->and($migration->safeDown())->toBeTrue()
            ->and(anchorLookupUidIndexes())->toBe([$otherName]);
    } finally {
        $migration->dropIndexIfExists(Table::ELEMENTS, ['uid'], false);
        expect($migration->safeUp())->toBeTrue()
            ->and(anchorLookupUidIndexes())->toHaveCount(1);
    }
});

it('finds an owner’s Matrix anchors without reading every anchor on the install', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        $this->markTestSkipped('Counts rows read with MySQL handler statistics.');
    }

    $f = new MatrixSupportFixture();
    $owner = $f->save([$f->block(StringHelper::UUID(), $f->payload(['Indexed lookup']))]);
    $recovery = Vizy::$plugin->getContentRecovery();
    $expected = $recovery->snapshot($owner, $f->field);

    // Both lookups are in play: the stored anchor UID and the owner's Block UID.
    expect($expected['references'])->toHaveCount(1)
        ->and($expected['tables'][VizyTable::MATRIX_ANCHORS])->toHaveCount(1);

    // Subtract what reading the statistics costs, and what the rest of the snapshot reads.
    $start = anchorLookupScannedRows();
    $overhead = anchorLookupScannedRows() - $start;
    $snapshotRows = static function() use ($recovery, $owner, $f, $overhead): array {
        $before = anchorLookupScannedRows();
        $snapshot = $recovery->snapshot($owner, $f->field);

        return [$snapshot, anchorLookupScannedRows() - $before - $overhead];
    };
    [, $baseline] = $snapshotRows();

    // Another owner's anchors, as on an install with many entries, drafts and revisions.
    $count = 5000;
    $firstId = (int)(new Query())->from(Table::ELEMENTS)->max('id') + 1;
    $now = Db::prepareDateForDb(new DateTime());
    $elements = [[$firstId, Entry::class, true, false, $now, $now, StringHelper::UUID()]];
    $anchors = [];

    foreach (range(1, $count) as $offset) {
        $elements[] = [$firstId + $offset, MatrixAnchor::class, true, false, $now, $now, StringHelper::UUID()];
        $anchors[] = [$firstId + $offset, (int)$f->field->id, StringHelper::UUID(), $firstId, ''];
    }

    try {
        $db->createCommand()->batchInsert(Table::ELEMENTS, ['id', 'type', 'enabled', 'archived', 'dateCreated', 'dateUpdated', 'uid'], $elements)->execute();
        $db->createCommand()->batchInsert(VizyTable::MATRIX_ANCHORS, ['id', 'vizyFieldId', 'blockInstanceId', 'parentOwnerId', 'documentKey'], $anchors)->execute();
        $db->createCommand('ANALYZE TABLE ' . $db->quoteTableName(Table::ELEMENTS) . ', ' . $db->quoteTableName(VizyTable::MATRIX_ANCHORS))->queryAll();

        [$snapshot, $scanned] = $snapshotRows();

        // The extra anchors don't change the snapshot or how much of the install it reads.
        expect($snapshot)->toBe($expected)
            ->and($scanned - $baseline)->toBeLessThan(intdiv($count, 10));
    } finally {
        $db->createCommand()->delete(Table::ELEMENTS, ['between', 'id', $firstId, $firstId + $count])->execute();
    }
});
