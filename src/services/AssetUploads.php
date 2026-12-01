<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\db\Table;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\records\AssetUploadBatch;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\fields\Assets;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use yii\base\Event;

use RuntimeException;
use Throwable;

/**
 * Focused, durable post-owner-save Asset work.
 */
final class AssetUploads extends Component
{
    // Properties
    // =========================================================================

    private array $registrations = [];
    private array $results = [];
    private bool $flushing = false;
    private mixed $moveAssetHandler = null;
    // Asset lookups shared within one flush, finalization or retry. See `_discoverWork()`.
    private ?array $lookups = null;


    // Public Methods
    // =========================================================================

    public function setMoveAssetHandlerForTesting(?callable $handler): void
    {
        $this->moveAssetHandler = $handler;
    }

    public function resetRequestStateForTesting(): void
    {
        $this->registrations = [];
        $this->results = [];
        $this->flushing = false;
        $this->moveAssetHandler = null;
        $this->lookups = null;
    }

    public function defer(ElementInterface $owner, VizyField $field, VizyDocument $document): void
    {
        $key = $this->_scopeKey($owner, $field);
        // Later saves of the owner in the same transaction keep the draft it was published from.
        $sourceDraft = $this->_sourceDraft($owner) ?? ($this->registrations[$key]['sourceDraft'] ?? null);
        $this->registrations[$key] = compact('owner', 'field', 'document', 'sourceDraft');
        $this->results[$key] = $this->_result('pending', null, 0, [], 'awaitingOwnerTransactionCommit');
    }

    public function handleAfterSave(ElementEvent $event): void
    {
        $keys = $this->_registrationKeysForOwner($event->element);

        if ($keys === [] || $this->_hasActiveTransaction()) {
            return;
        }

        $this->_flush($keys);
    }

    /**
     * Yii exposes these events specifically for the public outermost
     * transaction boundary; nested savepoint commits never trigger them.
     */
    public function handleTransactionCommit(Event $event): void
    {
        if (!$this->flushing) {
            $this->_flush(array_keys($this->registrations));
        }
    }

    public function handleTransactionRollback(Event $event): void
    {
        if ($this->flushing) {
            return;
        }

        foreach (array_keys($this->registrations) as $key) {
            unset($this->results[$key]);
        }

        $this->registrations = [];
    }

    public function finalizeDocument(VizyDocument $persistedSnapshot): array
    {
        $owner = $persistedSnapshot->owner();
        $field = $persistedSnapshot->field();

        if (!$owner || !$owner->id || !$owner->siteId || !$field?->uid) {
            throw new RuntimeException('Asset finalization requires a persisted owner/site and Vizy field UID.');
        }

        if ($this->_hasActiveTransaction()) {
            $this->defer($owner, $field, $persistedSnapshot);

            return $this->results[$this->_scopeKey($owner, $field)];
        }

        $ownsLookups = $this->lookups === null;
        $this->lookups ??= [];

        try {
            $result = $this->_finalizeSnapshot($persistedSnapshot, [], $this->_sourceDraft($owner));
        } finally {
            if ($ownsLookups) {
                $this->lookups = null;
            }
        }

        $this->results[$this->_scopeKey($owner, $field)] = $result;

        return $result;
    }

    public function retryBatch(int $batchId): array
    {
        $batch = AssetUploadBatch::findOne($batchId);

        if (!$batch) {
            throw new RuntimeException("Unknown Vizy Asset upload batch {$batchId}.");
        }

        if (str_starts_with((string)$batch->derivativeKey, 'draft:') || $batch->derivativeKey === 'livePreview') {
            return $this->_result('pending', (int)$batch->id, (int)$batch->attempts, [], (string)$batch->lastError);
        }

        $ownsLookups = $this->lookups === null;
        $this->lookups ??= [];

        try {
            return $this->_execute($batch);
        } finally {
            if ($ownsLookups) {
                $this->lookups = null;
            }
        }
    }

    public function resultForOwner(ElementInterface $owner, VizyField $field): ?array
    {
        return $this->results[$this->_scopeKey($owner, $field)] ?? null;
    }

    public function resultForDocument(VizyDocument $document): ?array
    {
        $owner = $document->owner();
        $field = $document->field();

        if (!$owner?->id || !$owner->siteId || !$field?->uid || $owner->getIsRevision()) {
            return null;
        }

        // Historical failures must not describe replacement or unsaved content.
        $batch = AssetUploadBatch::find()->where([
            'ownerType' => $owner::class,
            'ownerId' => $owner->id,
            'siteId' => $owner->siteId,
            'derivativeKey' => $this->_derivativeKey($owner),
            'fieldUid' => $field->uid,
            'snapshotHash' => hash('sha256', Vizy::$plugin->getDocuments()->serializeValue($document)),
        ])->andWhere($this->_placementCondition($owner, $field))->orderBy(['id' => SORT_DESC])->one();

        if (!$batch) {
            return null;
        }

        return $this->_result(
            (string)$batch->status,
            (int)$batch->id,
            (int)$batch->attempts,
            $batch->status === 'failed' && $batch->lastError ? [(string)$batch->lastError] : [],
            $batch->status === 'pending' ? $batch->lastError : null,
        );
    }

