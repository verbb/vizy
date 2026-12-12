<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\AnchorDocuments;
use verbb\vizy\helpers\FieldPlacements;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Connection;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Json;

use Throwable;

/**
 * Loads immutable persisted owner content for preserve-existing decisions.
 */
final class ContentBaselines extends Component
{
    // Properties
    // =========================================================================

    private array $documents = [];
    private array $draftOwned = [];
    private array $sourceRows = [];
    private bool $clearScheduled = false;


    // Public Methods
    // =========================================================================

    public function clear(): void
    {
        $this->documents = [];
        $this->draftOwned = [];
        $this->sourceRows = [];
    }

    /**
     * Clears once the outermost transaction commits, so content a rolled-back
     * outer transaction never kept isn't trusted later in the request.
     */
    public function clearAfterCommit(): void
    {
        $db = Craft::$app->getDb();

        if (!$db->getTransaction()?->getIsActive()) {
            $this->clear();

            return;
        }

        if ($this->clearScheduled) {
            return;
        }

        $this->clearScheduled = true;
        $commit = $rollback = null;
        $cleanup = function() use ($db, &$commit, &$rollback): void {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $commit);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
            $this->clearScheduled = false;
        };
        $commit = function() use ($cleanup): void {
            $cleanup();
            $this->clear();
        };
        $rollback = function() use ($cleanup): void {
            $cleanup();
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $commit);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
    }

    public function trust(ElementInterface $owner, VizyField $field, VizyDocument $document): void
    {
        if ($key = $this->_key($owner, $field)) {
            $this->documents[$key] = $document;
        }
    }

    public function forget(ElementInterface $owner, VizyField $field): void
    {
        if ($key = $this->_key($owner, $field)) {
            unset($this->documents[$key]);
        }
    }

    /**
     * Whether an element holds author-controlled draft content: a draft, or an
     * element Craft saved on a draft's behalf, such as a Matrix entry it added.
     */
    public function isDraftContent(ElementInterface $element): bool
    {
        return $element->getIsDraft() || $this->_isDraftOwned($element);
    }

    /**
     * Whether Drafts::removeDraftData() is publishing an element in place, or the
     * owner it's validated with. Craft validates an unpublished draft and its
     * Matrix entries at essentials only, then makes their rows canonical.
     */
    public function isPublishingInPlace(ElementInterface $element): bool
    {
        $seen = [];

        while (true) {
            if ($element->firstSave && $element->id && !$element->duplicateOf && !$element->propagating && !$element->getIsDraft()) {
                // Craft also publishes a card-view entry in place when its owner
                // is saved, and under a draft owner it stays draft content.
                return !$this->isDraftContent($element);
            }

            if (!$element instanceof NestedElementInterface) {
                return false;
            }

            try {
                $owner = $element->getOwner();
            } catch (Throwable) {
                return false;
            }

            if (!$owner || isset($seen[spl_object_id($owner)])) {
                return false;
            }

            $seen[spl_object_id($owner)] = true;
            $element = $owner;
        }
    }

    /**
     * The creator of the draft an element's content comes from: the draft
     * itself, the draft a duplicate was copied from, the draft a nested element
     * belongs to, or an unpublished draft being published in place.
     */
    public function draftCreatorId(ElementInterface $element): ?int
    {
        $seen = [];

        while (!isset($seen[spl_object_id($element)])) {
            $seen[spl_object_id($element)] = true;

            if ($element->getIsDraft()) {
                $creatorId = $element->getBehavior('draft')?->creatorId;

                return $creatorId ? (int)$creatorId : null;
            }

            if ($element->duplicateOf) {
                $element = $element->duplicateOf;

                continue;
            }

            if ($element->firstSave && $element->id) {
                // removeDraftData() has already detached the draft behavior, but
                // the draft row stays until the element is saved.
                $creatorId = (new Query())
                    ->select(['d.creatorId'])
                    ->from(['e' => Table::ELEMENTS])
                    ->innerJoin(['d' => Table::DRAFTS], '[[d.id]] = [[e.draftId]]')
                    ->where(['e.id' => $element->id])
                    ->scalar();

                return $creatorId ? (int)$creatorId : null;
            }

            try {
                $owner = match (true) {
                    $element instanceof MatrixAnchor => $element->getParentOwner(),
                    $element instanceof NestedElementInterface => $element->getOwner(),
                    default => null,
                };
            } catch (Throwable) {
                return null;
            }

            if (!$owner) {
                return null;
            }

            $element = $owner;
        }

        return null;
    }

    public function document(ElementInterface $owner, VizyField $field): ?VizyDocument
    {
        $embedded = \verbb\vizy\helpers\EmbeddedOwners::scope($owner);

        if ($embedded) {
            $root = $this->_persistedBaselineOwner($embedded['owner']);

            if (!$root) {
                return null;
            }

            $content = (new Query())->select('content')->from('{{%elements_sites}}')
                ->where(['elementId' => $root->id, 'siteId' => $root->siteId])->scalar();
            $placement = FieldPlacements::uid($owner, $field);
            $raw = $content && $placement
                ? \verbb\vizy\helpers\EmbeddedOwners::storedValue($content, $embedded['path'], $placement, $field->handle)
                : null;

            return $raw === null ? null : \verbb\vizy\Vizy::$plugin->getDocuments()->normalizeValue($raw, $owner, $field);
        }

        $key = $this->_key($owner, $field);

        if ($key === null) {
            return null;
        }

        if (array_key_exists($key, $this->documents)) {
            return $this->documents[$key];
        }

        // Each Vizy Matrix row in a draft may reuse anything already published in its field, which includes
        // the saved row it was copied from or re-posted under.
        if ($this->_isDraftRow($owner)) {
            return $this->_unmappedRowDocument($owner, $field, $key);
        }

        $baselineOwner = $this->_persistedBaselineOwner($owner);

        if (!$baselineOwner) {
            return $this->_unmappedRowDocument($owner, $field, $key);
        }

        $ownerId = $baselineOwner->id;
        $siteId = $baselineOwner->siteId;

        if (!$ownerId || !$siteId || !$field->uid) {
            return null;
        }

        $placementUid = FieldPlacements::uid($owner, $field);

        if ($placementUid === null) {
            return $this->documents[$key] = null;
        }

        $content = (new Query())
            ->select(['content'])
            ->from('{{%elements_sites}}')
            ->where(['elementId' => $ownerId, 'siteId' => $siteId])
            ->scalar();

        if ($content === false || $content === null) {
            return $this->documents[$key] = null;
        }

        try {
            $content = is_string($content) ? Json::decode($content) : $content;

            if (!is_array($content) || !array_key_exists($placementUid, $content)) {
                return $this->documents[$key] = null;
            }

            // Persisted DB state, not a posted hidden value, is the sole trust
            // source for preserving disabled or removed capabilities.
            return $this->documents[$key] = \verbb\vizy\Vizy::$plugin
                ->getDocuments()
                ->normalizeValue($content[$placementUid], $owner, $field);
        } catch (Throwable) {
            return $this->documents[$key] = null;
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Draft rows are author-controlled snapshots, so only their canonical can
     * grandfather capabilities. Revisions remain trusted persisted snapshots.
     */
    private function _persistedBaselineOwner(ElementInterface $owner): ?ElementInterface
    {
        // Craft assigns a revision ID and element ID before serializing its
        // content. That new row has no snapshot yet; use the persisted source
        // being copied so automatic revisions preserve historical references.
        if ($owner->getIsRevision() && $owner->duplicateOf instanceof ElementInterface) {
            return $this->_persistedBaselineOwner($owner->duplicateOf);
        }

        if ($owner->getIsDraft()) {
            $canonicalId = $owner->getCanonicalId();

            if (!$canonicalId || $canonicalId === $owner->id) {
                return null;
            }

            $canonical = $owner->getCanonical();

            // A nested draft's canonical can itself be draft content, such as a
            // Matrix entry that its owner's draft changed.
            return $canonical->id === $owner->id ? null : $this->_persistedBaselineOwner($canonical);
        }

        // Craft saves the Matrix entries a draft changes or adds as ordinary
        // elements owned by the draft, so their rows are as author-controlled as
        // the draft's own. A changed entry is trusted through its canonical entry,
        // a Vizy Matrix row through the canonical row it was carried over from,
        // and an entry that only exists in the draft has no baseline.
        if ($owner->id && $this->_isDraftOwned($owner)) {
            if ($owner->getIsDerivative()) {
                $canonical = $owner->getCanonical();

                return $canonical->id === $owner->id ? null : $this->_persistedBaselineOwner($canonical);
            }

            // Rows nested in another copied row aren't trusted through their source, so they're checked as new.
            $source = $owner instanceof Entry ? Vizy::$plugin->getAnchors()->getSourceRow($owner, $this->_rowAnchor($owner), false) : null;

            // A draft duplicated from another draft carries its rows over from
            // that draft, so a source row is trusted only as far as its owner is.
            return $source ? $this->_persistedBaselineOwner($source) : null;
        }

        // A new duplicate is trusted only as far as its source is, so a draft
        // duplicated into a new element still resolves to the draft's canonical.
        if ((!$owner->id || !$owner->siteId) && $owner->duplicateOf instanceof ElementInterface) {
            return $this->_persistedBaselineOwner($owner->duplicateOf);
        }

        // Drafts::removeDraftData() publishes an unpublished draft in place, so
        // its persisted row is still the unvalidated draft content, as are the
        // rows of the Matrix entries validated with it.
        if (($owner->firstSave && !$owner->duplicateOf) || $this->isPublishingInPlace($owner)) {
            return null;
        }

        return $owner->id && $owner->siteId ? $owner : null;
    }

    /**
     * Walks the ownership chain of a nested element (a Matrix entry, or a Vizy
     * Matrix row through its anchor) looking for a draft.
     */
    private function _isDraftOwned(ElementInterface $element): bool
    {
        // Every nested element's baseline lookup asks this, and each step can
        // load an owner, so the answer is kept per element and site until clear().
        $key = $element->id && $element->siteId ? "{$element->id}:{$element->siteId}" : null;

        if ($key !== null && array_key_exists($key, $this->draftOwned)) {
            return $this->draftOwned[$key];
        }

        $saving = false;
        $draftOwned = $this->_walkDraftOwners($element, $saving);

        // An owner mid-save can be an unpublished draft that removeDraftData()
        // has made look canonical, which a rollback would undo, so that answer
        // isn't kept.
        if ($key !== null && !$saving) {
            $this->draftOwned[$key] = $draftOwned;
        }

        return $draftOwned;
    }

    private function _walkDraftOwners(ElementInterface $element, bool &$saving): bool
    {
        $seen = [];
        $saving = $element->firstSave;

        while (true) {
            try {
                $owner = match (true) {
                    $element instanceof MatrixAnchor => $element->getParentOwner(),
                    $element instanceof NestedElementInterface => $element->getPrimaryOwner(),
                    default => null,
                };
            } catch (Throwable) {
                // An unresolvable owner keeps the element's own persisted row.
                return false;
            }

            if (!$owner || isset($seen[$owner->id])) {
                return false;
            }

            if ($owner->getIsDraft()) {
                return true;
            }

            $saving = $saving || $owner->firstSave;
            $seen[$owner->id] = true;
            $element = $owner;
        }
    }

    /**
     * A Vizy Matrix row in a draft, whether Vizy copied it from a saved row, the
     * editor re-posted it or it only exists in the draft, is trusted as far as the
     * saved rows of the same field in the block it came from, which only lets it
     * keep content that's already published there.
     */
    private function _isDraftRow(ElementInterface $owner): bool
    {
        return $owner instanceof Entry
            && $owner->id
            && !$owner->getIsDerivative()
            && $this->_rowAnchor($owner) !== null
            && $this->_isDraftOwned($owner);
    }

    private function _unmappedRowDocument(ElementInterface $owner, VizyField $field, string $key): ?VizyDocument
    {
        if (!$owner instanceof Entry || !$owner->id || $owner->getIsDerivative() || !$this->_isDraftOwned($owner)) {
            return null;
        }

        $anchor = $this->_rowAnchor($owner);
        $placementUid = $anchor ? FieldPlacements::uid($owner, $field) : null;

        if (!$anchor || $placementUid === null) {
            return $this->documents[$key] = null;
        }

        // Every row Vizy copied into the draft resolves to the same source rows.
        $sourceKey = "{$anchor->id}:{$owner->fieldId}:{$owner->siteId}:{$placementUid}";

        if (!array_key_exists($sourceKey, $this->sourceRows)) {
            $this->sourceRows[$sourceKey] = $this->_sourceRowsDocument($owner, $anchor, $field, $placementUid);
        }

        $document = $this->sourceRows[$sourceKey];

        try {
            return $this->documents[$key] = $document
                ? \verbb\vizy\Vizy::$plugin->getDocuments()->normalizeValue($document, $owner, $field)
                : null;
        } catch (Throwable) {
            return $this->documents[$key] = null;
        }
    }

    private function _sourceRowsDocument(Entry $owner, MatrixAnchor $anchor, VizyField $field, string $placementUid): ?VizyDocument
    {
        $owners = [];

        foreach (Vizy::$plugin->getAnchors()->getSourceRows($owner, $anchor) as $row) {
            // Rows carried over from another draft are trusted only as far as it is.
            $trusted = $this->_persistedBaselineOwner($row);

            if ($trusted?->id && $trusted->siteId) {
                $owners["{$trusted->id}:{$trusted->siteId}"] = $trusted;
            }
        }

        if (!$owners) {
            return null;
        }

        try {
            $rows = (new Query())
                ->select(['elementId', 'siteId', 'content'])
                ->from('{{%elements_sites}}')
                ->where(['or', ...array_map(static fn(ElementInterface $trusted): array => ['elementId' => $trusted->id, 'siteId' => $trusted->siteId], array_values($owners))])
                ->all();
            $contents = [];

            foreach ($rows as $row) {
                $contents["{$row['elementId']}:{$row['siteId']}"] = $row['content'];
            }

            $merged = null;
            $blockUids = [];

            foreach ($owners as $ownerKey => $trusted) {
                $content = $contents[$ownerKey] ?? null;
                $content = is_string($content) ? Json::decode($content) : $content;

                if (!is_array($content) || !array_key_exists($placementUid, $content)) {
                    continue;
                }

                // Persisted DB state, not a posted hidden value, is the sole trust
                // source for preserving disabled or removed capabilities.
                $document = \verbb\vizy\Vizy::$plugin->getDocuments()->normalizeValue($content[$placementUid], $owner, $field)->toArray();
                $uids = $this->_blockUids($document);

                // Block UIDs are only unique within one document, and a merged
                // document can't hold the same block twice.
                if (array_intersect_key($uids, $blockUids)) {
                    continue;
                }

                $blockUids += $uids;

                if ($merged === null) {
                    $merged = $document;
                } else {
                    // One document, so each node is trusted as often as it's published.
                    $merged['content'] = [...($merged['content'] ?? []), ...($document['content'] ?? [])];
                }
            }

            return $merged === null ? null : \verbb\vizy\Vizy::$plugin->getDocuments()->normalizeValue($merged, $owner, $field);
        } catch (Throwable) {
            return null;
        }
    }

    private function _blockUids(array $node): array
    {
        $uids = [];

        if (($node['type'] ?? null) === 'vizyBlock' && is_string($node['attrs']['blockUid'] ?? null)) {
            $uids[$node['attrs']['blockUid']] = true;
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $uids += $this->_blockUids($value);
            }
        }

        return $uids;
    }

    /**
     * Matrix validation makes a Vizy Matrix row's owner the Block it's validated
     * through, but the row still belongs to its anchor.
     */
    private function _rowAnchor(Entry $row): ?MatrixAnchor
    {
        try {
            $anchor = $row->getPrimaryOwner();
        } catch (Throwable) {
            return null;
        }

        return $anchor instanceof MatrixAnchor ? $anchor : null;
    }

    private function _key(ElementInterface $owner, VizyField $field): ?string
    {
        if (!$field->uid) {
            return null;
        }

        // Hosted Vizy lives in a parent Block's fieldSlots, so its projected
        // Block is deliberately not a persisted element. Give preloaded Hosted
        // baselines a stable key rooted in the durable owner and the full
        // parent-field/block/nested-placement identity instead of attempting an
        // elements_sites lookup with a null or borrowed Matrix anchor ID.
        if ($owner instanceof Block) {
            $documentKey = AnchorDocuments::key($owner, $field);

            if ($documentKey === null) {
                return null;
            }

            $durableOwner = $owner;

            while ($durableOwner instanceof Block) {
                try {
                    $nextOwner = $durableOwner->getOwner();
                } catch (\LogicException) {
                    // Some validation-only Block projections intentionally omit
                    // field or owner context. They cannot address a baseline.
                    return null;
                }

                $durableOwner = $nextOwner;
            }

            $ownerId = $durableOwner->id;
            $siteId = $durableOwner->siteId;

            if ((!$ownerId || !$siteId) && $durableOwner->duplicateOf instanceof ElementInterface) {
                $ownerId = $durableOwner->duplicateOf->id;
                $siteId = $durableOwner->duplicateOf->siteId;
            }

            if (!$ownerId || !$siteId) {
                return null;
            }

            return implode(':', [
                'hosted',
                $durableOwner::class,
                $ownerId,
                $siteId,
                $documentKey,
            ]);
        }

        $ownerId = $owner->id;
        $siteId = $owner->siteId;

        // Craft validates duplicate clones before IDs are assigned. Fall back to
        // the source owner so migration/checkpoint trust survives duplicateElement().
        if ((!$ownerId || !$siteId) && $owner->duplicateOf instanceof ElementInterface) {
            $ownerId = $owner->duplicateOf->id;
            $siteId = $owner->duplicateOf->siteId;
        }

        if (!$ownerId || !$siteId) {
            return null;
        }

        $placementUid = FieldPlacements::uid($owner, $field);

        return $placementUid === null ? null : implode(':', [$owner::class, $ownerId, $siteId, $field->uid, $placementUid]);
    }
}
