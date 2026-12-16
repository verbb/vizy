<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\db\Table as VizyTable;
use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\VizyBlock;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\AnchorDocuments;
use verbb\vizy\helpers\Matrix as MatrixHelper;
use verbb\vizy\jobs\DeleteOrphanedMatrixAnchors;
use verbb\vizy\records\MatrixAnchor as MatrixAnchorRecord;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Connection;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\errors\InvalidSubpathException;
use craft\fields\Assets as AssetsField;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;

use yii\base\Event;
use yii\db\IntegrityException;
use yii\db\Expression;

use Closure;
use RuntimeException;

class Anchors extends Component
{
    // Properties
    // =========================================================================

    private array $trustedMigrationReferences = [];
    /** @var array<string, array<string, string>> Target row UIDs by copy key and source row UID, for the current transaction. */
    private array $_copyRowUids = [];
    private bool $_copyRowUidsClearScheduled = false;
    /** @var array<string, true> UIDs this process generated for copied rows. */
    private array $_copyRowUidSet = [];

    /** Elements read at a time when reading some elements' stored content for Matrix anchor references. */
    private const REFERENCE_PAGE_SIZE = 200;

    /** Range of row IDs read at a time when searching all stored content for Matrix anchor references. */
    private const REFERENCE_RANGE_SIZE = 1000;

    /** Left-behind Matrix anchors tried at most in one run. */
    private const ORPHAN_DELETE_LIMIT = 500;

    /** Left-behind Matrix anchors deleted in one transaction. */
    private const ORPHAN_DELETE_BATCH = 50;

    private const ORPHANS_MUTEX = 'vizy:orphaned-anchors';
    private const ORPHANS_CHECKED_CACHE_KEY = 'vizy:orphaned-anchors:checked';
    private const ORPHANS_FAILED_CACHE_KEY = 'vizy:orphaned-anchors:failed';

    /** @internal */
    public const ORPHANS_QUEUED_CACHE_KEY = 'vizy:orphaned-anchors:queued';

    /** Elements written in one transaction, past which each reference check searches all stored content again. */
    private const REFERENCE_TOUCHED_LIMIT = 5000;

    /**
     * For each anchor UID searched in the current transaction, the elements whose stored content mentioned it.
     *
     * @var array<string, array<int, true>>
     */
    private array $_referenceCandidates = [];

    /**
     * Elements written since the reference index started. They're read again at every check until the transaction
     * ends, because a rolled-back savepoint can restore their earlier content without any event.
     *
     * @var array<int, true>
     */
    private array $_referenceTouched = [];

    /** @var ElementInterface[] Elements being saved for the first time, until they have an ID. */
    private array $_referenceNewElements = [];

    /** The outermost transaction the reference index belongs to. */
    private ?\WeakReference $_referenceTransaction = null;

    /** Whether left-behind anchors are being deleted, whose rows can't be restored, so need no recovery record. */
    private bool $_deletingOrphans = false;


    // Public Methods
    // =========================================================================