    public function statusForOwner(ElementInterface $owner, VizyField $field): array
    {
        if (!$owner->id || !$owner->siteId || !$field->uid) {
            return [];
        }

        return array_map(static fn(AssetUploadBatch $batch) => [
            'batchId' => (int)$batch->id,
            'status' => (string)$batch->status,
            'attempts' => (int)$batch->attempts,
            'lastError' => $batch->lastError,
            'deferredReason' => $batch->status === 'pending' ? $batch->lastError : null,
        ], AssetUploadBatch::find()->where([
            'ownerType' => $owner::class,
            'ownerId' => $owner->id,
            'siteId' => $owner->siteId,
            'fieldUid' => $field->uid,
        ])->andWhere($this->_placementCondition($owner, $field))->orderBy(['id' => SORT_DESC])->all());
    }


    // Private Methods
    // =========================================================================

    private function _finalizeSnapshot(VizyDocument $persistedSnapshot, array $preflightErrors = [], ?array $sourceDraft = null): array
    {
        $owner = $persistedSnapshot->owner();
        $field = $persistedSnapshot->field();

        if ($owner->getIsRevision()) {
            return $this->_result('nonFinalizable', null, 0, [], 'revisionAssetsNeverFinalize');
        }

        // Look for work before serializing the snapshot, which resolves every Block's Matrix
        // rows. Most saves have none, and an owner deleted later in the same transaction (an
        // applied draft, or an entry nested in it) has no rows left to resolve.
        $work = $this->_discoverWork($persistedSnapshot);

        if ($work === []) {
            return $this->_result('complete');
        }

        if (!$this->_ownerExists($owner)) {
            return $this->_result('nonFinalizable', null, 0, [], 'ownerDeleted');
        }

        $snapshot = Vizy::$plugin->getDocuments()->serializeValue($persistedSnapshot);
        $snapshotHash = hash('sha256', $snapshot);
        $workJson = Json::encode($work);
        $workFingerprint = $this->_workFingerprint($persistedSnapshot);
        $identity = [
            'snapshotHash' => $snapshotHash,
            'workFingerprint' => $workFingerprint,
            'ownerType' => $owner::class,
            'ownerId' => $owner->id,
            'siteId' => $owner->siteId,
            'derivativeKey' => $this->_derivativeKey($owner),
            'fieldUid' => $field->uid,
            'ownerPlacementUid' => FieldPlacements::uid($owner, $field),
        ];
        $now = Db::prepareDateForDb(DateTimeHelper::now());
        Db::upsert(Table::ASSET_UPLOAD_BATCHES, [
            ...$identity,
            'workJson' => $workJson,
            'status' => 'pending',
            'attempts' => 0,
            'lastError' => null,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], false, updateTimestamp: false);
        $batch = AssetUploadBatch::findOne($identity);

        if (!$batch) {
            throw new RuntimeException('Unable to register the Vizy Asset upload batch.');
        }

        if ($owner->getIsDraft() || $this->_isLivePreview()) {
            $reason = $owner->getIsDraft() ? 'draftDeferredUntilCanonicalPublish' : 'livePreviewDeferred';
            $batch->status = 'pending';
            $batch->lastError = $reason;

            if ($owner->getIsDraft()) {
                // Check temporary upload ownership now, as the user saving the uploads into
                // the draft, and mark only their own uploads. Whoever later publishes the draft
                // then only needs destination permission for those.
                $this->_markAuthorVerified($batch, $this->_ownTemporaryAssetIds($work));
            }

            $batch->save(false);

            return $this->_result('pending', (int)$batch->id, (int)$batch->attempts, [], $reason);
        }

        // Carry the draft's checked uploads onto the published batch, so retries keep them.
        if ($sourceDraft && $this->_markAuthorVerified($batch, $this->_draftVerifiedAssetIds($owner, $field, $sourceDraft))) {
            $batch->save(false);
        }

        if ($preflightErrors !== []) {
            $batch->attempts = (int)$batch->attempts + 1;
            $batch->status = 'failed';
            $batch->lastError = implode("\n", $preflightErrors);
            $batch->save(false);

            return $this->_result('failed', (int)$batch->id, (int)$batch->attempts, $preflightErrors);
        }

        return $this->_execute($batch);
    }

