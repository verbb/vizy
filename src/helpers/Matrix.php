<?php
namespace verbb\vizy\helpers;

use verbb\vizy\Vizy;
use verbb\vizy\document\DeterministicUidFactory;
use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\InternalDocumentBuilder;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\fields\VizyField;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\NestedElementManager;
use craft\elements\User;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use Closure;
use RuntimeException;
use UnitEnum;

class Matrix
{
    // Static Methods
    // =========================================================================

    public static function bindToLayout(\craft\fields\Matrix $field): void
    {
        // Craft clones global fields for layout placements, but a warmed Matrix
        // manager still points at the global field (which has no layoutElement).
        // Give the placement its own manager so rebinding cannot alter siblings.
        Closure::bind(static function($field): void {
            if (isset($field->_entryManager) && $field->_entryManager->field !== $field) {
                $source = $field->_entryManager->field;
                $field->_entryManager = clone $field->_entryManager;
                $field->_entryManager->field = $field;
                $field->_entryManager->off(NestedElementManager::EVENT_AFTER_SAVE_ELEMENTS, [$source, 'afterSaveEntries']);
                $field->_entryManager->on(NestedElementManager::EVENT_AFTER_SAVE_ELEMENTS, [$field, 'afterSaveEntries']);
            }
        }, null, \craft\fields\Matrix::class)($field);
    }

    /**
     * Normalize posted Matrix content. Pass `$fromRequest = false` for Vizy's own copies, so they keep every
     * field rather than only those the current user can see and edit.
     */
    public static function normalizeContent(\craft\fields\Matrix $field, mixed $content, ElementInterface $owner, bool $fromRequest = true): mixed
    {
        if (is_string($content) && Json::isJsonObject($content)) {
            $content = Json::decode($content);
        }

        // Use the same request/serialized distinction for validation, redisplay,
        // and persistence. Omitted placements are handled by the caller; an
        // explicitly submitted empty value must remain an intentional clear.
        $content = self::sanitizeMatrixContent($field, $content, $owner);

        if (self::isCraft5MatrixContent($content)) {
            if (!$fromRequest) {
                return $field->normalizeValue(self::ensureSortOrder($content), $owner);
            }

            $value = $field->normalizeValueFromRequest(self::ensureSortOrder($content), $owner);
            self::_copyDuplicateSources($field, $content, $value);

            return $value;
        }

        return $field->normalizeValue($content, $owner);
    }

    /**
     * A signed link from a row that Duplicate or Paste rendered to the row it was copied from. The
     * copy isn't saved when it's rendered, so it's posted with the copy and read back when it's saved.
     */
    public static function duplicateReference(string $uid, Entry $source, \craft\fields\Matrix $field, ?User $user): string
    {
        return Craft::$app->getSecurity()->hashData(Json::encode([
            'purpose' => self::DUPLICATE_PURPOSE,
            'uid' => $uid,
            'sourceId' => (int)$source->id,
            'siteId' => (int)$source->siteId,
            'fieldId' => (int)$field->id,
            'userId' => $user?->id,
        ]));
    }

    public static function sanitizeMatrixContent($field, $content, ?ElementInterface $owner = null)
    {
        $entryTypes = array_map(function($block) {
            return $block->handle;
        }, $field->entryTypes);

        $entryTypeFields = [];

        foreach ($field->entryTypes as $entryType) {
            $entryTypeFields[] = $entryType->getCustomFields();
        }

        $blockFields = array_map(function($block) {
            return $block->handle;
        }, array_merge(...$entryTypeFields));

        if ($content === '') {
            $content = [];
        }

        if (!is_array($content)) {
            throw new RuntimeException('Matrix content is incomplete or malformed. The stored content and submitted values have been retained.');
        }

        // Craft 5 Matrix fields post `{ entries: ..., sortOrder: ... }`.
        if (self::isCraft5MatrixContent($content)) {
            if (!is_array($content['entries']) || !array_key_exists('sortOrder', $content) || !is_array($content['sortOrder'])) {
                throw new RuntimeException('The Matrix submission is missing its entries or complete ordering. Reload the field before retrying; stored content has not been cleared.');
            }

            foreach ($content['entries'] as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException('A Matrix row could not be resolved. No rows have been discarded.');
                }
            }

            return self::ensureSortOrder($content);
        }

