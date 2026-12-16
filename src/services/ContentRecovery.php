<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\db\Table as VizyTable;
use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\AnchorDocuments;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\helpers\Matrix as MatrixHelper;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\fields\Matrix;
use craft\services\Elements;

use yii\base\Event;

use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Immutable storage snapshots. Nested values, relations and ownership are copied
 * into the journal, never represented solely by a pointer to live elements.
 */
final class ContentRecovery extends Component
{
    public const AUTOMATIC_RETENTION = 10;

    // Properties
    // =========================================================================

    private bool $_restoring = false;
    private ?WeakMap $_applyingDrafts = null;
    private ?WeakMap $_capturedSaves = null;


    // Public Methods
    // =========================================================================

    public function capture(ElementInterface $owner, VizyField $field, string $reason = 'owner-save', array $includeEmptySiteIds = []): ?int
    {
        if ($this->_restoring || !$owner->id || $owner instanceof \verbb\vizy\elements\Block) {
            return null;
        }

        $snapshot = $this->snapshot($owner, $field, includeEmptySiteIds: $includeEmptySiteIds);

        if ($snapshot['sites'] === []) {
            return null;
        }

        $hash = $this->hash($snapshot);
        $existing = (new Query())->select(['id', 'reason'])->from(VizyTable::CONTENT_RECOVERY)
            ->where(['ownerId' => $owner->id, 'fieldUid' => $field->uid, 'snapshotHash' => $hash])->one();

        if ($existing) {
            // An explicit operation checkpoint must not remain classified as
            // automatic merely because the same state was captured earlier.
            // Automatic retention is allowed to delete only owner-save rows.
            if ($reason !== 'owner-save' && $existing['reason'] === 'owner-save') {
                Craft::$app->getDb()->createCommand()->update(VizyTable::CONTENT_RECOVERY, [
                    'reason' => $reason,
                ], ['id' => $existing['id']])->execute();
            }

            if ($reason === 'owner-save') {
                $this->pruneAutomatic(self::AUTOMATIC_RETENTION, (int)$owner->id);
            }

            return (int)$existing['id'];
        }

        Craft::$app->getDb()->createCommand()->upsert(VizyTable::CONTENT_RECOVERY, [
            'ownerId' => $owner->id,
            'fieldUid' => $field->uid,
            'placementUid' => $snapshot['placementUid'],
            'snapshotHash' => $hash,
            'snapshotJson' => Json::encode($snapshot),
            'reason' => $reason,
            'dateCreated' => gmdate('Y-m-d H:i:s'),
        ], false)->execute();
        $id = (int)(new Query())->select('id')->from(VizyTable::CONTENT_RECOVERY)
            ->where(['ownerId' => $owner->id, 'fieldUid' => $field->uid, 'snapshotHash' => $hash])->scalar();

        if ($reason === 'owner-save') {
            $this->pruneAutomatic(self::AUTOMATIC_RETENTION, (int)$owner->id);
        }

        return $id;
    }

    /**
     * Capture once per owner save, before its first site is written. That snapshot holds
     * every site's prior content, and a capture on each propagated site save would only
     * add a half-written mix. When Craft propagates without saving the source element,
     * as `Elements::propagateElement()` does, the first propagated site save captures.
     */
    public function captureSave(ElementInterface $element, VizyField $field): void
    {
        $this->_capturedSaves ??= new WeakMap();
        $source = $element->propagating ? $element->propagatingFrom : $element;
        $key = FieldPlacements::uid($element, $field) ?? $field->uid;

        if ($element->propagating && $source && isset($this->_capturedSaves[$source][$key])) {
            return;
        }

        $this->capture($element, $field);

        if ($source) {
            $captured = $this->_capturedSaves[$source] ?? [];
            $captured[$key] = true;
            $this->_capturedSaves[$source] = $captured;
        }
    }

    /** Craft has written every site of this save, so the next one captures again. */
    public function endSave(ElementInterface $element, VizyField $field): void
    {
        if ($this->_capturedSaves === null || !isset($this->_capturedSaves[$element])) {
            return;
        }

        $captured = $this->_capturedSaves[$element];
        unset($captured[FieldPlacements::uid($element, $field) ?? $field->uid]);

        if ($captured === []) {
            unset($this->_capturedSaves[$element]);
        } else {
            $this->_capturedSaves[$element] = $captured;
        }
    }