    /**
     * Fingerprints every referenced Asset and its policy, including ones that
     * can stay in place, so a retry still matches after a partial move.
     */
    private function _workFingerprint(VizyDocument $document): string
    {
        return hash('sha256', Json::encode($this->_discoverWork($document, true)));
    }

    private function _discoverWork(VizyDocument $document, bool $includeRetained = false): array
    {
        $ownsLookups = $this->lookups === null;
        $this->lookups ??= [];

        try {
            $work = [];
            $requiresWork = [];
            $owner = $document->owner();
            $slots = [];
            $images = [];

            // Collect every Block Assets value and Image node first, so the Assets they
            // reference are looked up together rather than once per occurrence.
            // TipTap + Hosted Blocks — DocumentWalk enters Hosted Vizy placements.
            foreach (\verbb\vizy\document\DocumentWalk::blocks($document, true) as $block) {
                $layout = $block->blockType()?->getFieldLayout();

                if (!$layout) {
                    continue;
                }

                foreach ($layout->getCustomFieldElements() as $placement) {
                    $assetField = $placement->getField();

                    if (!$assetField instanceof Assets || !$block->hasRawFieldValue($placement->uid)) {
                        continue;
                    }

                    $slots[] = [
                        'block' => $block,
                        'field' => $assetField,
                        'placementUid' => $placement->uid,
                        'storedIds' => $this->_storedAssetIds($block->rawFieldValue($placement->uid)),
                    ];
                }
            }

            foreach (\verbb\vizy\document\DocumentWalk::tipTapNodes($document, true) as $visit) {
                $node = $visit['node'];

                if (($node['type'] ?? null) === 'image' && is_string($node['attrs']['assetUid'] ?? null)) {
                    $images[] = [
                        'uid' => $node['attrs']['assetUid'],
                        'siteId' => $visit['document']->siteId(),
                        'path' => $visit['path'],
                    ];
                }
            }

            // Each Assets value serializes to the IDs of the Assets that still exist, in order
            // and once each. Values that aren't a plain list of IDs go through Craft's field.
            $existingIds = $this->_existingAssetIds(array_merge([], ...array_filter(array_column($slots, 'storedIds'))));

            foreach ($slots as $index => $slot) {
                if ($slot['storedIds'] !== null) {
                    $slots[$index]['ids'] = array_values(array_unique(array_filter(
                        $slot['storedIds'],
                        static fn(int $assetId) => isset($existingIds[$assetId]),
                    )));

                    continue;
                }

                $doc = $slot['block']->document();
                $serialized = $slot['field']->serializeValue(
                    $doc->blockElement($slot['block'])->getFieldValue($slot['field']->handle),
                    $doc->blockElement($slot['block']),
                );
                $slots[$index]['ids'] = array_values(array_filter(is_array($serialized) ? $serialized : [], 'is_numeric'));
            }

            // Look up the Image node Assets, then which referenced Assets are temporary, and the
            // Block Assets that might stay where they are, before deciding what needs work.
            $imageAssets = $this->_assetsByUid($images);
            $blockAssetIds = array_map('intval', array_merge([], ...array_column($slots, 'ids')));
            $this->_temporaryAssetIds([
                ...array_map(static fn(Asset $asset) => (int)$asset->id, array_values(array_filter($imageAssets))),
                ...($includeRetained || !$owner ? [] : $blockAssetIds),
            ]);

            if (!$includeRetained && $owner) {
                $this->_assetsById($blockAssetIds);
            }

            foreach ($slots as $slot) {
                $policy = $this->_fieldPolicy($slot['field']);

                foreach ($slot['ids'] as $assetId) {
                    $this->_addWork($work, (int)$assetId, null, $policy, [
                        'kind' => 'fieldPlacement',
                        'blockUid' => $slot['block']->uid(),
                        'placementUid' => $slot['placementUid'],
                        'path' => $slot['block']->path(),
                    ]);

                    if (!$includeRetained && (!$owner || !$this->_canRetainExistingAsset((int)$assetId, $policy, $owner))) {
                        $requiresWork[(int)$assetId] = true;
                    }
                }
            }

            foreach ($images as $image) {
                $asset = $imageAssets[$image['siteId'] . '|' . $image['uid']] ?? null;

                if ($asset instanceof Asset) {
                    if ($this->_temporaryAssetIds([(int)$asset->id]) === []) {
                        continue;
                    }

                    $this->_addWork($work, (int)$asset->id, $asset->uid, [
                        'kind' => 'semanticPending',
                    ], ['kind' => 'semanticImage', 'path' => $image['path']]);
                    $requiresWork[(int)$asset->id] = true;
                }
            }

            // An existing Asset that every placement can keep where it is needs no
            // finalization, so it neither registers a batch nor defers a draft.
            if (!$includeRetained) {
                $work = array_intersect_key($work, $requiresWork);
            }

            ksort($work);

            return array_values($work);
        } finally {
            if ($ownsLookups) {
                $this->lookups = null;
            }
        }
    }

