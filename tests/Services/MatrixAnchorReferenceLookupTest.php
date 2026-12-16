<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\Vizy;

/** Runs the callback and returns the searches of every element's stored content it made. */
function matrixReferenceScans(Closure $callback): array
{
    $logger = Yii::getLogger();
    $db = Craft::$app->getDb();
    [$flushInterval, $logging, $profiling] = [$logger->flushInterval, $db->enableLogging, $db->enableProfiling];
    $logger->flushInterval = 0;
    $db->enableLogging = $db->enableProfiling = true;
    $offset = count($logger->getProfiling());

    try {
        $callback();
        $profiles = array_slice($logger->getProfiling(), $offset);
    } finally {
        [$logger->flushInterval, $db->enableLogging, $db->enableProfiling] = [$flushInterval, $logging, $profiling];
    }

    // A search limited to some elements reads them by ID, so only count the ones that read every element. A search
    // of every element reads it a range of row IDs at a time, so only count its first range.
    return array_values(array_filter(array_map(static fn(array $profile): string => (string)$profile['info'], $profiles), static fn(string $sql): bool => stripos($sql, 'CAST(') !== false
        && stripos($sql, ' LIKE ') !== false
        && !preg_match('/["`]id["`] > [1-9]/', $sql)
        && !preg_match('/["`]?elementId["`]?\s*(=|IN\b)/i', preg_replace('/NOT \([^)]*\)/i', '', $sql))));
}

/** Writes a block that names the anchor into another element's stored content. */
function matrixReferenceContent(string $blockUid, string $anchorUid): array
{
    return [StringHelper::UUID() => ['type' => 'doc', 'content' => [
        ['type' => 'vizyBlock', 'attrs' => ['blockUid' => $blockUid, 'matrixAnchorUid' => $anchorUid]],
    ]]];
}

function matrixReferenceAnchors(MatrixSupportFixture $f, array $blockUids): array
{
    $owner = $f->reload();

    return array_map(static fn(string $uid): MatrixAnchor => Vizy::$plugin->getAnchors()->getAnchor($owner, $f->field, $uid), $blockUids);
}

it('searches stored content once when a save checks several blocks’ Matrix anchors', function() {
    $f = new MatrixSupportFixture();
    $blockUids = array_map(static fn(): string => StringHelper::UUID(), range(1, 5));
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    $anchors = matrixReferenceAnchors($f, $blockUids);

    $scans = matrixReferenceScans(function() use ($anchors): void {
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($anchors as $anchor) {
                expect(Vizy::$plugin->getAnchors()->hasExternalReferences($anchor))->toBeFalse();
            }
        } finally {
            $transaction->rollBack();
        }
    });

    expect($scans)->toHaveCount(1);
});

it('finds Matrix anchor references in trashed elements, drafts and revisions', function(string $holder) {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(['Referenced'])), $blockUids));
    [$referenced, $other, $last] = matrixReferenceAnchors($f, $blockUids);

    $element = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    $elementId = match ($holder) {
        'draft' => Craft::$app->getDrafts()->createDraft($element, 1, 'Reference draft')->id,
        'revision' => Craft::$app->getRevisions()->createRevision($element, 1, force: true),
        default => $element->id,
    };
    Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[0], $referenced->uid)], ['elementId' => $elementId]);

    if ($holder === 'trashed') {
        expect(Craft::$app->getElements()->deleteElement($element))->toBeTrue();
    }

    $anchors = Vizy::$plugin->getAnchors();
    $ids = static fn(array $found): array => array_map(static fn(MatrixAnchor $anchor): int => (int)$anchor->id, $found);
    expect($ids($anchors->getExternallyReferencedAnchors([$referenced, $other, $last])))->toBe([(int)$referenced->id]);

    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        expect($ids($anchors->getExternallyReferencedAnchors([$other, $last, $referenced])))->toBe([(int)$referenced->id])
            ->and($anchors->hasExternalReferences($other))->toBeFalse()
            ->and($anchors->hasExternalReferences($referenced))->toBeTrue();
    } finally {
        $transaction->rollBack();
    }
})->with(['entry', 'trashed', 'draft', 'revision']);

it('finds Matrix anchor references written by a later save in the same transaction', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor] = matrixReferenceAnchors($f, $blockUids);
    $holder = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    $anchors = Vizy::$plugin->getAnchors();
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        expect($anchors->hasExternalReferences($anchor))->toBeFalse();

        // The element is saved through Craft, and its stored content gains the reference during that save.
        $write = static function() use ($holder, $blockUids, $anchor): void {
            Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[0], $anchor->uid)], ['elementId' => $holder->id]);
        };
        $holder->on(Entry::EVENT_AFTER_SAVE, $write);
        expect(Craft::$app->getElements()->saveElement($holder))->toBeTrue();
        $holder->off(Entry::EVENT_AFTER_SAVE, $write);
        expect($anchors->hasExternalReferences($anchor))->toBeTrue();

        // Content written without element events is only seen once the index is reset, as raw content writes do.
        $other = VizyFixtureFactory::entry('Raw reference holder ' . StringHelper::randomString(6));
        [, $second] = matrixReferenceAnchors($f, $blockUids);
        expect($anchors->hasExternalReferences($second))->toBeFalse();
        Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[1], $second->uid)], ['elementId' => $other->id]);
        $anchors->resetReferenceIndex();
        expect($anchors->hasExternalReferences($second))->toBeTrue();
    } finally {
        $transaction->rollBack();
    }

    expect($anchors->hasExternalReferences($anchor))->toBeFalse();
});