    public function captureUpgrade(array $fieldUids): void
    {
        $seen = [];

        // Only elements on a field layout that places an upgraded field can own its content. Find
        // them by layout first, so the cost follows the owners rather than every element installed.
        $layoutIds = [];
        $placementUids = [];

        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            foreach ($layout->getCustomFieldElements() as $placement) {
                if ($layout->id && in_array($placement->getFieldUid(), $fieldUids, true)) {
                    $layoutIds[] = (int)$layout->id;
                    $placementUids[] = $placement->uid;
                }
            }
        }

        // Craft's entry type merge soft-deletes the merged type's layout but leaves its entries'
        // stored `fieldLayoutId` pointing at it, so check soft-deleted layouts that placed a field too.
        $deletedLayouts = (new Query())->select(['id', 'config'])->from(Table::FIELDLAYOUTS)
            ->where(['not', ['dateDeleted' => null]])->all();

        foreach ($deletedLayouts as $row) {
            $config = is_string($row['config']) ? Json::decodeIfJson($row['config']) : $row['config'];

            foreach ($config['tabs'] ?? [] as $tab) {
                foreach ($tab['elements'] ?? [] as $element) {
                    if (in_array($element['fieldUid'] ?? null, $fieldUids, true)) {
                        $layoutIds[] = (int)$row['id'];

                        break 2;
                    }
                }
            }
        }

        if ($layoutIds === []) {
            return;
        }

        // The elements table includes drafts, revisions and trashed elements, which the queries below keep.
        $idsByType = [];

        foreach ((new Query())->select(['id', 'type'])->from(Table::ELEMENTS)->where(['fieldLayoutId' => $layoutIds])->orderBy(['id' => SORT_ASC])->all() as $row) {
            $idsByType[$row['type']][(int)$row['id']] = (int)$row['id'];
        }

        // Garbage collection later hard-deletes those layouts, and the foreign key clears the stored
        // `fieldLayoutId`. Any owner holding a value for a current placement is found by its content
        // key too, however its stored layout ID ended up.
        $contentKeys = ['or'];
        $queryBuilder = Craft::$app->getDb()->getQueryBuilder();

        foreach (array_unique(array_filter($placementUids)) as $placementUid) {
            $contentKeys[] = $queryBuilder->jsonExtract('s.content', [$placementUid]) . ' IS NOT NULL';
        }

        if (count($contentKeys) > 1) {
            $rows = (new Query())->select(['e.id', 'e.type'])->distinct()
                ->from(['s' => Table::ELEMENTS_SITES])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[s.elementId]]')
                ->where(['not', ['s.content' => null]])
                ->andWhere($contentKeys)
                ->all();