    /**
     * The Asset IDs stored in a Block Assets value, or null when it isn't a plain list of IDs,
     * such as Vizy 3's JSON text, and needs Craft's field to normalize it.
     */
    private function _storedAssetIds(mixed $raw): ?array
    {
        if (!is_array($raw) || array_key_exists('data', $raw)) {
            return null;
        }

        $ids = [];

        // Craft drops empty values before it queries the rest.
        foreach (array_filter($raw) as $value) {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                return null;
            }

            $ids[] = (int)$value;
        }

        return $ids;
    }

    /**
     * Which of the IDs belong to Assets that a relation field still serializes: in any site
     * and with any status, but not trashed, as `BaseRelationField::serializeValue()` queries.
     */
    private function _existingAssetIds(array $assetIds): array
    {
        $existing = $this->lookups['existing'] ?? [];
        $missing = array_values(array_unique(array_diff($assetIds, array_keys($existing))));

        if ($missing !== []) {
            $found = array_flip(Asset::find()->id($missing)->drafts(null)->status(null)->site('*')->unique()->ids());

            foreach ($missing as $assetId) {
                $existing[$assetId] = isset($found[$assetId]);
            }

            $this->lookups['existing'] = $existing;
        }

        return array_filter(array_intersect_key($existing, array_flip($assetIds)));
    }

    /**
     * The Assets with the given IDs, keyed by ID, found as `Assets::getAssetById()` finds them.
     */
    private function _assetsById(array $assetIds): array
    {
        $assets = $this->lookups['assets'] ?? [];
        $missing = array_values(array_unique(array_diff($assetIds, array_keys($assets))));

        if ($missing !== []) {
            $found = Asset::find()
                ->id($missing)
                ->site('*')
                ->preferSites([Craft::$app->getSites()->getCurrentSite()->id])
                ->unique()
                ->indexBy('id')
                ->all();

            foreach ($missing as $assetId) {
                $assets[$assetId] = $found[$assetId] ?? null;
            }

            $this->lookups['assets'] = $assets;
        }

        return array_intersect_key($assets, array_flip($assetIds));
    }

    /**
     * Image node Assets keyed by site ID and UID, found as `Elements::getElementByUid()` finds them.
     */
    private function _assetsByUid(array $images): array
    {
        $assets = $this->lookups['uids'] ?? [];
        $missing = [];

        foreach ($images as $image) {
            if (!array_key_exists($image['siteId'] . '|' . $image['uid'], $assets)) {
                $missing[(string)$image['siteId']]['siteId'] = $image['siteId'];
                $missing[(string)$image['siteId']]['uids'][$image['uid']] = true;
            }
        }

        foreach ($missing as $site) {
            $found = Asset::find()
                ->siteId($site['siteId'])
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->uid(array_keys($site['uids']))
                ->indexBy('uid')
                ->all();

            foreach (array_keys($site['uids']) as $uid) {
                $assets[$site['siteId'] . '|' . $uid] = $found[$uid] ?? null;
            }
        }

        $this->lookups['uids'] = $assets;
        $keys = array_map(static fn(array $image) => $image['siteId'] . '|' . $image['uid'], $images);

        return array_intersect_key($assets, array_flip($keys));
    }

    /**
     * Which of the IDs belong to temporary uploads.
     */
    private function _temporaryAssetIds(array $assetIds): array
    {
        $temporary = $this->lookups['temporary'] ?? [];
        $missing = array_values(array_unique(array_diff($assetIds, array_keys($temporary))));

        if ($missing !== []) {
            $found = array_flip(Craft::$app->getAssets()->createTempAssetQuery()->id($missing)->ids());

            foreach ($missing as $assetId) {
                $temporary[$assetId] = isset($found[$assetId]);
            }

            $this->lookups['temporary'] = $temporary;
        }

        return array_filter(array_intersect_key($temporary, array_flip($assetIds)));
    }

    private function _canRetainExistingAsset(int $assetId, array $policy, ElementInterface $owner): bool
    {
        $asset = $this->_assetsById([$assetId])[$assetId] ?? null;

        if (!$asset || $this->_temporaryAssetIds([$assetId]) !== []) {
            return false;
        }

        try {
            return $this->_canRetainLocation($asset, $policy, $owner);
        } catch (Throwable) {
            // Unresolvable dynamic subpaths stay as work so execution reports them.
            return false;
        }
    }

    /**
     * The temporary uploads in the work that the user saving the draft uploaded themselves.
     * Only an upload's own uploader vouches for it, so a user who can merely view it, such as
     * an admin editing the draft, marks nothing, and nor does a save with no user.
     */
    private function _ownTemporaryAssetIds(array $work): array
    {
        $actor = Craft::$app->getUser()->getIdentity();

        if (!$actor) {
            return [];
        }

        $assetIds = [];

        foreach ($work as $item) {
            if (($item['policy']['kind'] ?? null) !== 'field') {
                continue;
            }

            $asset = Craft::$app->getAssets()->getAssetById((int)$item['assetId']);

            if (
                $asset
                && Craft::$app->getAssets()->createTempAssetQuery()->id($asset->id)->exists()
                && (int)$asset->uploaderId === (int)$actor->id
            ) {
                $assetIds[] = (int)$asset->id;
            }
        }

        return $assetIds;
    }

    /**
     * The uploads checked on any save of the draft an owner was published from. Each was
     * checked as a user who could access it when they saved it into that draft.
     */
    private function _draftVerifiedAssetIds(ElementInterface $owner, VizyField $field, array $sourceDraft): array
    {
        $workJsons = AssetUploadBatch::find()
            ->select(['workJson'])
            ->where([
                'ownerType' => $owner::class,
                'ownerId' => $sourceDraft['ownerId'],
                'fieldUid' => $field->uid,
            ])
            ->andWhere($sourceDraft['derivativeKey'] !== null
                ? ['derivativeKey' => $sourceDraft['derivativeKey']]
                : ['like', 'derivativeKey', 'draft:%', false])
            ->column();
        $assetIds = [];

        foreach ($workJsons as $workJson) {
            $work = Json::decodeIfJson((string)$workJson);

            foreach (is_array($work) ? $work : [] as $item) {
                if (!empty($item['authorVerified']) && isset($item['assetId'])) {
                    $assetIds[(int)$item['assetId']] = (int)$item['assetId'];
                }
            }
        }

        return array_values($assetIds);
    }

    /**
     * Flags the batch's work items for the given uploads. Flags are only ever added, and
     * the work fingerprint doesn't include them. Returns whether anything changed.
     */
    private function _markAuthorVerified(AssetUploadBatch $batch, array $assetIds): bool
    {
        if ($assetIds === []) {
            return false;
        }

        $assetIds = array_flip($assetIds);
        $work = Json::decode((string)$batch->workJson);
        $changed = false;

        foreach ($work as &$item) {
            if (isset($assetIds[(int)$item['assetId']]) && empty($item['authorVerified'])) {
                $item['authorVerified'] = true;
                $changed = true;
            }
        }

        unset($item);

        if ($changed) {
            $batch->workJson = Json::encode($work);
        }

        return $changed;
    }

    private function _addWork(array &$work, int $assetId, ?string $assetUid, array $policy, array $source): void
    {
        $fingerprint = hash('sha256', Json::encode($policy));
        $key = (string)$assetId;

        if (!isset($work[$key])) {
            $work[$key] = compact('assetId', 'assetUid', 'policy', 'fingerprint') + ['sources' => []];
        } elseif ($work[$key]['fingerprint'] !== $fingerprint) {
            $work[$key]['conflictingFingerprint'] = $fingerprint;
        }

        $work[$key]['sources'][] = $source;
    }

    private function _fieldPolicy(Assets $field): array
    {
        return [
            'kind' => 'field',
            'fieldUid' => $field->uid,
            'volumeSource' => $field->restrictLocation ? $field->restrictedLocationSource : $field->defaultUploadLocationSource,
            'subpath' => $field->restrictLocation
                ? implode('/', array_filter([$field->restrictedLocationSubpath, $field->allowSubfolders ? $field->restrictedDefaultUploadSubpath : null]))
                : $field->defaultUploadLocationSubpath,
            'restrictedBaseSubpath' => $field->restrictedLocationSubpath,
            'restrictLocation' => $field->restrictLocation,
            'allowSubfolders' => $field->allowSubfolders,
        ];
    }

    private function _execute(AssetUploadBatch $batch): array
    {
        if ($batch->status === 'complete') {
            return $this->_result('complete', (int)$batch->id, (int)$batch->attempts);
        }

        $work = Json::decode((string)$batch->workJson);
        $errors = [];
        $owner = null;

        try {
            [$owner, $currentDocument] = $this->_loadCurrentSnapshot($batch);
            $currentSnapshot = Vizy::$plugin->getDocuments()->serializeValue($currentDocument);

            if (
                !hash_equals((string)$batch->snapshotHash, hash('sha256', $currentSnapshot))
                || !hash_equals((string)$batch->workFingerprint, $this->_workFingerprint($currentDocument))
            ) {
                $errors[] = 'staleSnapshot: the owner, field value, or trusted destination policy changed after registration.';
            }
        } catch (Throwable $exception) {
            $errors[] = 'snapshotUnavailable: ' . $exception->getMessage();
        }

        foreach ($work as $item) {
            if (isset($item['conflictingFingerprint'])) {
                $errors[] = "Asset {$item['assetId']} has conflicting destination policies.";
            }
        }

        if ($errors === [] && $owner) {
            foreach ($work as $item) {
                try {
                    $this->_executeItem($item, $owner);
                } catch (Throwable $exception) {
                    $errors[] = "Asset {$item['assetId']}: {$exception->getMessage()}";
                }
            }

            // Moves change where Assets are and whether they're temporary.
            if ($work !== [] && $this->lookups !== null) {
                $this->lookups = [];
            }
        }

        $batch->attempts = (int)$batch->attempts + 1;
        $batch->status = $errors === [] ? 'complete' : 'failed';
        $batch->lastError = $errors === [] ? null : implode("\n", $errors);
        $batch->save(false);

        return [
            'status' => (string)$batch->status,
            'batchId' => (int)$batch->id,
            'attempts' => (int)$batch->attempts,
            'errors' => $errors,
            'deferredReason' => null,
        ];
    }

    private function _executeItem(array $item, ElementInterface $owner): void
    {
        $asset = Craft::$app->getAssets()->getAssetById((int)$item['assetId']);

        if (!$asset) {
            throw new RuntimeException('Referenced Asset is unavailable.');
        }

        $policy = $item['policy'];
        $isTemporary = Craft::$app->getAssets()->createTempAssetQuery()->id($asset->id)->exists();

        if (($policy['kind'] ?? null) === 'semanticPending') {
            // Defense in depth: older batches may still list volume-resident
            // semantic Images; those are already finalized.
            if (!$isTemporary) {
                return;
            }

            throw new RuntimeException('semanticImagePolicyPending: semantic Image finalization requires a server-owned Image policy.');
        }

        // Keeping a file in a permitted location is read-only, including a
        // restricted field whose destination is already satisfied.
        if (!$isTemporary && $policy['kind'] === 'field' && $this->_canRetainLocation($asset, $policy, $owner)) {
            return;
        }

        $actor = Craft::$app->getUser()->getIdentity();

        // Temporary uploads belong to their uploader. Destination permission
        // alone never authorizes taking another user's pending file. Uploads in
        // a published draft were checked as the user who saved them into it.
        if ($isTemporary && $actor && empty($item['authorVerified']) && !Craft::$app->getElements()->canView($asset, $actor)) {
            throw new RuntimeException('The current actor cannot access this temporary Asset.');
        }

        $folder = null;

        if ($policy['kind'] === 'field') {
            $field = Craft::$app->getFields()->getFieldByUid($policy['fieldUid']);

            if (!$field instanceof Assets) {
                throw new RuntimeException('Assets field policy is no longer resolvable.');
            }

            $this->_assertActorCanSaveToSource((string)$policy['volumeSource']);
            $folder = Craft::$app->getAssets()->getFolderById($field->resolveDynamicPathToFolderId($owner));
        } else {
            $volume = Craft::$app->getVolumes()->getVolumeByUid($policy['volumeUid']);

            if (!$volume) {
                throw new RuntimeException('Destination volume is unavailable.');
            }

            [$subpath, $folder] = AssetsHelper::resolveSubpath($volume, $policy['subpath'], $owner);
            $folder ??= Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($subpath, $volume, false);
        }

        if (!$folder) {
            throw new RuntimeException('Destination folder is unavailable.');
        }

        $volume = $folder->getVolume();

        if ($actor && !$actor->can("saveAssets:{$volume->uid}")) {
            throw new RuntimeException('The current actor cannot save Assets to the trusted destination volume.');
        }

        $restrictionFolder = $folder;

        if ($policy['kind'] === 'field' && $policy['restrictLocation'] && $policy['allowSubfolders']) {
            $source = (string)$policy['volumeSource'];
            $parts = explode(':', $source, 2);
            $volume = count($parts) === 2 ? Craft::$app->getVolumes()->getVolumeByUid($parts[1]) : null;

            if (!$volume) {
                throw new RuntimeException('Restricted Asset volume is unavailable.');
            }

            [$basePath, $restrictionFolder] = AssetsHelper::resolveSubpath(
                $volume,
                $policy['restrictedBaseSubpath'] ?? '',
                $owner,
            );
            $restrictionFolder ??= Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($basePath, $volume, false);
        }

        $mustEnforceRestricted = (bool)$policy['restrictLocation'] && (
            $asset->volumeId !== $restrictionFolder->volumeId
            || (!$policy['allowSubfolders'] && $asset->folderId !== $restrictionFolder->id)
            || ($policy['allowSubfolders'] && !str_starts_with($asset->folderPath, $restrictionFolder->path))
        );

        if (!$isTemporary && !$mustEnforceRestricted) {
            return;
        }

        if (!$isTemporary && $actor && !Craft::$app->getElements()->canSave($asset, $actor)) {
            throw new RuntimeException('The current actor cannot move this Asset from its source volume.');
        }

        $asset->avoidFilenameConflicts = true;
        $moved = $this->moveAssetHandler
            ? ($this->moveAssetHandler)($asset, $folder)
            : Craft::$app->getAssets()->moveAsset($asset, $folder);

        if (!$moved) {
            throw new RuntimeException('Craft could not move the Asset.');
        }
    }

    private function _assertActorCanSaveToSource(string $source): void
    {
        [$kind, $uid] = array_pad(explode(':', $source, 2), 2, null);

        if ($kind !== 'volume' || !$uid) {
            throw new RuntimeException('Trusted Asset destination volume is invalid.');
        }

        $volume = Craft::$app->getVolumes()->getVolumeByUid($uid);

        if (!$volume) {
            throw new RuntimeException('Trusted Asset destination volume is unavailable.');
        }

        $actor = Craft::$app->getUser()->getIdentity();

        if ($actor && !$actor->can("saveAssets:{$volume->uid}")) {
            throw new RuntimeException('The current actor cannot save Assets to the trusted destination volume.');
        }
    }

    private function _canRetainLocation(Asset $asset, array $policy, ElementInterface $owner): bool
    {
        if (!$policy['restrictLocation']) {
            return true;
        }

        [$kind, $uid] = array_pad(explode(':', (string)$policy['volumeSource'], 2), 2, null);
        $volume = $kind === 'volume' && $uid ? Craft::$app->getVolumes()->getVolumeByUid($uid) : null;

        if (!$volume || $asset->volumeId !== $volume->id) {
            return false;
        }

        // This only resolves/looks up the path; it never creates folders before
        // authorization. Upload subfolders do not narrow an allowed base tree.
        [, $folder] = AssetsHelper::resolveSubpath(
            $volume,
            $policy['allowSubfolders'] ? $policy['restrictedBaseSubpath'] : $policy['subpath'],
            $owner,
        );

        return $folder && ($policy['allowSubfolders']
            ? str_starts_with($asset->folderPath, $folder->path)
            : $asset->folderId === $folder->id);
    }

    private function _isLivePreview(): bool
    {
        $request = Craft::$app->getRequest();

        return method_exists($request, 'getIsLivePreview') && $request->getIsLivePreview();
    }

    private function _loadCurrentSnapshot(AssetUploadBatch $batch): array
    {
        $owner = Craft::$app->getElements()->getElementById(
            (int)$batch->ownerId,
            (string)$batch->ownerType,
            (int)$batch->siteId,
        );

        if (!$owner) {
            throw new RuntimeException("Asset upload batch {$batch->id} owner is unavailable.");
        }

        $field = FieldPlacements::field($owner, (string)$batch->fieldUid, $batch->ownerPlacementUid);

        if (!$field instanceof VizyField) {
            throw new RuntimeException("Asset upload batch {$batch->id} Vizy field is unavailable.");
        }

        $document = $owner->getFieldValue($field->handle);

        if (!$document instanceof VizyDocument) {
            $document = $field->normalizeValue($document, $owner);
        }

        return [$owner, $document];
    }

    private function _flush(array $keys): void
    {
        if ($keys === [] || $this->flushing) {
            return;
        }

        $this->flushing = true;
        $failed = [];
        $error = null;
        // The destination preflight, finalization and each site's registration share lookups.
        $ownsLookups = $this->lookups === null;
        $this->lookups ??= [];

        try {
            $preflightErrors = $this->_registrationDestinationConflicts($keys);

            foreach ($keys as $key) {
                $registration = $this->registrations[$key] ?? null;
                unset($this->registrations[$key]);

                if (!$registration) {
                    continue;
                }

                try {
                    $result = $this->_finalizeSnapshot($registration['document'], $preflightErrors[$key] ?? [], $registration['sourceDraft'] ?? null);
                } catch (Throwable $exception) {
                    // A deleted owner's content may no longer resolve, and there's nothing
                    // left to finalize for it.
                    if (!$this->_ownerExists($registration['owner'])) {
                        unset($this->results[$key]);

                        continue;
                    }

                    // Finish the other registrations before reporting the first failure.
                    $error ??= $exception;

                    continue;
                }

                $this->results[$key] = $result;

                if ($result['status'] === 'failed') {
                    $failed[] = $result;
                }
            }
        } finally {
            $this->flushing = false;

            if ($ownsLookups) {
                $this->lookups = null;
            }
        }

        if ($error) {
            throw $error;
        }

        if ($failed !== [] && Craft::$app->getRequest()->getIsConsoleRequest()) {
            throw new AssetFinalizationException($failed);
        }
    }

    private function _registrationDestinationConflicts(array $keys): array
    {
        $claims = [];

        foreach ($keys as $key) {
            $registration = $this->registrations[$key] ?? null;

            if (!$registration) {
                continue;
            }

            if ($registration['owner']->getIsDraft() || $registration['owner']->getIsRevision()) {
                // Derivatives never move Assets. In a publish transaction Craft
                // may save the source draft beside the canonical owner; only
                // finalizable canonical registrations can claim a destination.
                continue;
            }

            try {
                $work = $this->_discoverWork($registration['document']);
            } catch (Throwable) {
                // Finalizing the registration reports it, or skips a deleted owner.
                continue;
            }

            foreach ($work as $item) {
                if (($item['policy']['kind'] ?? null) !== 'field') {
                    continue;
                }

                $field = Craft::$app->getFields()->getFieldByUid($item['policy']['fieldUid']);

                if (!$field instanceof Assets) {
                    continue;
                }

                try {
                    $this->_assertActorCanSaveToSource((string)$item['policy']['volumeSource']);
                    $folderId = $field->resolveDynamicPathToFolderId($registration['owner']);
                } catch (Throwable) {
                    // Normal per-batch execution persists destination/permission
                    // failures. Cross-registration preflight only detects
                    // conflicts between otherwise resolvable destinations.
                    continue;
                }

                $claims[(int)$item['assetId']][] = [
                    'key' => $key,
                    'destination' => (int)$folderId,
                ];
            }
        }

        $errors = [];

        foreach ($claims as $assetId => $assetClaims) {
            $destinations = array_unique(array_column($assetClaims, 'destination'));

            if (count($destinations) < 2) {
                continue;
            }

            foreach ($assetClaims as $claim) {
                $errors[$claim['key']][] = "Asset {$assetId} has conflicting multisite destination contexts.";
            }
        }

        return $errors;
    }

    /**
     * The draft a canonical owner is being published from, if any. Craft applies a draft by
     * duplicating it over the canonical owner, and publishes an unpublished draft by saving
     * it again without its draft data, so it keeps its ID.
     */
    private function _sourceDraft(ElementInterface $owner): ?array
    {
        if ($owner->getIsDraft() || $owner->getIsRevision() || !$owner->id) {
            return null;
        }

        $draft = $owner->duplicateOf;

        if ($owner->updatingFromDerivative && $draft?->getIsDraft()) {
            return ['ownerId' => (int)$draft->id, 'derivativeKey' => 'draft:' . $draft->draftId];
        }

        if ($owner->firstSave) {
            return ['ownerId' => (int)$owner->id, 'derivativeKey' => null];
        }

        return null;
    }

    private function _registrationKeysForOwner(ElementInterface $owner): array
    {
        $prefix = implode('|', [
            $owner::class,
            (string)$owner->id,
            (string)$owner->siteId,
            $this->_derivativeKey($owner),
        ]) . '|';

        return array_values(array_filter(
            array_keys($this->registrations),
            static fn(string $key): bool => str_starts_with($key, $prefix),
        ));
    }

    private function _scopeKey(ElementInterface $owner, VizyField $field): string
    {
        return implode('|', [
            $owner::class,
            (string)$owner->id,
            (string)$owner->siteId,
            $this->_derivativeKey($owner),
            (string)$field->uid,
            FieldPlacements::uid($owner, $field) ?? $field->handle,
        ]);
    }

    private function _placementCondition(ElementInterface $owner, VizyField $field): array
    {
        $condition = ['ownerPlacementUid' => FieldPlacements::uid($owner, $field)];

        return FieldPlacements::field($owner, $field->uid, null) !== null
            ? ['or', $condition, ['ownerPlacementUid' => null]]
            : $condition;
    }

    private function _derivativeKey(ElementInterface $owner): string
    {
        if ($owner->getIsRevision()) {
            return 'revision:' . (string)$owner->revisionId;
        }

        if ($owner->getIsDraft()) {
            return 'draft:' . (string)$owner->draftId;
        }

        return $this->_isLivePreview() ? 'livePreview' : 'canonical';
    }

    /**
     * Whether the owner's element row still exists. Applying a draft saves the draft and its
     * nested entries, then hard-deletes them, in the same transaction as the publish.
     */
    private function _ownerExists(ElementInterface $owner): bool
    {
        return $owner->id && (new Query())->from(CraftTable::ELEMENTS)->where(['id' => $owner->id])->exists();
    }

    private function _hasActiveTransaction(): bool
    {
        return Craft::$app->getDb()->getTransaction()?->getIsActive() ?? false;
    }

    private function _result(
        string $status,
        ?int $batchId = null,
        int $attempts = 0,
        array $errors = [],
        ?string $deferredReason = null,
    ): array {
        return compact('status', 'batchId', 'attempts', 'errors', 'deferredReason');
    }
}