it('keeps an owner’s Matrix anchors from being deleted while their content is referenced', function() {
    $f = new MatrixSupportFixture();
    $blockUid = StringHelper::UUID();
    $f->save([$f->block($blockUid, $f->payload(['Referenced']))]);
    [$anchor] = matrixReferenceAnchors($f, [$blockUid]);
    $holder = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUid, $anchor->uid)], ['elementId' => $holder->id]);

    expect(fn() => Craft::$app->getElements()->deleteElement($f->reload(), true))->toThrow(RuntimeException::class, 'Cannot delete this owner');
    expect(Entry::find()->id($f->owner->id)->status(null)->exists())->toBeTrue();
});

it('reads an element again after a savepoint that removed its reference rolls back', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor] = matrixReferenceAnchors($f, $blockUids);
    $holder = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[0], $anchor->uid)], ['elementId' => $holder->id]);
    $anchors = Vizy::$plugin->getAnchors();
    $db = Craft::$app->getDb();
    $transaction = $db->beginTransaction();

    try {
        // The element drops the reference in a savepoint, before any check has searched in this transaction.
        $savepoint = $db->beginTransaction();
        $clear = static function() use ($holder): void {
            Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => null], ['elementId' => $holder->id]);
        };
        $holder->on(Entry::EVENT_AFTER_SAVE, $clear);
        expect(Craft::$app->getElements()->saveElement($holder))->toBeTrue();
        $holder->off(Entry::EVENT_AFTER_SAVE, $clear);
        expect($anchors->hasExternalReferences($anchor))->toBeFalse();
        $savepoint->rollBack();

        expect($anchors->hasExternalReferences($anchor))->toBeTrue();
    } finally {
        $transaction->rollBack();
    }
});

it('keeps what a transaction searched until its outermost commit', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor] = matrixReferenceAnchors($f, $blockUids);
    $anchors = Vizy::$plugin->getAnchors();
    $db = Craft::$app->getDb();
    $check = fn() => expect($anchors->hasExternalReferences($anchor))->toBeFalse();

    $transaction = $db->beginTransaction();
    expect(matrixReferenceScans($check))->toHaveCount(1);
    $inner = $db->beginTransaction();
    $inner->commit();
    expect(matrixReferenceScans($check))->toHaveCount(0);
    $transaction->commit();

    $transaction = $db->beginTransaction();

    try {
        expect(matrixReferenceScans($check))->toHaveCount(1);
    } finally {
        $transaction->rollBack();
    }
});

it('reads an element again after the raw content API writes a reference into it', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor] = matrixReferenceAnchors($f, $blockUids);
    $text = new \craft\fields\PlainText(['name' => 'Raw reference', 'handle' => 'rawReference' . StringHelper::randomString(6)]);
    expect(Craft::$app->getFields()->saveField($text))->toBeTrue();
    $holder = VizyFixtureFactory::entry('Raw reference holder ' . StringHelper::randomString(6));
    $layout = $holder->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $placement = new \craft\fieldlayoutelements\CustomField($text, ['uid' => StringHelper::UUID()]);
    $tab->setElements([...$tab->getElements(), $placement]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => [$placement->uid => 'Nothing yet']], ['elementId' => $holder->id]);
    $api = Vizy::$plugin->getContent();
    $map = $api->captureFieldLocations($text->uid);
    $anchors = Vizy::$plugin->getAnchors();
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        expect($anchors->hasExternalReferences($anchor))->toBeFalse();
        $reference = \craft\helpers\Json::encode(matrixReferenceContent($blockUids[0], $anchor->uid));
        $result = $api->modifyFieldValues($map, fn() => \verbb\vizy\content\Change::replace($reference), ['elementIds' => [$holder->id]]);
        expect($result['modified'])->toBe(1)
            ->and($anchors->hasExternalReferences($anchor))->toBeTrue();
    } finally {
        $transaction->rollBack();
    }
});

it('searches all stored content at each check once a transaction has written many elements', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor] = matrixReferenceAnchors($f, $blockUids);
    $holder = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    $anchors = Vizy::$plugin->getAnchors();
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        expect($anchors->hasExternalReferences($anchor))->toBeFalse();
        $anchors->markReferenceElementsWritten(range(1_000_000, 1_005_000));
        // Not recorded as written, so only a full search finds it.
        Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[0], $anchor->uid)], ['elementId' => $holder->id]);

        $found = null;
        $scans = matrixReferenceScans(function() use ($anchors, $anchor, &$found): void {
            $found = $anchors->hasExternalReferences($anchor);
        });

        expect($found)->toBeTrue()
            ->and($scans)->toHaveCount(1);
    } finally {
        $transaction->rollBack();
    }
});

it('still finds a reference to an anchor checked along with one that has no UID', function() {
    $f = new MatrixSupportFixture();
    $blockUids = [StringHelper::UUID(), StringHelper::UUID()];
    $f->save(array_map(static fn(string $uid): array => $f->block($uid, $f->payload(["Row {$uid}"])), $blockUids));
    [$anchor, $other] = matrixReferenceAnchors($f, $blockUids);
    $holder = VizyFixtureFactory::entry('Reference holder ' . StringHelper::randomString(6));
    Db::update(\craft\db\Table::ELEMENTS_SITES, ['content' => matrixReferenceContent($blockUids[0], $anchor->uid)], ['elementId' => $holder->id]);
    $unsaved = clone $other;
    $unsaved->uid = '';

    $referenced = Vizy::$plugin->getAnchors()->getExternallyReferencedAnchors([$unsaved, $anchor]);

    expect(array_map(static fn(MatrixAnchor $found): string => $found->uid, $referenced))->toBe([$anchor->uid]);
});