        // Craft's UID delta keys make repeat migration of the same legacy
        // identities update existing rows instead of creating replacement rows.
        $blocks = self::_filterContent($content['blocks'] ?? $content, $entryTypes, $blockFields);
        $entries = [];
        $identities = new DeterministicUidFactory('vizy-matrix:' . ($owner?->uid ?? '') . ':' . $field->uid);

        foreach ($blocks as $key => $block) {
            // Historical payloads can use temporary keys such as "new1".
            // PostgreSQL pads those in Craft's char(36) UID column, so they
            // no longer match the next import. Give them a stable, owner-scoped
            // UUID while preserving genuine legacy UUIDs exactly.
            // Craft's isUUID() only recognises v4; migrated deterministic UIDs
            // are v5-shaped and must also remain unchanged on later imports.
            $key = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string)$key)
                ? (string)$key
                : $identities->uid('row:' . $key);
            $block['uid'] = $key;
            $entries['uid:' . $key] = $block;
        }

        return ['entries' => $entries, 'sortOrder' => array_map(static fn(string $key) => substr($key, 4), array_keys($entries))];
    }

    public static function isCraft5MatrixContent(mixed $content): bool
    {
        return is_array($content) && isset($content['entries']);
    }

    public static function ensureSortOrder(array $content): array
    {
        if (!self::isCraft5MatrixContent($content)) {
            return $content;
        }

        $sortOrder = $content['sortOrder'] ?? [];

        if (!is_array($sortOrder)) {
            $sortOrder = [];
        }

        $seen = [];
        $unique = [];

        foreach ($sortOrder as $identity) {
            if (!is_string($identity) && !is_int($identity)) {
                throw new RuntimeException('A Matrix row has an invalid ordering identity. No rows have been discarded.');
            }

            $key = preg_replace('/^uid:/', '', (string)$identity);

            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $key;
            }
        }

        foreach (array_keys($content['entries']) as $entryKey) {
            $entryKey = (string)$entryKey;
            $uid = str_starts_with($entryKey, 'uid:') ? substr($entryKey, 4) : $entryKey;

            if (!isset($seen[$uid])) {
                $seen[$uid] = true;
                $unique[] = $uid;
            }
        }

        $content['sortOrder'] = $unique;

        return $content;
    }

    /**
     * Copy an anchor's rows as a payload for another anchor, with fresh UIDs, or the source rows' UIDs
     * when `$keepRowUids` is set for a draft of the rows' owner.
     *
     * The copied rows are new entries with no link to their source, so a Block with Matrix content
     * in a row's Vizy field can't keep referencing the source row's anchor. Those rows are embedded
     * in the copy instead, at any depth. They keep their UIDs along with the rows that hold them.
     *
     * Craft saves a copied owner once per site, and each pass copies the rows again. With a `$copyKey`,
     * every pass in the transaction gives a source row the same target UID, so later passes add their
     * site's content to the rows the first pass created instead of replacing them.
     */
    public static function independentCopyPayload(\craft\fields\Matrix $field, MatrixAnchor $anchor, ?string $copyKey = null, bool $keepRowUids = false): mixed
    {
        $query = self::nestedEntryQuery($field, $anchor);
        $rows = $query->all();
        $query->setCachedResult($rows);
        $serialized = $field->serializeValue($query, $anchor);

        foreach ($rows as $row) {
            if (!isset($serialized[$row->id]['fields'])) {
                continue;
            }

            $serialized[$row->id]['fields'] = self::_copyRowFields($row, $serialized[$row->id]['fields'], $copyKey, $keepRowUids);
        }

        if ($copyKey === null) {
            return self::payloadForIndependentCopy($serialized);
        }

        $copy = [];

        foreach ($rows as $row) {
            if (isset($serialized[$row->id])) {
                $uid = $keepRowUids ? $row->uid : Vizy::$plugin->getAnchors()->copyRowUid($copyKey, $row->uid);
                $copy[$uid] = ['uid' => $uid] + $serialized[$row->id];
            }
        }

        // Keyed by UUID, sanitizeMatrixContent() turns these into Craft's `uid:` keys, which update the
        // target's existing rows and give new rows that UID.
        return $copy;
    }

    /**
     * Clone a Matrix serialize payload so a copy can land on a new MatrixAnchor
     * without re-parenting the source entries (fresh UIDs, no element ids).
     */
    public static function payloadForIndependentCopy(mixed $content): mixed
    {
        if ($content === null || $content === '' || $content === []) {
            return $content;
        }

        if (is_string($content) && Json::isJsonObject($content)) {
            $content = Json::decode($content);
        }

        if (!is_array($content)) {
            return $content;
        }

        if (self::isCraft5MatrixContent($content)) {
            $entries = is_array($content['entries'] ?? null) ? $content['entries'] : [];
            $nextEntries = [];
            $uidMap = [];

            foreach ($entries as $entryKey => $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                $newUid = Vizy::$plugin->getAnchors()->newCopyRowUid();
                $uidMap[(string)$entryKey] = $newUid;

                if (str_starts_with((string)$entryKey, 'uid:')) {
                    $uidMap[substr((string)$entryKey, 4)] = $newUid;
                }

                unset($entry['id'], $entry['ownerId'], $entry['canonicalId']);
                $entry['uid'] = $newUid;
                // Craft request keys prefer bare UIDs; keep values id-less for create.
                $nextEntries[$newUid] = $entry;
            }

            $sortOrder = [];

            foreach (is_array($content['sortOrder'] ?? null) ? $content['sortOrder'] : [] as $item) {
                $key = (string)$item;
                $sortOrder[] = $uidMap[$key] ?? $uidMap['uid:' . $key] ?? StringHelper::UUID();
            }

            if ($sortOrder === [] && $nextEntries !== []) {
                $sortOrder = array_keys($nextEntries);
            }

            return [
                'entries' => $nextEntries,
                'sortOrder' => $sortOrder,
            ];
        }

        $next = [];

        foreach ($content as $blockKey => $block) {
            if (!is_array($block)) {
                continue;
            }

            $newUid = Vizy::$plugin->getAnchors()->newCopyRowUid();
            unset($block['id'], $block['ownerId']);
            $block['uid'] = $newUid;
            $next[$newUid] = $block;
        }

        return $next;
    }

    /**
     * Make a copied row's serialized field values independent of the row, at any depth.
     */
    private static function _copyRowFields(Entry $row, array $fields, ?string $copyKey, bool $keepRowUids): array
    {
        $rowCopyKey = $copyKey === null ? null : $copyKey . '/' . Vizy::$plugin->getAnchors()->copyRowUid($copyKey, $row->uid);

        foreach ($row->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!isset($fields[$field->handle])) {
                continue;
            }

            $fieldCopyKey = $rowCopyKey === null ? null : "{$rowCopyKey}/{$field->uid}";

            if ($field instanceof \craft\fields\Matrix) {
                $fields[$field->handle] = self::_copyRowEntries($field, $row, $fieldCopyKey, $keepRowUids);

                continue;
            }

            $document = $field instanceof VizyField ? $row->getFieldValue($field->handle) : null;

            if ($document instanceof VizyDocument && self::_hasAnchoredBlocks($document)) {
                $builder = new InternalDocumentBuilder($document, static fn() => true, new DeterministicUidFactory("row-copy:{$row->uid}"));
                $fields[$field->handle] = $builder->materializeMatrixForIndependentCopy($fieldCopyKey, $keepRowUids)->commit()->toArray();
            }
        }

        return $fields;
    }

    /**
     * Copy the entries of a Matrix field on a copied row, including disabled ones, which the field's own value
     * leaves out. Keyed by UID, every site's pass updates the entries the first pass created.
     */
    private static function _copyRowEntries(\craft\fields\Matrix $field, Entry $owner, ?string $copyKey, bool $keepRowUids): array
    {
        $query = (clone $owner->getFieldValue($field->handle))->status(null)->limit(null);
        $rows = $query->all();
        $query->setCachedResult($rows);
        $serialized = $field->serializeValue($query, $owner);
        $anchors = Vizy::$plugin->getAnchors();
        $entries = [];
        $sortOrder = [];

        foreach ($rows as $row) {
            $content = $serialized[$row->id] ?? null;

            if (!is_array($content)) {
                continue;
            }

            $content['fields'] = self::_copyRowFields($row, $content['fields'] ?? [], $copyKey, $keepRowUids);
            $sortOrder[] = $uid = match (true) {
                $keepRowUids => $row->uid,
                $copyKey === null => $anchors->newCopyRowUid(),
                default => $anchors->copyRowUid($copyKey, $row->uid),
            };
            $entries["uid:{$uid}"] = ['uid' => $uid] + $content;
        }

        return $entries ? ['entries' => $entries, 'sortOrder' => $sortOrder] : [];
    }

    private static function _hasAnchoredBlocks(VizyDocument $document): bool
    {
        foreach (DocumentWalk::blocks($document) as $block) {
            if ($block->matrixAnchorUid() !== null) {
                return true;
            }
        }

        return false;
    }

    public static function isMatrix($field): bool
    {
        return $field instanceof \craft\fields\Matrix;
    }

    public static function nestedEntryQuery(\craft\fields\Matrix $field, MatrixAnchor $anchor, bool $forSave = false, bool $deduplicate = true): EntryQuery
    {
        $query = Entry::find()
            ->fieldId($field->id)
            // Reuse the trusted owner and its layout instead of reloading it
            // separately for every row's custom field normalization.
            ->owner($anchor)
            ->siteId($anchor->siteId)
            ->drafts(null)
            ->status(null)
            ->limit(null);

        if ($forSave) {
            $query->savedDraftsOnly(false);
        } else {
            // A newly added Matrix row is an unpublished draft with no
            // canonicalId, so canonicalsOnly() alone still exposes it before
            // the containing document has been saved.
            $query->drafts(false)->canonicalsOnly();
        }

        $rows = $query->all();
        $query->setCachedResult($deduplicate ? self::deduplicateEntries($rows) : $rows);

        return $query;
    }

    public static function deduplicateEntries(array $entries): array
    {
        // Older migrations could create multiple element IDs for one UID.
        // Preserve logical order and prefer the newest row, as Craft's UID map
        // does. Callers must scope rows to a single field, owner, and site.
        $result = [];
        $positions = [];

        foreach ($entries as $entry) {
            $uid = (string)$entry->uid;

            if ($uid === '' || !isset($positions[$uid])) {
                if ($uid !== '') {
                    $positions[$uid] = count($result);
                }

                $result[] = $entry;
            } else {
                $previous = $result[$positions[$uid]];
                $content = static fn(Entry $row): array => [
                    $row->typeId, $row->title, $row->slug, $row->enabled, $row->enabledForSite,
                    $row->getSerializedFieldValues(),
                ];

                if ($content($previous) != $content($entry)) {
                    throw new RuntimeException("Matrix rows {$previous->id} and {$entry->id} share UID {$uid} but contain different content. Resolve the conflicting rows before saving; neither has been discarded.");
                }

                if ($entry->id > $previous->id) {
                    $result[$positions[$uid]] = $entry;
                }
            }
        }

        return $result;
    }

    public static function migrateJsonToAnchor($field, MatrixAnchor $anchor, mixed $content): void
    {
        if ($content === null || $content === '' || $content === []) {
            return;
        }

        if (is_string($content) && Json::isJsonObject($content)) {
            $content = Json::decode($content);
        }

        $fieldValue = self::normalizeContent($field, $content, $anchor);

        Vizy::$plugin->getAnchors()->saveMatrixField($field, $anchor, $fieldValue, true);
    }

    private static function _filterContent(mixed $content, mixed $entryTypes, mixed $blockFields): mixed
    {
        if (!is_array($content)) {
            return [];
        }

        foreach ($content as $blockKey => $block) {
            if (!is_array($block)) {
                throw new RuntimeException("Matrix row {$blockKey} is malformed. No rows have been discarded.");
            }

            $type = $block['type'] ?? '';
            $fields = $block['fields'] ?? [];

            // We save the UID of the "entry" as the key, so use that as the identifier
            $content[$blockKey]['uid'] = $blockKey;

            // Filter block types against those available
            if (!$type || !in_array($type, $entryTypes)) {
                throw new RuntimeException("Matrix row {$blockKey} has an unavailable entry type. Restore its type before saving.");
            }

            // Filter fields within valid blocks against those available
            foreach ($fields as $fieldKey => $field) {
                if (!in_array($fieldKey, $blockFields)) {
                    throw new RuntimeException("Matrix row {$blockKey} contains an unresolved field {$fieldKey}. Restore its field before saving.");
                }
            }
        }

        return $content;
    }

    /**
     * Craft's Duplicate saves the copy with every value of its source row, then applies the posted fields
     * on top. Vizy renders the copy without saving it, and a posted new row only gets the fields the author
     * can see and edit, so the copy starts from its source row here instead. The source must still pass
     * the checks the render did, for the user saving it.
     */
    private static function _copyDuplicateSources(\craft\fields\Matrix $field, array $content, mixed $value): void
    {
        if (!$value instanceof EntryQuery || !($entries = $value->getCachedResult())) {
            return;
        }

        $user = Craft::$app->getUser()->getIdentity();
        $elements = Craft::$app->getElements();

        foreach ($entries as $entry) {
            $posted = $content['entries']['uid:' . $entry->uid] ?? $content['entries'][$entry->uid] ?? null;
            $token = is_array($posted) ? ($posted[self::DUPLICATE_KEY] ?? null) : null;

            if ($entry->id || !$user || !is_string($token)) {
                continue;
            }

            $data = Craft::$app->getSecurity()->validateData($token);
            $reference = is_string($data) ? Json::decodeIfJson($data) : null;

            if (!is_array($reference) || ($reference['purpose'] ?? null) !== self::DUPLICATE_PURPOSE
                || ($reference['uid'] ?? null) !== $entry->uid || (int)($reference['fieldId'] ?? 0) !== (int)$field->id
                || (int)($reference['siteId'] ?? 0) !== (int)$entry->siteId || ($reference['userId'] ?? null) !== $user->id) {
                continue;
            }

            $source = Entry::find()
                ->id((int)$reference['sourceId'])
                ->siteId($entry->siteId)
                ->typeId($entry->typeId)
                ->drafts(null)
                ->status(null)
                ->one();

            if (!$source || !$elements->canView($source, $user)) {
                continue;
            }

            $source->setOwner($entry->getOwner());
            $source->fieldId = (int)$field->id;

            if (!$elements->canDuplicateAsDraft($source, $user)) {
                continue;
            }

            foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $rowField) {
                // Posted fields keep their posted values. Rows and Blocks nested in the source belong
                // to it, and only Craft's own duplicate can copy them, so those fields are left as posted.
                if ($entry->isFieldDirty($rowField->handle) || $rowField instanceof ElementContainerFieldInterface || $rowField instanceof VizyField) {
                    continue;
                }

                $sourceValue = $source->getFieldValue($rowField->handle);
                $entry->setFieldValue($rowField->handle, is_object($sourceValue) && !$sourceValue instanceof UnitEnum ? clone $sourceValue : $sourceValue);
            }
        }
    }


    // Constants
    // =========================================================================

    public const DUPLICATE_KEY = 'vizyDuplicate';
    private const DUPLICATE_PURPOSE = 'vizy-matrix-duplicate';
}