            foreach ($rows as $row) {
                $idsByType[$row['type']][(int)$row['id']] = (int)$row['id'];
            }
        }

        foreach (Craft::$app->getElements()->getAllElementTypes() as $type) {
            $typeIds = $idsByType[$type] ?? [];
            ksort($typeIds);

            foreach (array_chunk(array_values($typeIds), 100) as $ids) {
                foreach ($type::find()->id($ids)->site('*')->unique(false)->status(null)->drafts(null)
                    ->provisionalDrafts(null)->revisions(null)->trashed(null)->all() as $owner) {
                    foreach ($owner->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                        if (!$field instanceof VizyField || !in_array($field->uid, $fieldUids, true)) {
                            continue;
                        }

                        $key = $owner->id . ':' . FieldPlacements::uid($owner, $field);

                        if (!isset($seen[$key])) {
                            $this->capture($owner, $field, 'before-schema-upgrade');
                            $seen[$key] = true;
                        }
                    }
                }
            }
        }
    }

    /** Reads storage directly, including disabled rows, trash and every locale. */
    public function snapshot(ElementInterface $owner, VizyField $field, bool $lock = false, array $includeEmptySiteIds = []): array
    {
        $placement = FieldPlacements::uid($owner, $field);
        $rootDocumentKey = AnchorDocuments::key($owner, $field);
        $sites = [];
        $version = 1;
        $references = [];
        $fallbackBlocks = [];

        foreach ($this->_rows(Table::ELEMENTS_SITES, ['elementId' => $owner->id], $lock) as $row) {
            $content = $this->_decode($row['content']);

            if ($placement === null) {
                continue;
            }

            if (!array_key_exists($placement, $content)) {
                // A restore can displace an empty placement on any of its target sites.
                if (in_array((int)$row['siteId'], $includeEmptySiteIds, true)) {
                    $sites[] = ['siteId' => (int)$row['siteId']];
                    $version = 2;
                }

                continue;
            }

            $value = $content[$placement];
            $sites[] = ['siteId' => (int)$row['siteId'], 'value' => $value];
            $this->_references($value, $references);

            if ($field->id) {
                $fieldId = (int)$field->id;
                $documentKey = $rootDocumentKey ?? '';
                $fallbackBlocks[$fieldId][$documentKey] ??= [];
                $this->_rootBlockUids($value, $fallbackBlocks[$fieldId][$documentKey]);
            }

            try {
                $document = Vizy::$plugin->getDocuments()->normalizeValue($value, $owner, $field);

                foreach (DocumentWalk::blocks($document) as $block) {
                    $fieldId = $block->document()->field()?->id;

                    if ($fieldId) {
                        $documentKey = $block->document()->anchorDocumentKey() ?? '';
                        $fallbackBlocks[(int)$fieldId][$documentKey][$block->uid()] = true;
                    }
                }
            } catch (Throwable) {
                // The exact source remains in `sites` and explicit anchor UIDs
                // remain usable. Root Block UIDs above are the safe legacy
                // fallback when the document cannot be fully normalized.
            }
        }

        $anchors = [];

        // Explicit anchor UIDs and owner Block UIDs are looked up separately, so each can use
        // its own index. Combined in one OR, the database reads every anchor on the install.
        if ($references !== []) {
            $anchors = (new Query())->from(['a' => VizyTable::MATRIX_ANCHORS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[a.id]] = [[e.id]]')
                ->select('a.id')->where(['e.uid' => array_keys($references)])->column();
        }

        $anchorConditions = ['or'];

        foreach ($fallbackBlocks as $fieldId => $documents) {
            foreach ($documents as $documentKey => $blockUids) {
                if ($blockUids === []) {
                    continue;
                }

                // Block UIDs are local to one placed Vizy document. Include the
                // unclaimed legacy key only as an upgrade fallback; a claimed
                // anchor must match this exact root/Hosted placement path.
                $anchorConditions[] = ['and',
                    ['a.parentOwnerId' => $owner->id],
                    ['a.vizyFieldId' => $fieldId],
                    ['a.documentKey' => array_values(array_unique([$documentKey, '']))],
                    ['a.blockInstanceId' => array_keys($blockUids)],
                ];
            }
        }

        if (count($anchorConditions) > 1) {
            $anchors = [...$anchors, ...(new Query())->from(['a' => VizyTable::MATRIX_ANCHORS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[a.id]] = [[e.id]]')
                ->select('a.id')->where($anchorConditions)->column()];
        }

        $ids = array_values(array_unique(array_map('intval', $anchors)));

        // Follow the real ownership graph, including Matrix inside Matrix and
        // Vizy inside nested entries. UID references alone are not the content.
        do {
            $before = $ids;

            if ($ids !== []) {
                $children = (new Query())->select('elementId')->from(Table::ELEMENTS_OWNERS)->where(['ownerId' => $ids])->column();
                $primary = (new Query())->select('id')->from(Table::ENTRIES)->where(['primaryOwnerId' => $ids])->column();
                $nestedAnchors = (new Query())->select('id')->from(VizyTable::MATRIX_ANCHORS)->where(['parentOwnerId' => $ids])->column();
                $ids = array_values(array_unique([...$ids, ...array_map('intval', [...$children, ...$primary, ...$nestedAnchors])]));
                sort($ids);
            }
        } while ($ids !== $before);

        $tables = [];

        foreach ([Table::ELEMENTS => 'id', Table::ELEMENTS_SITES => 'elementId', Table::ENTRIES => 'id', VizyTable::MATRIX_ANCHORS => 'id', Table::RELATIONS => 'sourceId'] as $table => $column) {
            $tables[$table] = $ids === [] ? [] : $this->_rows($table, [$column => $ids], $lock);
        }

        $tables[Table::ELEMENTS_OWNERS] = $ids === [] ? [] : $this->_rows(Table::ELEMENTS_OWNERS, ['or', ['ownerId' => $ids], ['elementId' => $ids]], $lock);

        foreach ([Table::DRAFTS => 'draftId', Table::REVISIONS => 'revisionId'] as $table => $column) {
            $derivativeIds = array_values(array_filter(array_column($tables[Table::ELEMENTS], $column)));
            $tables[$table] = $derivativeIds === [] ? [] : $this->_rows($table, ['id' => $derivativeIds], $lock);
        }

        $schema = [];

        foreach (array_unique(array_column($tables[Table::ENTRIES], 'typeId')) as $typeId) {
            $type = Craft::$app->getEntries()->getEntryTypeById((int)$typeId);
            $schema[$typeId] = $type ? ['uid' => $type->uid, 'layout' => $type->getFieldLayout()?->getConfig()] : null;
        }

        return [
            'version' => $version, 'ownerId' => (int)$owner->id, 'ownerUid' => $owner->uid,
            'ownerClass' => $owner::class, 'fieldUid' => $field->uid, 'placementUid' => $placement,
            'sites' => $sites, 'references' => array_keys($references), 'tables' => $tables, 'schema' => $schema,
        ];
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', Json::encode($snapshot));
    }

    /** Content comparison includes actual nested values, independently of row IDs. */
    public function contentHash(VizyDocument $document): string
    {
        $canonical = Json::decode(Vizy::$plugin->getDocuments()->serializeValue($document));
        $walk = function(array $nodes, VizyDocument $scope, string $path = 'content') use (&$walk): array {
            foreach ($nodes as $index => &$node) {
                if (($node['type'] ?? null) === 'vizyBlock') {
                    $block = $scope->blockFromNode($node, $path . '.' . $index);
                    $layout = $block->blockType()?->getFieldLayout();

                    foreach ($layout?->getCustomFieldElements() ?? [] as $placement) {
                        $field = $placement->getField();

                        if ($field instanceof Matrix) {
                            $element = $scope->blockElement($block);
                            $value = $block->hasRawFieldValue($placement->uid)
                                ? MatrixHelper::normalizeContent($field, $block->rawFieldValue($placement->uid), $element->getMatrixAnchor() ?? $element)
                                : $element->getFieldValue($field->handle);
                            $node['attrs']['fieldSlots'][$placement->uid] = $this->_comparableRows($field->serializeValue($value, $element));
                        } elseif ($field instanceof VizyField && isset($node['attrs']['fieldSlots'][$placement->uid])) {
                            $nested = Vizy::$plugin->getDocuments()->normalizeValue(
                                $node['attrs']['fieldSlots'][$placement->uid],
                                $scope->blockElement($block),
                                $field,
                            );
                            $nestedArray = $nested->toArray();
                            $nestedArray['content'] = $walk($nestedArray['content'], $nested);
                            $node['attrs']['fieldSlots'][$placement->uid] = $nestedArray;
                        }
                    }

                    unset($node['attrs']['matrixAnchorUid']);
                }

                if (isset($node['content']) && is_array($node['content'])) {
                    $node['content'] = $walk($node['content'], $scope, $path . '.' . $index . '.content');
                }
            }

            return $nodes;
        };
        $canonical['content'] = $walk($canonical['content'], $document);

        return hash('sha256', Json::encode($this->_stable($canonical)));
    }

    public function records(?int $ownerId = null): array
    {
        return (new Query())->select(['id', 'ownerId', 'fieldUid', 'placementUid', 'snapshotHash', 'reason', 'dateCreated'])
            ->from(VizyTable::CONTENT_RECOVERY)->filterWhere(['ownerId' => $ownerId])->orderBy(['id' => SORT_DESC])->all();
    }

    /**
     * Keep a bounded edit history per owner and field. Operation checkpoints
     * use distinct reasons and are deliberately never removed here.
     */
    public function pruneAutomatic(int $keep = self::AUTOMATIC_RETENTION, ?int $ownerId = null): int
    {
        if ($keep < 0) {
            throw new \InvalidArgumentException('Recovery retention cannot be negative.');
        }

        $counts = [];
        $deleted = 0;
        $beforeId = null;

        do {
            $query = (new Query())->select(['id', 'ownerId', 'fieldUid', 'placementUid'])
                ->from(VizyTable::CONTENT_RECOVERY)
                ->where(['reason' => 'owner-save'])
                ->andFilterWhere(['ownerId' => $ownerId]);

            if ($beforeId !== null) {
                $query->andWhere(['<', 'id', $beforeId]);
            }

            $rows = $query->orderBy(['id' => SORT_DESC])->limit(500)->all();
            $deleteIds = [];

            foreach ($rows as $row) {
                $beforeId = (int)$row['id'];
                $key = $row['ownerId'] . ':' . $row['fieldUid'] . ':' . ($row['placementUid'] ?? '');
                $counts[$key] = ($counts[$key] ?? 0) + 1;

                if ($counts[$key] > $keep) {
                    $deleteIds[] = (int)$row['id'];
                }
            }

            if ($deleteIds !== []) {
                $deleted += Craft::$app->getDb()->createCommand()
                    ->delete(VizyTable::CONTENT_RECOVERY, ['id' => $deleteIds])
                    ->execute();
            }
        } while (count($rows) === 500);

        return $deleted;
    }

    /**
     * Remove automatic save records whose owner no longer exists. Restoring needs the owner,
     * and Craft can't bring back an element it has hard-deleted, so these can never be
     * restored. Operation checkpoints, including deletion records, are always kept.
     */
    public function pruneOrphaned(): int
    {
        $deleted = 0;
        $afterId = 0;

        // Batched by ID, so a large backlog never holds many rows or locks at once.
        do {
            $ids = (new Query())->select('r.id')
                ->from(['r' => VizyTable::CONTENT_RECOVERY])
                ->leftJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[r.ownerId]]')
                ->where(['r.reason' => 'owner-save', 'e.id' => null])
                ->andWhere(['>', 'r.id', $afterId])
                ->orderBy(['r.id' => SORT_ASC])
                ->limit(500)
                ->column();

            if ($ids !== []) {
                $afterId = (int)end($ids);
                $deleted += Craft::$app->getDb()->createCommand()
                    ->delete(VizyTable::CONTENT_RECOVERY, ['id' => $ids])
                    ->execute();
            }
        } while (count($ids) === 500);

        return $deleted;
    }

    /**
     * Craft passes the same draft object to these events and to the delete that follows.
     * Keyed by that object, a failed apply, which fires no after event, can't affect a
     * later delete of the same draft loaded again.
     */
    public function handleBeforeApplyDraft(DraftEvent $event): void
    {
        if ($event->draft) {
            $this->_applyingDrafts ??= new WeakMap();
            $this->_applyingDrafts[$event->draft] = true;
        }
    }

    public function handleAfterApplyDraft(DraftEvent $event): void
    {
        if ($event->draft && $this->_applyingDrafts !== null) {
            unset($this->_applyingDrafts[$event->draft]);
        }
    }

    /**
     * Whether Craft is deleting this owner as its own cleanup: a draft it has just applied,
     * whose content now lives in the canonical owner, or a revision pruned past
     * `maxRevisions`. Once hard-deleted, neither can be restored. Drafts an author
     * discards and owners an author deletes don't qualify.
     */
    public function isDerivativeCleanup(ElementInterface $owner): bool
    {
        if (!$owner->hardDelete) {
            return false;
        }

        if ($owner->getIsRevision()) {
            return true;
        }

        return $owner->getIsDraft() && isset($this->_applyingDrafts[$owner]);
    }

    /** Once Craft's cleanup has deleted the owner, its automatic save records can't be restored. */
    public function handleDerivativeDeleted(Event $event): void
    {
        $owner = $event->sender;
        $owner->off(Element::EVENT_AFTER_DELETE, [$this, __FUNCTION__]);

        Craft::$app->getDb()->createCommand()->delete(VizyTable::CONTENT_RECOVERY, [
            'ownerId' => $owner->id,
            'reason' => 'owner-save',
        ])->execute();
    }

    /** Restore only this field and its captured nested graph, in one transaction. */
    public function restore(int $id): void
    {
        $record = (new Query())->from(VizyTable::CONTENT_RECOVERY)->where(['id' => $id])->one();

        if (!$record) {
            throw new RuntimeException("Unknown Vizy recovery record {$id}.");
        }

        $snapshot = Json::decode($record['snapshotJson']);

        if (!in_array($snapshot['version'] ?? null, [1, 2], true) || !hash_equals($record['snapshotHash'], $this->hash($snapshot))) {
            throw new RuntimeException('The recovery record is corrupt or uses an unsupported format.');
        }

        $owner = Craft::$app->getElements()->getElementById($snapshot['ownerId'], $snapshot['ownerClass'], $snapshot['sites'][0]['siteId']);
        $field = $owner ? FieldPlacements::field($owner, $snapshot['fieldUid'], $snapshot['placementUid']) : null;

        if (!$owner || $owner->uid !== $snapshot['ownerUid'] || !$field instanceof VizyField) {
            throw new RuntimeException('Restore the original owner and Vizy field placement before restoring its content.');
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $this->_rows(Table::ELEMENTS, ['id' => $owner->id], true);
            $this->snapshot($owner, $field, true);
            // Keep the state being replaced, so restoration itself is reversible.
            $this->capture($owner, $field, 'before-restore', array_column($snapshot['sites'], 'siteId'));
            $this->_restoring = true;
            $tables = $snapshot['tables'];
            $ids = array_column($tables[Table::ELEMENTS], 'id');
            $this->_assertRestorable($snapshot, $ids);
            // Elements and their draft/revision metadata reference each other.
            // Recreate every element identity first with those links detached,
            // then restore the metadata and reconnect the captured graph.
            $elementLinks = [];

            foreach ($tables[Table::ELEMENTS] as $row) {
                $elementLinks[$row['id']] = array_intersect_key($row, array_flip([
                    'canonicalId',
                    'draftId',
                    'revisionId',
                    // MySQL may refresh this column on the reconnect update;
                    // restoration must retain the captured timestamp exactly.
                    'dateUpdated',
                ]));

                foreach (['canonicalId', 'draftId', 'revisionId'] as $column) {
                    if (array_key_exists($column, $row)) {
                        $row[$column] = null;
                    }
                }

                $this->_restoreRow(Table::ELEMENTS, $row);
            }

            foreach ([Table::DRAFTS, Table::REVISIONS] as $table) {
                foreach ($tables[$table] as $row) {
                    $this->_restoreRow($table, $row);
                }
            }

            foreach ($elementLinks as $elementId => $links) {
                Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS, $links, ['id' => $elementId])->execute();
            }

            foreach ([Table::ENTRIES, VizyTable::MATRIX_ANCHORS, Table::ELEMENTS_SITES] as $table) {
                foreach ($tables[$table] as $row) {
                    $this->_restoreRow($table, $row);
                }
            }

            // Restored rows bypass element events, so Matrix anchor reference checks must search again.
            Vizy::$plugin->getAnchors()->resetReferenceIndex();
            Vizy::$plugin->getAnchors()->markReferenceElementsWritten(array_column($tables[Table::ELEMENTS_SITES], 'elementId'));

            // Replace only edges belonging to the captured graph. Newer rows
            // remain available in the before-restore journal, never globally purged.
            Craft::$app->getDb()->createCommand()->delete(Table::RELATIONS, ['sourceId' => $ids])->execute();
            Craft::$app->getDb()->createCommand()->delete(Table::ELEMENTS_OWNERS, ['or', ['ownerId' => $ids], ['elementId' => $ids]])->execute();

            foreach ([Table::ELEMENTS_OWNERS, Table::RELATIONS] as $table) {
                foreach ($tables[$table] as $row) {
                    Craft::$app->getDb()->createCommand()->insert($table, $row)->execute();
                }
            }

            // Read back every captured row before changing the active document.
            foreach ($tables as $table => $rows) {
                foreach ($rows as $row) {
                    $key = isset($row['id']) ? ['id' => $row['id']] : ['elementId' => $row['elementId'], 'ownerId' => $row['ownerId']];

                    // Recovery records are durable across additive schema
                    // migrations. Verify every captured value without making a
                    // historical snapshot invent columns that did not exist.
                    if ((new Query())->select(array_keys($row))->from($table)->where($key)->one() != $row) {
                        throw new RuntimeException("Recovery verification failed for {$table}.");
                    }
                }
            }

            foreach ($snapshot['sites'] as $site) {
                $where = ['elementId' => $owner->id, 'siteId' => $site['siteId']];
                $raw = (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where($where)->scalar();

                if ($raw === false) {
                    throw new RuntimeException('A recovery site is missing. Restore the owner locale first.');
                }

                $content = $this->_decode($raw);
                $placement = $snapshot['placementUid'];
                $present = array_key_exists('value', $site);

                if ($present) {
                    $content[$placement] = $site['value'];
                } else {
                    unset($content[$placement]);
                }

                Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $content ?: null], $where)->execute();
                Vizy::$plugin->getAnchors()->markReferenceElementsWritten([$owner->id]);
                $stored = $this->_decode((new Query())->select('content')->from(Table::ELEMENTS_SITES)->where($where)->scalar());

                if (array_key_exists($placement, $stored) !== $present || ($stored[$placement] ?? null) !== ($site['value'] ?? null)) {
                    throw new RuntimeException('The restored document did not match its recovery record.');
                }
            }

            if ($field->searchable && !ElementHelper::isRevision($owner)) {
                $elements = Craft::$app->getElements();

                foreach ($snapshot['sites'] as $site) {
                    $restored = $elements->getElementById($owner->id, $owner::class, $site['siteId']);

                    if ($restored) {
                        $event = new ElementEvent(['element' => $restored]);
                        $elements->trigger(Elements::EVENT_BEFORE_UPDATE_SEARCH_INDEX, $event);

                        if ($event->isValid) {
                            Craft::$app->getSearch()->indexElementAttributes($restored, [$field->handle]);
                        }
                    }
                }
            }

            $transaction->commit();
        } catch (Throwable $exception) {
            $transaction->rollBack();

            throw $exception;
        } finally {
            $this->_restoring = false;
        }

        Vizy::$plugin->getContentBaselines()->clear();
        Craft::$app->getElements()->invalidateCachesForElement($owner);
    }


    // Private Methods
    // =========================================================================

    private function _stable(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->_stable(...), $value);
    }

    private function _restoreRow(string $table, array $values): void
    {
        foreach (Craft::$app->getDb()->getTableSchema($table)->columns as $column) {
            if ($column->type === 'json' && is_string($values[$column->name] ?? null)) {
                $values[$column->name] = Json::decode($values[$column->name]);
            }
        }

        $rowId = $values['id'] ?? null;

        if ($rowId === null) {
            throw new RuntimeException("Recovery row for {$table} has no primary identity.");
        }

        // Yii infers PostgreSQL UPSERT targets by combining every unique key.
        // On elements_sites that produces the invalid (id, elementId, siteId)
        // conflict target, so restore by captured primary identity explicitly.
        if ((new Query())->from($table)->where(['id' => $rowId])->exists()) {
            $updates = $values;
            unset($updates['id']);
            Craft::$app->getDb()->createCommand()->update($table, $updates, ['id' => $rowId])->execute();
        } else {
            Craft::$app->getDb()->createCommand()->insert($table, $values)->execute();
        }
    }

    private function _comparableRows(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $rows = $value !== [];

        foreach ($value as $item) {
            if (!is_array($item) || !isset($item['type'], $item['fields'])) {
                $rows = false;

                break;
            }
        }

        return array_map($this->_comparableRows(...), $rows ? array_values($value) : $value);
    }

    private function _assertRestorable(array $snapshot, array $ids): void
    {
        foreach ($snapshot['schema'] ?? [] as $typeId => $expected) {
            $type = Craft::$app->getEntries()->getEntryTypeById((int)$typeId);
            $actual = $type ? ['uid' => $type->uid, 'layout' => $type->getFieldLayout()?->getConfig()] : null;

            if (!$actual || $actual !== $expected) {
                throw new RuntimeException('A nested entry type or field layout has changed. Restore its schema before restoring this content.');
            }
        }

        foreach ($snapshot['references'] as $uid) {
            if (!in_array($uid, array_column($snapshot['tables'][Table::ELEMENTS], 'uid'), true)) {
                throw new RuntimeException("Recovery record does not contain the referenced Matrix content {$uid}. Choose an earlier complete record.");
            }
        }

        foreach ($snapshot['tables'][Table::ELEMENTS] as $row) {
            $current = (new Query())->from(Table::ELEMENTS)->where(['id' => $row['id']])->one();

            if ($current && $current['uid'] !== $row['uid']) {
                throw new RuntimeException('An element identity has been reused; recovery refused to overwrite it.');
            }
        }

        $outside = (new Query())->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $ids])->andWhere(['not', ['ownerId' => $ids]])->exists();

        if ($outside) {
            throw new RuntimeException('Nested content is shared with another owner; resolve its ownership before restoring.');
        }

        $anchors = [];

        foreach ($snapshot['tables'][VizyTable::MATRIX_ANCHORS] as $row) {
            $element = array_values(array_filter($snapshot['tables'][Table::ELEMENTS], static fn(array $e): bool => $e['id'] == $row['id']))[0];
            $anchors[] = new \verbb\vizy\elements\MatrixAnchor(['id' => $row['id'], 'uid' => $element['uid'], 'parentOwnerId' => $row['parentOwnerId']]);
        }

        if (Vizy::$plugin->getAnchors()->getExternallyReferencedAnchors($anchors) !== []) {
            throw new RuntimeException('An anchor is referenced by another owner; resolve its ownership before restoring.');
        }

        // A removed field, site, type or relation target must cause an atomic
        // failure, not a partial restoration that silently drops those values.
        foreach ($snapshot['tables'][Table::RELATIONS] as $row) {
            if (!in_array($row['targetId'], $ids) && !(new Query())->from(Table::ELEMENTS)->where(['id' => $row['targetId']])->exists()) {
                throw new RuntimeException('A related element is missing. Restore that element before restoring this content.');
            }
        }
    }

    private function _rows(string $table, array $where, bool $lock = false): array
    {
        $schema = Craft::$app->getDb()->getTableSchema($table);
        $query = (new Query())->from($table)->where($where)->orderBy(array_fill_keys($schema->primaryKey, SORT_ASC));
        $command = $query->createCommand();

        return $lock ? Craft::$app->getDb()->createCommand($command->getRawSql() . ' FOR UPDATE')->queryAll() : $command->queryAll();
    }

    private function _decode(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $decoded = is_string($value) ? Json::decode($value) : $value;

        if (!is_array($decoded)) {
            throw new RuntimeException('Stored owner content could not be decoded. No content has been replaced.');
        }

        return $decoded;
    }

    private function _references(mixed $value, array &$references): void
    {
        if (is_string($value) && (str_starts_with(ltrim($value), '[') || str_starts_with(ltrim($value), '{'))) {
            try {
                $value = Json::decode($value);
            } catch (\yii\base\InvalidArgumentException) {
                // Keep the exact malformed source in sites. The migration
                // parser reports the error; capturing it must still succeed.
                return;
            }
        }

        if (!is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            if ($key === 'matrixAnchorUid' && is_string($child) && $child !== '') {
                $references[$child] = true;
            }

            if (is_array($child)) {
                $this->_references($child, $references);
            }
        }
    }

    /** Root TipTap Blocks only; Hosted fieldSlots require schema-aware traversal. */
    private function _rootBlockUids(mixed $value, array &$blockUids): void
    {
        if (is_string($value) && (str_starts_with(ltrim($value), '[') || str_starts_with(ltrim($value), '{'))) {
            try {
                $value = Json::decode($value);
            } catch (\yii\base\InvalidArgumentException) {
                return;
            }
        }

        if (!is_array($value)) {
            return;
        }

        if (($value['type'] ?? null) === 'vizyBlock') {
            $uid = $value['attrs']['blockUid'] ?? $value['attrs']['id'] ?? null;

            if (is_string($uid) && $uid !== '') {
                $blockUids[$uid] = true;
            }

            return;
        }

        foreach ($value['content'] ?? $value as $child) {
            if (is_array($child)) {
                $this->_rootBlockUids($child, $blockUids);
            }
        }
    }
}