    /**
     * Grant one migration operation access only to the candidate's exact
     * existing anchor references. Ordinary validation must never call this.
     */
    public function trustMigrationReferences(
        ElementInterface $owner,
        VizyField $field,
        VizyDocument $candidate,
    ): void {
        $key = $this->_migrationTrustKey($owner, $field);

        if ($key === null) {
            return;
        }

        $this->trustedMigrationReferences[$key] = [];

        foreach ($this->_documentAnchorReferences($candidate->toArray()) as [$blockUid, $anchorUid]) {
            $anchorId = (new Query())
                ->select('a.id')
                ->from(['a' => MatrixAnchorRecord::tableName()])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[a.id]]')
                ->where([
                    'a.vizyFieldId' => $field->id,
                    'a.blockInstanceId' => $blockUid,
                    'e.uid' => $anchorUid,
                ])
                ->scalar();

            if ($anchorId !== false) {
                $this->trustedMigrationReferences[$key][$blockUid][$anchorUid] = (int)$anchorId;
            }
        }
    }

    public function forgetMigrationReferences(ElementInterface $owner, VizyField $field): void
    {
        if ($key = $this->_migrationTrustKey($owner, $field)) {
            unset($this->trustedMigrationReferences[$key]);
        }
    }

    /**
     * Resolve a MatrixAnchor for the authorized ownership tuple only.
     *
     * Client-supplied `$anchorUid` is never an authorization input. When
     * provided, it must match the ownership-resolved row or this returns null
     * (fail closed). There is no UID-only lookup path.
     */
    public function getAnchor(
        ElementInterface $parentOwner,
        VizyField $vizyField,
        string $blockInstanceId,
        ?string $anchorUid = null,
        ?string $documentKey = null,
    ): ?MatrixAnchor {
        $documentKey ??= AnchorDocuments::key($parentOwner, $vizyField);

        while ($parentOwner instanceof Block) {
            $parentOwner = $parentOwner->getOwner();
        }

        if (!$parentOwner->id) {
            return null;
        }

        $owners = [$parentOwner];

        if ($anchorUid) {
            if ($parentOwner->duplicateOf) {
                $owners[] = $parentOwner->duplicateOf;
            }

            if ($parentOwner->getIsDerivative()) {
                $owners[] = $parentOwner->getCanonical();
            }
        }

        foreach ($owners as $candidate) {
            if (!$candidate?->id) {
                continue;
            }

            $condition = [
                'parentOwnerId' => (int)$candidate->id,
                'vizyFieldId' => $vizyField->id,
                'blockInstanceId' => $blockInstanceId,
            ];
            $keys = $documentKey !== null ? array_unique([$documentKey, '']) : [null];

            foreach ($keys as $key) {
                $record = MatrixAnchorRecord::findOne($key !== null ? [...$condition, 'documentKey' => $key] : $condition);

                if (!$record) {
                    continue;
                }

                $anchor = Craft::$app->getElements()->getElementById($record->id, MatrixAnchor::class, $parentOwner->siteId);

                // A revision can copy a legacy reference before that source
                // anchor has been propagated to every site. Only Craft's explicit
                // source relationship authorizes selecting another localization.
                if (!$anchor && $anchorUid && $candidate->id !== $parentOwner->id) {
                    $anchor = MatrixAnchor::find()->id($record->id)->site('*')->status(null)->one();
                }

                if (!$anchor instanceof MatrixAnchor || ($anchorUid && $anchor->uid !== $anchorUid)) {
                    continue;
                }

                // The exact placement may already have a replacement anchor.
                // Historical snapshots can still name the legacy ownership row.
                $anchor->setParentOwner($candidate);

                return $anchor;
            }
        }

        return null;
    }

    /**
     * Whether a block that was removed from this owner left an anchor that
     * `ensureAnchor()` restores when the block comes back.
     */
    public function hasRemovedAnchor(
        ElementInterface $parentOwner,
        VizyField $vizyField,
        string $blockInstanceId,
        ?string $documentKey = null,
    ): bool {
        $record = MatrixAnchorRecord::findOne([
            'parentOwnerId' => (int)$parentOwner->id,
            'vizyFieldId' => $vizyField->id,
            'blockInstanceId' => $blockInstanceId,
            'documentKey' => $documentKey ?? '',
        ]);

        return $record && MatrixAnchor::find()->id($record->id)->site('*')->status(null)->trashed()->exists();
    }

    /**
     * Find the saved row a draft's Matrix row was submitted from.
     *
     * A draft's anchor holds independent rows with no canonical or duplicate link,
     * which keep their saved rows' UIDs. That UID is only trusted inside the same
     * block of the owner's own source, never by lookup alone, so a row and token
     * borrowed from another element don't resolve here. Rows nested in another
     * row resolve through the row that holds them, unless `$nested` is false.
     */
    public function getSourceRow(ElementInterface $row, ?MatrixAnchor $anchor = null, bool $nested = true): ?Entry
    {
        $source = $nested ? $this->_sourceRowOwner($row, $anchor) : $this->_sourceAnchor($row, $anchor, false);

        if (!$source) {
            return null;
        }

        return Entry::find()
            ->ownerId($source->id)
            ->fieldId($row->fieldId)
            ->uid($row->uid)
            ->siteId($row->siteId)
            ->status(null)
            ->one();
    }

    /**
     * The saved rows of the same Matrix field in the block a draft's row was
     * copied from, including disabled rows, which get the field's authoring
     * policy when they're saved. A row added in the draft can only be traced
     * this far.
     *
     * @return Entry[]
     */
    public function getSourceRows(ElementInterface $row, ?MatrixAnchor $anchor = null): array
    {
        $sourceAnchor = $this->_sourceAnchor($row, $anchor, false);

        if (!$sourceAnchor) {
            return [];
        }

        return Entry::find()
            ->ownerId($sourceAnchor->id)
            ->fieldId($row->fieldId)
            ->siteId($row->siteId)
            ->status(null)
            ->all();
    }

    public function ensureAnchor(
        ElementInterface $parentOwner,
        VizyField $vizyField,
        string $blockInstanceId,
        ?FieldLayout $fieldLayout = null,
        ?string $anchorUid = null,
        ?string $documentKey = null,
    ): ?MatrixAnchor {
        $documentKey ??= AnchorDocuments::key($parentOwner, $vizyField);

        while ($parentOwner instanceof Block) {
            $parentOwner = $parentOwner->getOwner();
        }

        if (!$parentOwner->id) {
            return null;
        }

        $referencedAnchor = $this->assertResolvableReference(
            $parentOwner,
            $vizyField,
            $blockInstanceId,
            $anchorUid,
            $documentKey,
        );

        // Resolve the validated reference through the exact ownership tuple.
        $anchor = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

        if ($anchor && ($documentKey === null || $anchor->documentKey !== '')) {
            return $this->_applyFieldLayout($anchor, $fieldLayout);
        }

        // Ordinary new Blocks are already covered by the bounded owner-save
        // journal. Promote a durable repair checkpoint only when persisted
        // identity is actually being repaired.
        if ($anchor || $anchorUid) {
            Vizy::$plugin->getContentRecovery()->capture($parentOwner, $vizyField, 'before-anchor-repair');
        }

        $lockName = $this->_mutexLockName($parentOwner, $vizyField, $blockInstanceId, $documentKey);
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($lockName, 5)) {
            $anchor = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

            return $anchor && ($documentKey === null || $anchor->documentKey !== '')
                ? $this->_applyFieldLayout($anchor, $fieldLayout)
                : null;
        }

        try {
            $anchor = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

            if ($anchor && $documentKey !== null && $anchor->documentKey === '') {
                // Beta 1's unique key forced repeated placements with the same
                // document-local Block UID to share one anchor. Never claim and
                // mutate that source in place while another placed document
                // still references it; fork below and copy its Matrix graph.
                if ($this->_storedAnchorReferenceCount($parentOwner, $blockInstanceId, $anchor->uid) > 1) {
                    $referencedAnchor = $anchor;
                    $anchor = null;
                } else {
                    $claimed = Craft::$app->getDb()->createCommand()->update(
                        MatrixAnchorRecord::tableName(),
                        ['documentKey' => $documentKey],
                        ['id' => $anchor->id, 'documentKey' => ''],
                    )->execute();

                    if ($claimed === 1) {
                        $anchor->documentKey = $documentKey;
                    } else {
                        $anchor = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);
                    }
                }
            }

            if ($anchor) {
                return $this->_applyFieldLayout($anchor, $fieldLayout);
            }

            $transaction = Craft::$app->getDb()->beginTransaction();
            $creatingAnchor = false;

            try {
                // A saved block can be removed and then restored by undo or a
                // revision. Reuse its ownership record and restore only children
                // that were deleted with it, rather than colliding with its key.
                $record = MatrixAnchorRecord::findOne([
                    'parentOwnerId' => (int)$parentOwner->id,
                    'vizyFieldId' => $vizyField->id,
                    'blockInstanceId' => $blockInstanceId,
                    'documentKey' => $documentKey ?? '',
                ]);

                if ($record) {
                    // The identity can exist while its requested site row does
                    // not. Repair localization under the same creation lock.
                    $existing = MatrixAnchor::find()->id($record->id)->site('*')->trashed(null)->one();

                    if ($existing) {
                        $existing->setParentOwner($parentOwner);

                        if ($existing->dateDeleted !== null) {
                            if (!Craft::$app->getElements()->restoreElement($existing)) {
                                throw new RuntimeException('Unable to restore the Vizy Matrix anchor.');
                            }

                            $this->_restoreMatrixFields($existing);
                        }

                        if ($existing->siteId !== $parentOwner->siteId) {
                            // Resave the owner so Craft also propagates its
                            // Matrix rows; propagating only the element leaves
                            // a valid but empty anchor on a newly enabled site.
                            $existing->setFieldLayout($fieldLayout);
                            $existing->resaving = true;

                            if (!Craft::$app->getElements()->saveElement($existing, false, true, false)) {
                                throw new RuntimeException('Unable to localize the Vizy Matrix anchor.');
                            }

                            $existing = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

                            if (!$existing) {
                                throw new RuntimeException('The Vizy Matrix anchor is missing its requested site.');
                            }
                        }

                        $transaction->commit();

                        return $this->_applyFieldLayout($existing, $fieldLayout);
                    }
                }

                $creatingAnchor = true;
                $anchor = $this->_createAnchor($parentOwner, $vizyField, $blockInstanceId, $fieldLayout, $anchorUid, $documentKey);
                $creatingAnchor = false;
                // New duplicates and derivatives resolve through Craft's owner
                // relationship. Historical duplicates have no remaining
                // duplicateOf link, so the exact persisted foreign reference is
                // the only authority for recovering their surviving content.
                $source = $referencedAnchor;

                if (!$source) {
                    $sourceOwner = $parentOwner->duplicateOf;

                    if (!$sourceOwner && $parentOwner->getIsDerivative()) {
                        $sourceOwner = $parentOwner->getCanonical();
                    }

                    if ($sourceOwner && $sourceOwner->id !== $parentOwner->id) {
                        $source = $this->getAnchor($sourceOwner, $vizyField, $blockInstanceId, null, $documentKey);
                    }
                }

                if ($anchor && $source && $source->id !== $anchor->id && $fieldLayout) {
                    $source->setFieldLayout($fieldLayout);

                    foreach ($fieldLayout->getCustomFields() as $field) {
                        if ($field instanceof Matrix) {
                            $this->copyMatrixField($field, $source, $anchor);
                        }
                    }
                }

                $transaction->commit();

                return $anchor;
            } catch (\Throwable $e) {
                $transaction->rollBack();

                // A host-local mutex cannot serialize other web servers. The
                // unique ownership key still selects a winner, but MySQL's
                // previous transaction snapshot cannot see it until rollback.
                // Never end or retry a caller's surrounding owner transaction.
                if ($creatingAnchor && $e instanceof IntegrityException && !Craft::$app->getDb()->getTransaction()?->getIsActive()) {
                    $existing = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

                    if ($existing) {
                        return $this->_applyFieldLayout($existing, $fieldLayout);
                    }
                }

                throw $e;
            }
        } finally {
            $mutex->release($lockName);
        }
    }

    public function saveMatrixField(
        Matrix $field,
        MatrixAnchor $anchor,
        mixed $fieldValue,
        bool $isNew,
    ): void {
        if ($this->hasExternalReferences($anchor)) {
            // Historical drafts can reference the canonical anchor. A migration
            // may submit its unchanged value; leave those rows entirely alone.
            $stored = $field->serializeValue(MatrixHelper::nestedEntryQuery($field, $anchor, deduplicate: false), $anchor);
            $submitted = $field->serializeValue($fieldValue, $anchor);

            if ($stored === $submitted) {
                return;
            }

            throw new RuntimeException('This Matrix content is still referenced by another owner or historical draft. Run vizy/anchors/backfill --drafts --revisions --trashed to give derivatives independent content before editing it. No content has been replaced.');
        }

        if ($fieldLayout = $anchor->getFieldLayout()) {
            $anchor->setFieldLayout($fieldLayout);
        }

        $anchor->setFieldValue($field->handle, $fieldValue);
        $anchor->setDirtyFields([$field->handle]);

        try {
            $field->afterElementPropagate($anchor, $isNew);
        } catch (InvalidSubpathException $e) {
            throw $this->_ownerSubpathException($field, $e) ?? $e;
        }
    }

    public function copyMatrixField(Matrix $field, MatrixAnchor $source, MatrixAnchor $target): void
    {
        $copyKey = "anchor/{$source->id}/{$target->id}/{$field->uid}";
        $payload = MatrixHelper::independentCopyPayload($field, $source, $copyKey, $this->_isDraftCopy($source, $target));
        $value = MatrixHelper::normalizeContent($field, $payload, $target, false);
        $this->saveMatrixField($field, $target, $value, false);
    }

    /**
     * Whether rows are being copied into a draft of the entry they belong to.
     *
     * The editor keeps posting the rows it rendered from the canonical entry, keyed by their UIDs, until
     * the page is reloaded. Draft copies keep those UIDs so every later post updates its copy. A copy with
     * a new UID would be replaced by a new row holding only the posted fields, losing the values of
     * fields the author can't see or edit.
     */
    private function _isDraftCopy(MatrixAnchor $source, MatrixAnchor $target): bool
    {
        $draft = $target->getParentOwner();

        return $draft !== null
            && $draft->getIsDraft()
            && (int)$draft->getCanonicalId() === (int)$source->parentOwnerId
            && (int)$draft->id !== (int)$source->parentOwnerId;
    }

    /**
     * The UID a source row gets in a copy, the same for every pass of that copy in the current transaction.
     *
     * Outside a transaction every call gives a new UID, as copies did before.
     */
    public function copyRowUid(string $copyKey, string $sourceRowUid): string
    {
        $db = Craft::$app->getDb();

        if (!$db->getTransaction()?->getIsActive()) {
            return $this->newCopyRowUid();
        }

        if (!$this->_copyRowUidsClearScheduled) {
            // Clear once the outermost transaction ends, so a later copy in the same request starts fresh.
            $this->_copyRowUidsClearScheduled = true;
            $commit = $rollback = null;
            $clear = function() use ($db, &$commit, &$rollback): void {
                $db->off(Connection::EVENT_COMMIT_TRANSACTION, $commit);
                $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
                $this->_copyRowUids = [];
                $this->_copyRowUidsClearScheduled = false;
            };
            $commit = $rollback = $clear;
            $db->on(Connection::EVENT_COMMIT_TRANSACTION, $commit);
            $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
        }

        return $this->_copyRowUids[$copyKey][$sourceRowUid] ??= $this->newCopyRowUid();
    }

    /**
     * A UID for a copied row. Content keyed only by such UIDs was built by Vizy in this process,
     * since nothing outside it can know them, so it's a copy rather than posted rows.
     */
    public function newCopyRowUid(): string
    {
        $uid = StringHelper::UUID();
        $this->_copyRowUidSet[$uid] = true;

        return $uid;
    }

    /**
     * Whether Matrix content is a copy Vizy built in this process, whose rows keep every field.
     */
    public function isCopyPayload(mixed $content): bool
    {
        if (is_string($content) && Json::isJsonObject($content)) {
            $content = Json::decode($content);
        }

        if (!is_array($content)) {
            return false;
        }

        $keys = array_keys(MatrixHelper::isCraft5MatrixContent($content) ? (is_array($content['entries']) ? $content['entries'] : []) : $content);

        if ($keys === []) {
            return false;
        }

        foreach ($keys as $key) {
            if (!isset($this->_copyRowUidSet[StringHelper::removeLeft((string)$key, 'uid:')])) {
                return false;
            }
        }

        return true;
    }

    public function repairDuplicateMatrixEntries(Matrix $field, MatrixAnchor $anchor): void
    {
        $value = MatrixHelper::nestedEntryQuery($field, $anchor, deduplicate: false);
        $rows = $value->all();
        $unique = MatrixHelper::deduplicateEntries($rows);

        if (count($unique) !== count($rows)) {
            // Use Craft's normal removal lifecycle; never delete by UID across
            // unrelated owners or bypass nested-entry cleanup.
            $value->setCachedResult($unique);
            $this->saveMatrixField($field, $anchor, $value, false);
        }
    }

    public function deleteAnchor(MatrixAnchor $anchor, bool $hardDelete = false): void
    {
        if ($this->hasExternalReferences($anchor)) {
            throw new RuntimeException('Cannot delete Matrix content while another owner or historical draft still references it. Run vizy/anchors/backfill --drafts --revisions --trashed first.');
        }

        $this->_deleteAnchorRows($anchor, $hardDelete);

        if (!Craft::$app->getElements()->deleteElement($anchor, $hardDelete)) {
            throw new RuntimeException('Unable to delete the Vizy Matrix anchor.');
        }
    }

    /**
     * Starts deleting left-behind Matrix anchors when Craft collects garbage. A console run (`craft gc`) deletes them
     * there. Any other run, which can be a random web request, queues a job instead.
     *
     * @param bool|null $console Whether this is a console run, which it works out when null.
     * @internal
     */
    public function handleGarbageCollection(?bool $console = null): void
    {
        try {
            if (!Craft::$app->getDb()->tableExists(VizyTable::MATRIX_ANCHORS)) {
                // Vizy's migrations haven't run yet.
                return;
            }

            $orphanIds = $this->_orphanedAnchorIds();

            if ($orphanIds === []) {
                return;
            }

            // Someone running `craft gc` gets a fresh look, including at anchors that couldn't be deleted before.
            if ($console ?? Craft::$app->getRequest()->getIsConsoleRequest()) {
                $this->deleteOrphanedAnchors(retryFailed: true);

                return;
            }

            // The same anchors were all kept or failed in a run less than a day ago.
            if (Craft::$app->getCache()->get(self::ORPHANS_CHECKED_CACHE_KEY) === $this->_orphanSetKey($orphanIds)) {
                return;
            }

            if (Craft::$app->getCache()->add(self::ORPHANS_QUEUED_CACHE_KEY, true, 86400)) {
                Queue::push(new DeleteOrphanedMatrixAnchors());
            }
        } catch (\Throwable $e) {
            // Never stop the rest of Craft's garbage collection.
            Vizy::error('Couldn’t check for left-behind Matrix anchors: {message}', ['message' => $e->getMessage()]);
        }
    }

    /**
     * Permanently deletes Matrix anchors whose block owner no longer exists, along with their Matrix rows. Craft's
     * trash purge removes an anchor's owner without element events, which leaves the anchor and its rows behind.
     * Permanently deleting an entry with drafts or revisions left them behind too, in earlier versions.
     *
     * An anchor is kept if its UID still appears anywhere in stored content, so it can be recovered by hand. One that
     * couldn't be deleted isn't tried again for a day.
     *
     * @param bool $retryFailed Whether to try anchors that couldn't be deleted in the last day.
     * @param float|null $timeBudget Seconds after which no more batches start.
     * @return array{deleted: int, kept: int, failed: int, more: bool} `more` says whether a run would delete more.
     * @internal
     */
    public function deleteOrphanedAnchors(int $limit = self::ORPHAN_DELETE_LIMIT, bool $retryFailed = false, ?float $timeBudget = null): array
    {
        $start = microtime(true);
        $result = ['deleted' => 0, 'kept' => 0, 'failed' => 0, 'more' => false];
        $mutex = Craft::$app->getMutex();

        // Another run is already deleting them.
        if (!$mutex->acquire(self::ORPHANS_MUTEX)) {
            return $result;
        }

        try {
            $orphans = $this->_orphanedAnchorIds();

            if ($orphans === []) {
                return $result;
            }

            $cache = Craft::$app->getCache();
            // Anchor IDs that couldn't be deleted, with when to try them again.
            $failedBefore = $retryFailed ? [] : $cache->get(self::ORPHANS_FAILED_CACHE_KEY);
            $failedBefore = array_filter(is_array($failedBefore) ? $failedBefore : [], static fn(mixed $until): bool => is_int($until) && $until > time());
            $mentioned = $this->_uidsInStoredContent(array_map('strval', array_keys($orphans)));
            $result['kept'] = count($mentioned);
            $candidates = array_filter($orphans, static fn($id, $uid) => !isset($mentioned[(string)$uid]) && !isset($failedBefore[(int)$id]), ARRAY_FILTER_USE_BOTH);
            $attempts = array_slice($candidates, 0, $limit, true);
            $result['more'] = count($candidates) > count($attempts);
            $siteId = Craft::$app->getSites()->getPrimarySite()->id;
            $db = Craft::$app->getDb();
            $deletedIds = [];
            $failedIds = [];
            $firstError = null;

            // Each anchor gets a savepoint in a transaction shared by a batch, so that a batch searches stored content
            // for other uses of nested Matrix rows only once (the reference index lasts for a transaction).
            foreach (array_chunk($attempts, self::ORPHAN_DELETE_BATCH, true) as $batch) {
                // Stay well within the queue's time limit, and carry on in another run.
                if ($timeBudget !== null && microtime(true) - $start > $timeBudget) {
                    $result['more'] = true;

                    break;
                }

                $outer = $db->beginTransaction();
                $batchDeleted = [];
                $batchFailed = [];

                try {
                    foreach ($batch as $uid => $id) {
                        $anchor = new MatrixAnchor(['id' => (int)$id, 'uid' => (string)$uid, 'siteId' => $siteId]);
                        $anchor->deletedWithOwner = true;
                        $transaction = $db->beginTransaction();

                        try {
                            $this->_deletingOrphans = true;
                            $this->_deleteAnchorRows($anchor, true);

                            if (!Craft::$app->getElements()->deleteElement($anchor, true)) {
                                throw new RuntimeException('Unable to delete the Vizy Matrix anchor.');
                            }

                            $transaction->commit();
                            $batchDeleted[] = (int)$id;
                        } catch (\Throwable $e) {
                            $transaction->rollBack();
                            $batchFailed[] = (int)$id;
                            $firstError ??= $e->getMessage();
                        } finally {
                            $this->_deletingOrphans = false;
                        }
                    }

                    $outer->commit();
                    array_push($deletedIds, ...$batchDeleted);
                    array_push($failedIds, ...$batchFailed);
                } catch (\Throwable $e) {
                    if ($outer->getIsActive()) {
                        $outer->rollBack();
                    }

                    array_push($failedIds, ...array_map('intval', $batch));
                    $firstError ??= $e->getMessage();
                }
            }

            $result['deleted'] = count($deletedIds);
            $result['failed'] = count($failedIds);

            if ($failedIds) {
                $cache->set(self::ORPHANS_FAILED_CACHE_KEY, array_fill_keys($failedIds, time() + 86400) + $failedBefore, 86400);
                Vizy::error('Couldn’t delete {count} left-behind Matrix anchors. They’ll be tried again in a day. The first error: {message}', ['count' => count($failedIds), 'message' => $firstError]);
            }

            if ($deletedIds) {
                Vizy::info('Deleted {count} left-behind Matrix anchors and their rows.', ['count' => count($deletedIds)]);
            }

            if (!$result['more']) {
                // What's left was kept or failed. Don't search all stored content again for the same anchors for a day.
                $cache->set(self::ORPHANS_CHECKED_CACHE_KEY, $this->_orphanSetKey(array_diff(array_values($orphans), $deletedIds)), 86400);
            }

            return $result;
        } finally {
            $mutex->release(self::ORPHANS_MUTEX);
        }
    }

    /**
     * Matrix anchors with no row, keyed by UID. An anchor's row is removed along with its owner by a foreign key.
     *
     * @return array<string, int>
     */
    private function _orphanedAnchorIds(): array
    {
        return array_map('intval', (new Query())
            ->select(['elements.uid', 'elements.id'])
            ->from(['elements' => Table::ELEMENTS])
            ->leftJoin(['anchors' => VizyTable::MATRIX_ANCHORS], '[[anchors.id]] = [[elements.id]]')
            ->where(['elements.type' => MatrixAnchor::class, 'anchors.id' => null])
            ->orderBy(['elements.id' => SORT_ASC])
            ->pairs());
    }

    private function _orphanSetKey(array $ids): string
    {
        $ids = array_map('intval', array_values($ids));
        sort($ids);

        return md5(implode(',', $ids));
    }

    /**
     * Deletes the Matrix rows an anchor owns, on every site.
     */
    private function _deleteAnchorRows(MatrixAnchor $anchor, bool $hardDelete): void
    {
        $anchor->hardDelete = $hardDelete;
        // Loaded anchors have no persisted FieldLayout. Discover the fields from
        // their actual children so cleanup also works after schema removal.
        $fields = $this->_matrixFieldsForAnchor($anchor);

        // Matrix entry queries bind their site from the owner during prepare.
        // Pass every localized owner so site-specific rows are also cleaned up.
        // Use the captured identity: a parent hard-delete may already have
        // cascaded the anchor's ownership row before this callback runs.
        foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
            $localized = clone $anchor;
            $localized->siteId = $siteId;
            $localized->hardDelete = $hardDelete;

            foreach ($fields as $field) {
                if (!$field->beforeElementDelete($localized)) {
                    throw new RuntimeException('Unable to delete the Vizy Matrix field content.');
                }
            }
        }
    }

    public function gcOrphans(ElementInterface $parentOwner): void
    {
        if ($parentOwner instanceof Block || $parentOwner instanceof MatrixAnchor) {
            return;
        }

        if (!$parentOwner->id) {
            return;
        }

        $records = MatrixAnchorRecord::find()
            ->where([
                'parentOwnerId' => (int)$parentOwner->id,
            ])
            ->all();

        if ($records === []) {
            return;
        }

        // Anchors are shared across sites but never across drafts/revisions.
        // Inspect every persisted Vizy placement, including Hosted documents,
        // after propagation so a local removal cannot erase another site's rows.
        $owners = $parentOwner::find()->id($parentOwner->id)->site('*')->unique(false)
            ->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null)->all();
        $references = [];
        $legacyReferences = [];
        $rawAnchorUids = [];

        foreach ($owners as $owner) {
            foreach ($owner->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if (!$field instanceof VizyField) {
                    continue;
                }

                $document = $owner->getFieldValue($field->handle);

                if (!$document instanceof VizyDocument) {
                    continue;
                }

                $rawAnchorUids += $this->_referencedAnchorUids($document->content()->nodes());

                foreach (DocumentWalk::blocks($document) as $block) {
                    $fieldId = $block->document()->field()?->id;
                    $documentKey = $block->document()->anchorDocumentKey() ?? '';
                    $references[$fieldId . ':' . $documentKey . ':' . $block->uid()] = true;
                    // Pre-1.0.6 anchors have no placement identity. Keep them
                    // alive while any placement of this field still contains
                    // the Block, even when interrupted/opaque JSON has lost its
                    // embedded matrixAnchorUid and therefore cannot protect the
                    // row through $rawAnchorUids.
                    $legacyReferences[$fieldId . ':' . $block->uid()] = true;
                }
            }
        }

        foreach ($records as $record) {
            $exactReference = isset($references[$record->vizyFieldId . ':' . $record->documentKey . ':' . $record->blockInstanceId]);
            $legacyReference = $record->documentKey === ''
                && isset($legacyReferences[$record->vizyFieldId . ':' . $record->blockInstanceId]);

            if (!$exactReference && !$legacyReference) {
                $anchor = Craft::$app->getElements()->getElementById($record->id, MatrixAnchor::class, $parentOwner->siteId);

                if ($anchor instanceof MatrixAnchor && !isset($rawAnchorUids[$anchor->uid]) && !$this->hasExternalReferences($anchor)) {
                    $this->deleteAnchor($anchor);
                }
            }
        }
    }

    public function prepareOwnerDeletion(ElementInterface $owner): void
    {
        if (!$owner->id) {
            return;
        }

        $recovery = Vizy::$plugin->getContentRecovery();

        // Drafts Craft deletes after applying them and revisions it prunes keep no record,
        // since they can never be restored. Their autosave records go once the delete succeeds.
        if ($this->_deletingOrphans) {
            // Rows of a left-behind anchor have no owner to restore them to.
        } elseif ($recovery->isDerivativeCleanup($owner)) {
            $owner->off(Element::EVENT_AFTER_DELETE, [$recovery, 'handleDerivativeDeleted']);
            $owner->on(Element::EVENT_AFTER_DELETE, [$recovery, 'handleDerivativeDeleted']);
        } else {
            foreach ($owner->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if ($field instanceof VizyField) {
                    $recovery->capture($owner, $field, 'owner-deletion');
                }
            }
        }

        // Capture before a hard delete cascades the ownership rows, but wait for
        // the successful deletion event inside Craft's transaction to mutate.
        // A cancelled deletion must leave both anchors and children untouched.
        $query = MatrixAnchor::find();
        $query->parentOwnerId = $owner->id;
        $anchors = $query
            ->site('*')
            ->unique()
            ->status(null)
            ->trashed(null)
            ->all();

        if ($this->getExternallyReferencedAnchors($anchors) !== []) {
            throw new RuntimeException('Cannot delete this owner while its Matrix content is referenced by another owner or historical draft. Run vizy/anchors/backfill --drafts --revisions --trashed first.');
        }

        // A permanent delete takes the owner's drafts and revisions with it through foreign keys, with no
        // element events, which would leave their anchors and rows behind. Delete those with the owner's.
        // Drafts, revisions and anchors never have drafts or revisions of their own.
        $derivativeAnchors = $owner->hardDelete && !$owner->getIsDerivative() && !$owner instanceof MatrixAnchor
            ? $this->_derivativeAnchors($owner)
            : [];

        $handler = [$this, 'handleOwnerDeleted'];
        $owner->off(Element::EVENT_AFTER_DELETE, $handler);

        if ($anchors !== [] || $derivativeAnchors !== []) {
            $owner->on(Element::EVENT_AFTER_DELETE, $handler, ['anchors' => $anchors, 'derivativeAnchors' => $derivativeAnchors]);
        }
    }

    public function handleOwnerDeleted(Event $event): void
    {
        $owner = $event->sender;
        $owner->off(Element::EVENT_AFTER_DELETE, [$this, __FUNCTION__]);
        $anchors = $event->data['anchors'] ?? $event->data;
        $derivativeAnchors = $event->data['derivativeAnchors'] ?? [];
        $referenced = [];

        // The owner's anchor rows are already gone, so search for every anchor at once. Each delete below then
        // only reads the elements this search found.
        foreach ($this->getExternallyReferencedAnchors([...$anchors, ...$derivativeAnchors]) as $anchor) {
            $referenced[$anchor->id] = true;
        }

        foreach ($anchors as $anchor) {
            if (!$owner->hardDelete && $anchor->trashed) {
                continue;
            }

            $anchor->deletedWithOwner = true;
            $this->deleteAnchor($anchor, $owner->hardDelete);
        }

        foreach ($derivativeAnchors as $anchor) {
            // Content outside the deleted entry can still name a historical anchor. Leave that anchor and its
            // rows in place, as before, so they can be recovered by hand.
            if (isset($referenced[$anchor->id])) {
                Vizy::warning('Left Matrix anchor {id} of a deleted draft or revision and its rows in place, because other content still references it.', ['id' => $anchor->id]);

                continue;
            }

            $anchor->deletedWithOwner = true;
            $this->deleteAnchor($anchor, true);
        }
    }

    public function restoreAnchorsForOwner(ElementInterface $owner): void
    {
        $query = MatrixAnchor::find();
        $query->parentOwnerId = $owner->id;
        $anchors = $query
            ->site('*')
            ->unique()
            ->status(null)
            ->trashed(true)
            ->andWhere(['elements.deletedWithOwner' => true])
            ->all();

        foreach ($anchors as $anchor) {
            if (!Craft::$app->getElements()->restoreElement($anchor)) {
                throw new RuntimeException('Unable to restore the Vizy Matrix anchor.');
            }

            $this->_restoreMatrixFields($anchor);
        }
    }

    public function blockHasMatrixFields(?FieldLayout $fieldLayout): bool
    {
        if (!$fieldLayout) {
            return false;
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            if ($field instanceof Matrix) {
                return true;
            }
        }

        return false;
    }

    /** Raw storage includes trash, derivatives and unresolved historical schemas. */
    public function hasExternalReferences(MatrixAnchor $anchor): bool
    {
        return $this->getExternallyReferencedAnchors([$anchor]) !== [];
    }

    /**
     * Returns the anchors whose Matrix content another element's stored content still references, including
     * trashed elements, drafts and revisions.
     *
     * Every element's content has to be searched, so inside a transaction the elements that mention each anchor
     * are remembered until it ends. Later checks then only read those elements again, along with any element
     * saved or deleted since. Code that writes `elements_sites.content` directly in the same transaction, without
     * Craft's element events, isn't seen by later checks.
     *
     * @param MatrixAnchor[] $anchors
     * @return MatrixAnchor[]
     * @internal
     */
    public function getExternallyReferencedAnchors(array $anchors): array
    {
        $anchors = array_values($anchors);

        if ($anchors === []) {
            return [];
        }

        $uids = [];

        foreach ($anchors as $anchor) {
            $uids[(string)$anchor->uid] = true;
        }

        $uids = array_map('strval', array_keys($uids));

        if (in_array('', $uids, true) || !Craft::$app->getDb()->getTransaction()?->getIsActive()) {
            $rows = $this->_referenceRows($uids);
        } else {
            $rows = $this->_indexedReferenceRows($anchors, $uids);
        }

        return array_values(array_filter($anchors, function(MatrixAnchor $anchor) use ($rows): bool {
            foreach ($rows as $row) {
                if (
                    (int)$row['elementId'] !== (int)$anchor->parentOwnerId
                    && is_string($row['content'])
                    && str_contains($row['content'], (string)$anchor->uid)
                    && $this->_containsStoredAnchorReference($row['content'], (string)$anchor->blockInstanceId, (string)$anchor->uid)
                ) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Makes the next reference check search all stored content again, after content was written without Craft's
     * element events. Elements already written in this transaction are still read at every check.
     *
     * @internal
     */
    public function resetReferenceIndex(): void
    {
        $this->_referenceCandidates = [];
    }

    /**
     * Records elements whose stored content was written without Craft's element events, so later reference checks
     * in this transaction read them again.
     *
     * @param int[] $elementIds
     * @internal
     */
    public function markReferenceElementsWritten(array $elementIds): void
    {
        if (!$this->_bindReferenceIndex()) {
            return;
        }

        foreach ($elementIds as $elementId) {
            $this->_referenceTouched[(int)$elementId] = true;
        }
    }

    /**
     * Records an element saved or deleted inside a transaction, for later reference checks in it.
     *
     * @internal
     */
    public function handleReferenceWrite(Event $event): void
    {
        $element = $event->element ?? null;

        if (!$element instanceof ElementInterface || !$this->_bindReferenceIndex()) {
            return;
        }

        if ($element->id) {
            $this->_referenceTouched[(int)$element->id] = true;
            unset($this->_referenceNewElements[spl_object_id($element)]);
        } else {
            $this->_referenceNewElements[spl_object_id($element)] = $element;
        }
    }

    /**
     * Forgets the reference index once the outermost transaction commits or rolls back.
     *
     * @internal
     */
    public function handleTransactionEnd(): void
    {
        $this->_clearReferenceIndex();
    }

    /**
     * Resolve an anchor reference only when ownership or the owner's exact
     * persisted document authorizes it. The stored-reference path repairs Vizy
     * 3 duplicates after Craft has discarded its transient duplicateOf link.
     */
    public function getStoredReferencedAnchor(
        ElementInterface $owner,
        VizyField $field,
        string $blockUid,
        ?string $uid,
        ?string $documentKey = null,
    ): ?MatrixAnchor {
        if (!$uid || !$owner->id || !$owner->siteId) {
            return null;
        }

        $documentKey ??= AnchorDocuments::key($owner, $field);
        $owned = $this->getAnchor($owner, $field, $blockUid, $uid, $documentKey);

        if ($owned) {
            return $owned;
        }

        $record = (new Query())
            ->select(['a.id', 'a.parentOwnerId', 'e.dateDeleted'])
            ->from(['a' => MatrixAnchorRecord::tableName()])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[a.id]]')
            ->where([
                'a.vizyFieldId' => $field->id,
                'a.blockInstanceId' => $blockUid,
                'e.uid' => $uid,
            ])
            ->one();

        if (!$record) {
            return null;
        }

        // A localized owner may gain a new site after its anchor was created.
        // Its existing ownership tuple is sufficient to authorize Craft to
        // propagate that same anchor onto the newly enabled site.
        if ((int)$record['parentOwnerId'] === (int)$owner->id) {
            $anchor = MatrixAnchor::find()
                ->id($record['id'])
                ->siteId($owner->siteId)
                ->status(null)
                ->trashed(null)
                ->one()
                ?? MatrixAnchor::find()
                    ->id($record['id'])
                    ->site('*')
                    ->status(null)
                    ->trashed(null)
                    ->one();

            if ($anchor instanceof MatrixAnchor) {
                $anchor->setParentOwner($owner);
            }

            return $anchor instanceof MatrixAnchor ? $anchor : null;
        }

        if ($record['dateDeleted'] !== null) {
            return null;
        }

        // A copied Matrix row's Vizy content can name the anchor of the row it was copied from, because the CP
        // rendered it before the copy existed. The copy holds its own copy of that anchor for the same Block.
        if ($owner instanceof Entry && (int)$this->getSourceRow($owner)?->id === (int)$record['parentOwnerId']) {
            return $this->getAnchor($owner, $field, $blockUid, null, $documentKey);
        }

        $anchor = MatrixAnchor::find()
            ->id($record['id'])
            ->siteId($owner->siteId)
            ->status(null)
            ->one();

        if (!$anchor instanceof MatrixAnchor) {
            return null;
        }

        if (!$this->_canReferenceForeignParent($owner, $field, $anchor, $blockUid, $uid)) {
            return null;
        }

        $stored = (new Query())
            ->select('content')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $owner->id, 'siteId' => $owner->siteId])
            ->scalar();

        return $this->_containsStoredAnchorReference($stored, $blockUid, $uid)
            ? $anchor
            : null;
    }

    public function assertResolvableReference(
        ElementInterface $owner,
        VizyField $field,
        string $blockUid,
        ?string $uid,
        ?string $documentKey = null,
    ): ?MatrixAnchor {
        if (!$uid) {
            return null;
        }

        $anchor = $this->getStoredReferencedAnchor($owner, $field, $blockUid, $uid, $documentKey);

        if ($anchor) {
            return $anchor;
        }

        throw new RuntimeException("Matrix content for block {$blockUid} could not be resolved (anchor {$uid}). The stored reference and submitted content have been retained. Restore the missing content before saving.");
    }

    public function elementNeedsMatrixAnchorBackfill(ElementInterface $element, VizyField $vizyField): bool
    {
        $placementField = $element->getFieldLayout()?->getFieldByHandle($vizyField->handle);

        if (!$placementField instanceof VizyField || $placementField->id !== $vizyField->id) {
            return false;
        }

        $value = $element->getFieldValue($vizyField->handle);

        if (!$value instanceof VizyDocument) {
            return false;
        }

        foreach (DocumentWalk::blocks($value) as $block) {
            if ($this->blockNeedsMatrixAnchorBackfill($block, $element, $block->document()->field())) {
                return true;
            }
        }

        return false;
    }

    public function blockNeedsMatrixAnchorBackfill(
        VizyBlock $block,
        ElementInterface $parentOwner,
        VizyField $vizyField,
    ): bool {
        $layout = $block->blockType()?->getFieldLayout();

        if (!$this->blockHasMatrixFields($layout) || !$parentOwner->id) {
            return false;
        }

        if ($this->_blockHasMatrixJsonContent($block)) {
            return true;
        }

        $anchor = $this->getAnchor(
            $parentOwner,
            $vizyField,
            $block->uid(),
            $block->matrixAnchorUid(),
            $block->document()->anchorDocumentKey(),
        );

        if (!$anchor || $anchor->parentOwnerId !== (int)$parentOwner->id) {
            return true;
        }

        foreach ($layout->getCustomFields() as $field) {
            if ($field instanceof Matrix) {
                $rows = MatrixHelper::nestedEntryQuery($field, $anchor, deduplicate: false)->all();

                if (count($rows) !== count(MatrixHelper::deduplicateEntries($rows))) {
                    return true;
                }
            }
        }

        return false;
    }


    // Private Methods
    // =========================================================================

    /**
     * What owns the saved row a draft's row was copied from: the source block's anchor, or the source row for
     * an entry of a Matrix field on that row.
     */
    private function _sourceRowOwner(ElementInterface $row, ?MatrixAnchor $anchor): MatrixAnchor|Entry|null
    {
        if (!$anchor && $row instanceof Entry && $row->fieldId && $row->uid && ($owner = $row->getOwner()) instanceof Entry) {
            return $this->getSourceRow($owner);
        }

        return $this->_sourceAnchor($row, $anchor, true);
    }

    private function _sourceAnchor(ElementInterface $row, ?MatrixAnchor $anchor, bool $nested): ?MatrixAnchor
    {
        if (!$row instanceof Entry || !$row->fieldId || !$row->uid) {
            return null;
        }

        $anchor ??= $row->getOwner();

        // Validation gives posted rows the Block element as their owner, which shares its anchor's ID.
        if ($anchor instanceof Block) {
            $anchor = $anchor->getMatrixAnchor()
                ?? ($anchor->id ? MatrixAnchor::find()->id($anchor->id)->siteId($row->siteId)->status(null)->one() : null);
        }

        if (!$anchor instanceof MatrixAnchor) {
            return null;
        }

        $parent = $anchor->getParentOwner();
        $vizyField = Craft::$app->getFields()->getFieldById($anchor->vizyFieldId);

        if (!$parent || !$vizyField instanceof VizyField) {
            return null;
        }

        $sourceOwner = $parent->duplicateOf
            ?? ($parent->getIsDerivative() ? $parent->getCanonical() : null)
            // A row that holds this block has no link to its own source either.
            ?? ($nested ? $this->getSourceRow($parent) : null);

        if (!$sourceOwner || $sourceOwner->id === $parent->id) {
            return null;
        }

        return $this->getAnchor($sourceOwner, $vizyField, $anchor->blockInstanceId, null, $anchor->documentKey ?: null);
    }

    /**
     * A stored UID proves reference shape, not authority over another owner.
     */
    private function _canReferenceForeignParent(
        ElementInterface $owner,
        VizyField $field,
        MatrixAnchor $anchor,
        string $blockUid,
        string $anchorUid,
    ): bool {
        $sourceOwnerId = (int)$anchor->parentOwnerId;

        if ($owner->duplicateOf?->id === $sourceOwnerId) {
            return true;
        }

        if ($owner->getIsDerivative() && (int)$owner->getCanonicalId() === $sourceOwnerId) {
            return true;
        }

        if ($this->_isTrustedMigrationReference($owner, $field, $anchor, $blockUid, $anchorUid)) {
            return true;
        }

        $currentUser = Craft::$app->getUser()->getIdentity();
        $sourceOwner = $anchor->getParentOwner();

        return $currentUser && $sourceOwner && Craft::$app->getElements()->canView($sourceOwner, $currentUser);
    }

    private function _isTrustedMigrationReference(
        ElementInterface $owner,
        VizyField $field,
        MatrixAnchor $anchor,
        string $blockUid,
        string $anchorUid,
    ): bool {
        $key = $this->_migrationTrustKey($owner, $field);

        return $key !== null
            && ($this->trustedMigrationReferences[$key][$blockUid][$anchorUid] ?? null) === (int)$anchor->id;
    }

    private function _migrationTrustKey(ElementInterface $owner, VizyField $field): ?string
    {
        if (!$owner->id || !$owner->siteId || !$field->id) {
            return null;
        }

        return implode(':', [$owner::class, $owner->id, $owner->siteId, $field->id, AnchorDocuments::key($owner, $field)]);
    }

    private function _documentAnchorReferences(mixed $value, int $depth = 0): array
    {
        if ($depth > 64 || !is_array($value)) {
            return [];
        }

        $references = [];
        $attrs = is_array($value['attrs'] ?? null) ? $value['attrs'] : [];
        $values = is_array($attrs['values'] ?? null) ? $attrs['values'] : [];
        $content = is_array($values['content'] ?? null) ? $values['content'] : [];
        $blockUid = $attrs['blockUid'] ?? $attrs['id'] ?? null;
        $anchorUid = $attrs['matrixAnchorUid']
            ?? $values['matrixAnchorUid']
            ?? $content['matrixAnchorUid']
            ?? null;

        if (($value['type'] ?? null) === 'vizyBlock' && is_string($blockUid) && is_string($anchorUid)) {
            $references[] = [$blockUid, $anchorUid];
        }

        foreach ($value as $child) {
            $references = [...$references, ...$this->_documentAnchorReferences($child, $depth + 1)];
        }

        return $references;
    }

    private function _referencedAnchorUids(array $nodes): array
    {
        // Preserve references inside temporarily unresolved Block Types and
        // Hosted placements. Cleanup must not require a complete current schema.
        $uids = [];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (($node['type'] ?? null) === 'vizyBlock') {
                $uid = $node['attrs']['matrixAnchorUid'] ?? null;

                if (is_string($uid) && $uid !== '') {
                    $uids[$uid] = true;
                }

                foreach ($node['attrs']['fieldSlots'] ?? [] as $value) {
                    if (DocumentWalk::isHostedEnvelope($value)) {
                        $uids += $this->_referencedAnchorUids($value['content']);
                    }
                }
            }

            if (is_array($node['content'] ?? null)) {
                $uids += $this->_referencedAnchorUids($node['content']);
            }
        }

        return $uids;
    }

    /**
     * Explains an upload location that uses `owner` in the rows of a Matrix field in a block, where the
     * owner is the anchor, which has no slug or title of its own.
     */
    private function _ownerSubpathException(Matrix $field, InvalidSubpathException $e): ?InvalidSubpathException
    {
        // A chain such as `owner.owner` also reaches past the anchor, so it becomes a single `rootOwner`.
        $pattern = '/(?<![\\w.$])owner(?:\\.owner)*\\b/';
        $subpath = trim($e->subpath, '/');

        if (!preg_match($pattern, $subpath)) {
            return null;
        }

        foreach ($field->getEntryTypes() as $entryType) {
            foreach ($entryType->getFieldLayout()->getCustomFields() as $rowField) {
                if (!$rowField instanceof AssetsField) {
                    continue;
                }

                foreach ($this->_uploadSubpaths($rowField) as [$candidate, $setting]) {
                    if (trim($candidate, '/') !== $subpath) {
                        continue;
                    }

                    return new InvalidSubpathException($e->subpath, Craft::t('vizy', 'Matrix rows in a Vizy block can’t use “owner” in the {field} field’s {setting} setting (“{subpath}”). Use “rootOwner” instead, such as “{suggestion}”.', [
                        'field' => $rowField->name,
                        'setting' => $setting,
                        'subpath' => $subpath,
                        'suggestion' => preg_replace($pattern, 'rootOwner', $subpath),
                    ]), 0, $e);
                }
            }
        }

        return null;
    }

    /**
     * The subpaths an Assets field can resolve, with the name Craft gives each setting, built the same way Craft does.
     *
     * @return array<array{string, string}>
     */
    private function _uploadSubpaths(AssetsField $field): array
    {
        if (!$field->restrictLocation) {
            return [[(string)$field->defaultUploadLocationSubpath, Craft::t('app', 'Default Upload Location')]];
        }

        $subpaths = [[(string)$field->restrictedLocationSubpath, Craft::t('app', 'Asset Location')]];

        if ($field->allowSubfolders) {
            $segments = array_map(static fn(?string $segment): string => trim($segment ?? '', '/'), [
                $field->restrictedLocationSubpath,
                $field->restrictedDefaultUploadSubpath,
            ]);
            array_unshift($subpaths, [
                implode('/', array_filter($segments, static fn(string $segment): bool => $segment !== '')),
                Craft::t('app', 'Default Upload Location'),
            ]);
        }

        return $subpaths;
    }

    /**
     * The stored content rows that mention any of the anchor UIDs, optionally limited to some elements.
     *
     * Every stored reference has a `matrixAnchorUid` key, so several UIDs are found with one search for that key
     * rather than one search for each UID. Rows are read a page at a time to keep memory low, and each row's UIDs
     * are matched at once, so the cost doesn't grow with the number of UIDs.
     *
     * @param string[] $uids
     * @param int[]|null $elementIds
     * @return array<array{elementId: int|string, content: string}>
     */
    private function _referenceRows(array $uids, ?array $elementIds = null, ?int $excludeElementId = null): array
    {
        if ($uids === [] || $elementIds === []) {
            return [];
        }

        $content = new Expression('CAST([[content]] AS ' . (Craft::$app->getDb()->getIsPgsql() ? 'TEXT' : 'CHAR') . ')');
        $wanted = array_flip($uids);
        $anyRow = isset($wanted['']);
        unset($wanted['']);
        $match = $this->_uidMatcher($wanted);
        // An empty UID is in every row, so for it only keep rows that store an empty anchor UID, even JSON-encoded.
        $empty = '/matrixAnchorUid\\\\*"\\s*:\\s*\\\\*"\\\\*"/';
        $rows = [];
        $keep = function(array $batch) use (&$rows, $anyRow, $empty, $match): void {
            foreach ($batch as $row) {
                $content = $row['content'];

                if (is_string($content) && (($anyRow && preg_match($empty, $content)) || $match($content) !== [])) {
                    $rows[] = ['elementId' => $row['elementId'], 'content' => $content];
                }
            }
        };
        $query = (new Query())
            ->select(['id', 'elementId', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['like', $content, $elementIds === null && count($uids) === 1 && !$anyRow ? $uids[0] : 'matrixAnchorUid']);

        if ($excludeElementId !== null) {
            $query->andWhere(['not', ['elementId' => $excludeElementId]]);
        }

        if ($elementIds !== null) {
            // Read the elements a chunk at a time through the elementId index.
            foreach (array_chunk(array_values(array_unique($elementIds)), self::REFERENCE_PAGE_SIZE) as $chunk) {
                $keep((clone $query)->andWhere(['elementId' => $chunk])->all());
            }

            return $rows;
        }

        // Search every element a range of row IDs at a time, so memory stays low on large sites. Fixed ranges use the
        // primary key on both MySQL and PostgreSQL, where a LIMIT in ID order can make PostgreSQL scan the table.
        $maxId = (int)(new Query())->from(Table::ELEMENTS_SITES)->max('id');

        for ($from = 0; $from < $maxId; $from += self::REFERENCE_RANGE_SIZE) {
            $keep((clone $query)->andWhere(['>', 'id', $from])->andWhere(['<=', 'id', $from + self::REFERENCE_RANGE_SIZE])->all());
        }

        // Rows added since the highest ID was read.
        $keep((clone $query)->andWhere(['>', 'id', max($from, $maxId)])->all());

        return $rows;
    }

    /**
     * Which of the UIDs appear anywhere in stored content, reading every row a range of row IDs at a time.
     *
     * @param string[] $uids
     * @return array<string, true>
     */
    private function _uidsInStoredContent(array $uids): array
    {
        $match = $this->_uidMatcher(array_fill_keys($uids, true));
        $content = new Expression('CAST([[content]] AS ' . (Craft::$app->getDb()->getIsPgsql() ? 'TEXT' : 'CHAR') . ')');
        $query = (new Query())->select(['content' => $content])->from(Table::ELEMENTS_SITES)->where(['not', ['content' => null]]);
        $maxId = (int)(new Query())->from(Table::ELEMENTS_SITES)->max('id');
        $found = [];

        for ($from = 0; $from <= $maxId; $from += self::REFERENCE_RANGE_SIZE) {
            foreach ((clone $query)->andWhere(['>', 'id', $from])->andWhere(['<=', 'id', $from + self::REFERENCE_RANGE_SIZE])->column() as $row) {
                $found += $match((string)$row);
            }
        }

        // Rows added since the highest ID was read.
        foreach ((clone $query)->andWhere(['>', 'id', max($from, $maxId)])->column() as $row) {
            $found += $match((string)$row);
        }

        return $found;
    }

    /**
     * Returns a function that gives which of the wanted UIDs some stored content mentions, matched with their exact
     * case like `str_contains()`. UUIDs are all found in one pass, so the cost doesn't grow with the number wanted.
     *
     * @param array<string, mixed> $wanted UIDs as keys
     * @return Closure(string): array<string, mixed>
     */
    private function _uidMatcher(array $wanted): Closure
    {
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
        // Anything else, such as a UID that isn't a UUID, is looked for on its own.
        $others = array_filter(array_keys($wanted), static fn(string|int $uid): bool => !preg_match("/^{$uuid}$/i", (string)$uid));

        return static function(string $content) use ($wanted, $others, $uuid): array {
            preg_match_all("/{$uuid}/i", $content, $matches);
            $found = array_intersect_key($wanted, array_flip($matches[0]));

            foreach ($others as $uid) {
                if (str_contains($content, (string)$uid)) {
                    $found[$uid] = $wanted[$uid];
                }
            }

            return $found;
        };
    }

    /**
     * Reads only the elements that can mention the anchors, using what the current transaction already searched.
     *
     * @param MatrixAnchor[] $anchors
     * @param string[] $uids
     */
    private function _indexedReferenceRows(array $anchors, array $uids): array
    {
        $this->_bindReferenceIndex();

        // After a large import in one transaction, reading every written element costs more than a fresh search.
        if (count($this->_referenceTouchedIds()) > self::REFERENCE_TOUCHED_LIMIT) {
            return $this->_referenceRows($uids);
        }

        $missing = array_values(array_filter($uids, fn(string $uid): bool => !isset($this->_referenceCandidates[$uid])));

        if ($missing !== []) {
            // Include the owners' other anchors, so the rest of a save or delete reuses this search.
            $parentOwnerIds = array_values(array_unique(array_filter(array_map(static fn(MatrixAnchor $anchor): int => (int)$anchor->parentOwnerId, $anchors))));
            $siblings = [];

            if ($parentOwnerIds !== []) {
                $siblings = (new Query())
                    ->select(['elements.uid'])
                    ->from(['anchors' => VizyTable::MATRIX_ANCHORS])
                    ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[anchors.id]]')
                    ->where(['anchors.parentOwnerId' => $parentOwnerIds])
                    ->column();
            }

            $search = [];

            foreach ([...$missing, ...$siblings] as $uid) {
                if (!isset($this->_referenceCandidates[$uid])) {
                    $search[(string)$uid] = [];
                }
            }

            $match = $this->_uidMatcher($search);

            foreach ($this->_referenceRows(array_map('strval', array_keys($search))) as $row) {
                foreach ($match($row['content']) as $uid => $elementIds) {
                    $search[$uid][(int)$row['elementId']] = true;
                }
            }

            // Only remember the search once it has finished.
            $this->_referenceCandidates += $search;
        }

        $elementIds = $this->_referenceTouchedIds();

        foreach ($uids as $uid) {
            $elementIds += $this->_referenceCandidates[$uid];
        }

        $parentOwnerIds = array_unique(array_map(static fn(MatrixAnchor $anchor): int => (int)$anchor->parentOwnerId, $anchors));

        return $this->_referenceRows($uids, array_keys($elementIds), count($parentOwnerIds) === 1 ? $parentOwnerIds[0] : null);
    }

    /** @return array<int, true> */
    private function _referenceTouchedIds(): array
    {
        // Elements being saved for the first time are recorded once they have an ID, even if a check runs before
        // their after-save event.
        foreach ($this->_referenceNewElements as $key => $element) {
            if ($element->id) {
                $this->_referenceTouched[(int)$element->id] = true;
                unset($this->_referenceNewElements[$key]);
            }
        }

        return $this->_referenceTouched;
    }

    /**
     * Binds the reference index to the transaction that's open now, starting a new one if it belonged to an
     * earlier transaction. Returns false outside a transaction.
     */
    private function _bindReferenceIndex(): bool
    {
        $transaction = Craft::$app->getDb()->getTransaction();

        if (!$transaction?->getIsActive()) {
            return false;
        }

        if ($this->_referenceTransaction?->get() !== $transaction) {
            $this->_clearReferenceIndex();
            $this->_referenceTransaction = \WeakReference::create($transaction);
        }

        return true;
    }

    /** Whether the reference index belongs to the transaction that's open now. */
    private function _referenceIndexIsCurrent(): bool
    {
        $transaction = Craft::$app->getDb()->getTransaction();

        return $transaction !== null && $this->_referenceTransaction?->get() === $transaction;
    }

    private function _clearReferenceIndex(): void
    {
        $this->_referenceCandidates = [];
        $this->_referenceTouched = [];
        $this->_referenceNewElements = [];
        $this->_referenceTransaction = null;
    }

    /**
     * The anchors of an owner's drafts and revisions, which Craft deletes with the owner.
     *
     * @return MatrixAnchor[]
     */
    private function _derivativeAnchors(ElementInterface $owner): array
    {
        $derivativeIds = [];

        foreach (['draftId' => Table::DRAFTS, 'revisionId' => Table::REVISIONS] as $column => $table) {
            array_push($derivativeIds, ...(new Query())
                ->select(['elements.id'])
                ->from(['elements' => Table::ELEMENTS])
                ->innerJoin(['derivatives' => $table], "[[derivatives.id]] = [[elements.$column]]")
                ->where(['derivatives.canonicalId' => $owner->id])
                ->column());
        }

        if ($derivativeIds === []) {
            return [];
        }

        $query = MatrixAnchor::find();
        $query->parentOwnerId = $derivativeIds;

        return $query
            ->site('*')
            ->unique()
            ->status(null)
            ->trashed(null)
            ->all();
    }

    private function _restoreMatrixFields(MatrixAnchor $anchor): void
    {
        $fields = $this->_matrixFieldsForAnchor($anchor);

        foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
            $localized = clone $anchor;
            $localized->siteId = $siteId;

            foreach ($fields as $field) {
                $field->afterElementRestore($localized);
            }
        }
    }

    private function _matrixFieldsForAnchor(MatrixAnchor $anchor): array
    {
        $fieldIds = (new Query())
            ->select('fieldId')
            ->distinct()
            ->from(Table::ENTRIES)
            ->where(['primaryOwnerId' => $anchor->id])
            ->column();
        $fields = [];

        foreach ($fieldIds as $fieldId) {
            $field = Craft::$app->getFields()->getFieldById($fieldId);

            if ($field instanceof Matrix) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    private function _blockHasMatrixJsonContent(VizyBlock $block): bool
    {
        // Vizy 4 stores placements in fieldSlots (UID keys); legacy JSON may still
        // use Matrix handles. Check both against the Block Type layout.
        $slots = $block->rawFieldValues();
        $fieldLayout = $block->blockType()?->getFieldLayout();

        if (!$fieldLayout) {
            return false;
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            if (!$field instanceof Matrix) {
                continue;
            }

            $handle = $field->handle;
            $uid = $field->layoutElement?->uid;

            if (array_key_exists($handle, $slots) && $this->_matrixContentFilled($slots[$handle])) {
                return true;
            }

            if ($uid && array_key_exists($uid, $slots) && $this->_matrixContentFilled($slots[$uid])) {
                return true;
            }
        }

        return false;
    }

    private function _matrixContentFilled(mixed $content): bool
    {
        return $content !== null && $content !== '' && $content !== [];
    }

    private function _applyFieldLayout(MatrixAnchor $anchor, ?FieldLayout $fieldLayout): MatrixAnchor
    {
        if ($fieldLayout) {
            $anchor->setFieldLayout($fieldLayout);
        }

        return $anchor;
    }

    private function _mutexLockName(
        ElementInterface $parentOwner,
        VizyField $vizyField,
        string $blockInstanceId,
        ?string $documentKey,
    ): string {
        return sprintf(
            'vizy-matrix-anchor:%d:%d:%s:%s',
            (int)$parentOwner->id,
            $vizyField->id,
            $documentKey ?? 'legacy',
            $blockInstanceId,
        );
    }

    private function _containsStoredAnchorReference(
        mixed $value,
        string $blockUid,
        string $anchorUid,
        int $depth = 0,
    ): bool {
        if ($depth > 64) {
            return false;
        }

        if (is_string($value)) {
            try {
                $decoded = Json::decode($value);
            } catch (\Throwable) {
                return false;
            }

            return is_array($decoded)
                && $this->_containsStoredAnchorReference($decoded, $blockUid, $anchorUid, $depth + 1);
        }

        if (!is_array($value)) {
            return false;
        }

        $attrs = is_array($value['attrs'] ?? null) ? $value['attrs'] : [];
        $values = is_array($attrs['values'] ?? null) ? $attrs['values'] : [];
        $content = is_array($values['content'] ?? null) ? $values['content'] : [];
        $storedBlockUid = $attrs['blockUid'] ?? $attrs['id'] ?? null;
        $storedAnchorUid = $attrs['matrixAnchorUid']
            ?? $values['matrixAnchorUid']
            ?? $content['matrixAnchorUid']
            ?? null;

        if (
            ($value['type'] ?? null) === 'vizyBlock'
            && $storedBlockUid === $blockUid
            && $storedAnchorUid === $anchorUid
        ) {
            return true;
        }

        foreach ($value as $child) {
            if ($this->_containsStoredAnchorReference($child, $blockUid, $anchorUid, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function _storedAnchorReferenceCount(
        ElementInterface $owner,
        string $blockUid,
        string $anchorUid,
    ): int {
        if (!$owner->id) {
            return 0;
        }

        $storedValues = (new Query())
            ->select('content')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $owner->id])
            ->column();

        return array_sum(array_map(
            fn(mixed $stored): int => $this->_countStoredAnchorReferences($stored, $blockUid, $anchorUid),
            $storedValues,
        ));
    }

    private function _countStoredAnchorReferences(
        mixed $value,
        string $blockUid,
        string $anchorUid,
        int $depth = 0,
    ): int {
        if ($depth > 64) {
            return 0;
        }

        if (is_string($value)) {
            try {
                $value = Json::decode($value);
            } catch (\Throwable) {
                return 0;
            }
        }

        if (!is_array($value)) {
            return 0;
        }

        $attrs = is_array($value['attrs'] ?? null) ? $value['attrs'] : [];
        $values = is_array($attrs['values'] ?? null) ? $attrs['values'] : [];
        $content = is_array($values['content'] ?? null) ? $values['content'] : [];
        $count = ($value['type'] ?? null) === 'vizyBlock'
            && ($attrs['blockUid'] ?? $attrs['id'] ?? null) === $blockUid
            && ($attrs['matrixAnchorUid'] ?? $values['matrixAnchorUid'] ?? $content['matrixAnchorUid'] ?? null) === $anchorUid
            ? 1
            : 0;

        foreach ($value as $child) {
            $count += $this->_countStoredAnchorReferences($child, $blockUid, $anchorUid, $depth + 1);
        }

        return $count;
    }

    private function _createAnchor(
        ElementInterface $parentOwner,
        VizyField $vizyField,
        string $blockInstanceId,
        ?FieldLayout $fieldLayout,
        ?string $anchorUid,
        ?string $documentKey,
    ): ?MatrixAnchor {
        $anchor = new MatrixAnchor([
            'vizyFieldId' => $vizyField->id,
            'blockInstanceId' => $blockInstanceId,
            'parentOwnerId' => (int)$parentOwner->id,
            'documentKey' => $documentKey ?? '',
            'siteId' => $parentOwner->siteId,
        ]);
        $anchor->setParentOwner($parentOwner);

        if ($fieldLayout) {
            $anchor->setFieldLayout($fieldLayout);
        }

        try {
            if (Craft::$app->getElements()->saveElement($anchor)) {
                // No other content can mention a new anchor's UID yet. Content saved after this is checked anyway.
                if ($this->_referenceIndexIsCurrent()) {
                    $this->_referenceCandidates[$anchor->uid] = [];
                }

                return $anchor;
            }
        } catch (IntegrityException $e) {
            $existing = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

            if ($existing) {
                return $this->_applyFieldLayout($existing, $fieldLayout);
            }

            throw $e;
        }

        $existing = $this->getAnchor($parentOwner, $vizyField, $blockInstanceId, null, $documentKey);

        if ($existing) {
            return $this->_applyFieldLayout($existing, $fieldLayout);
        }

        Vizy::error('Unable to save Vizy matrix anchor: ' . implode(', ', $anchor->getErrorSummary(true)));

        return null;
    }

}
