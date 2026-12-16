<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\content\RawJson;
use verbb\vizy\fields\VizyField;
use verbb\vizy\jobs\UpdateMergedElementReferences;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\events\MergeElementsEvent;
use craft\fields\BaseRelationField;
use craft\helpers\Queue;

use yii\db\Expression;

use JsonException;
use RuntimeException;

/**
 * Points Vizy content at the element that prevails when Craft merges two elements, such as when an asset replaces
 * another with the same name.
 */
class MergedElementReferences extends Component
{
    // Constants
    // =========================================================================

    /** Range of row IDs read and written at a time. */
    public const RANGE_SIZE = 1000;


    // Public Methods
    // =========================================================================

    /**
     * Queues the update of Vizy content that refers to the merged element. The job checks that the merge went ahead
     * before it changes anything.
     *
     * @internal
     */
    public function handleAfterMergeElements(MergeElementsEvent $event): void
    {
        if (Craft::$app->getFields()->getFieldsByType(VizyField::class) === []) {
            return;
        }

        $uids = (new Query())
            ->select(['uid', 'id'])
            ->from(Table::ELEMENTS)
            ->where(['id' => [$event->mergedElementId, $event->prevailingElementId]])
            ->pairs();
        $uids = array_flip(array_map('strval', $uids));
        $mergedUid = $uids[(string)$event->mergedElementId] ?? null;
        $prevailingUid = $uids[(string)$event->prevailingElementId] ?? null;

        if (!$mergedUid || !$prevailingUid) {
            return;
        }

        Queue::push(new UpdateMergedElementReferences([
            'mergedElementId' => $event->mergedElementId,
            'prevailingElementId' => $event->prevailingElementId,
            'mergedUid' => $mergedUid,
            'prevailingUid' => $prevailingUid,
        ]));
    }

    /**
     * What a merge changes in stored content. Build it once for each job.
     */
    public function createRewrite(int $mergedId, int $prevailingId, string $mergedUid, string $prevailingUid): MergedReferenceRewrite
    {
        $refHandles = [];

        foreach (Craft::$app->getElements()->getAllElementTypes() as $elementType) {
            $refHandle = $elementType::refHandle();

            if ($refHandle !== null) {
                $refHandles[strtolower($refHandle)] = true;
            }

            // A reference tag can also name the element type by its class.
            $refHandles[strtolower($elementType)] = true;
        }

        return new MergedReferenceRewrite($mergedId, $prevailingId, $mergedUid, $prevailingUid, $this->_relationPlacementUids(), $this->_legacyRelationKeys(), $refHandles);
    }

    /**
     * Rewrites the stored content of rows with IDs after `$fromRowId`, up to and including `$toRowId` (or every later
     * row when it's null), and returns how many rows changed.
     */
    public function updateRange(MergedReferenceRewrite $rewrite, int $fromRowId, ?int $toRowId): int
    {
        $db = Craft::$app->getDb();
        $text = 'CAST([[content]] AS ' . ($db->getIsPgsql() ? 'TEXT' : 'CHAR') . ')';
        $content = new Expression($text);
        $id = (string)$rewrite->mergedId;
        // A row refers to the merged element by its UID, or by its ID in a list of IDs, a string, a reference tag or
        // an attribute, which may sit in a JSON-encoded string (Vizy 3 stored its documents that way). The quick LIKE
        // rules most rows out before the pattern, which skips longer IDs that start with the same digits.
        $idPattern = '(\\[| |"|:|,)' . $id . '([^0-9]|$)';
        $query = (new Query())
            ->select(['id', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['>', 'id', $fromRowId])
            ->andWhere(['or',
                ['like', $content, $rewrite->mergedUid],
                ['and',
                    ['like', $content, $id],
                    new Expression($db->getIsPgsql() ? "{$text} ~ :mergedIdPattern" : "{$text} REGEXP :mergedIdPattern", [':mergedIdPattern' => $idPattern]),
                ],
            ]);

        // Fixed ranges of row IDs keep each read on the primary key, on PostgreSQL too.
        if ($toRowId !== null) {
            $query->andWhere(['<=', 'id', $toRowId]);
        }

        $rows = $query->all();

        if ($rows === []) {
            return 0;
        }

        $modified = 0;
        $transaction = $db->beginTransaction();

        try {
            foreach ($rows as $row) {
                $value = $this->_rewriteRow($row['content'], $rewrite);

                if ($value === null) {
                    continue;
                }

                // Rewrite the content as it is now, in case it was saved since it was read.
                $current = $db->createCommand('SELECT [[content]] FROM {{%elements_sites}} WHERE [[id]] = :id FOR UPDATE', [':id' => $row['id']])->queryScalar();
                $value = is_string($current) ? $this->_rewriteRow($current, $rewrite) : null;

                if ($value === null) {
                    continue;
                }

                $db->createCommand()->update(Table::ELEMENTS_SITES, ['content' => new Expression(':rawContent', [':rawContent' => $value])], ['id' => $row['id']])->execute();
                $modified++;
            }

            if ($modified) {
                Vizy::$plugin->getContent()->rawContent()->invalidateAfterCommit($db);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        return $modified;
    }


    // Private Methods
    // =========================================================================

    /** The new stored content for a row, or null when nothing in it refers to the merged element. */
    private function _rewriteRow(mixed $raw, MergedReferenceRewrite $rewrite): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        try {
            $decoded = RawJson::decode($raw);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $changed = $rewrite->apply($decoded);

        return $changed === null ? null : RawJson::encode(RawJson::preserve($raw, $changed));
    }

    /**
     * The UIDs of every relation field's placement in a Block Type, whose stored values are element IDs.
     *
     * @return array<string, true>
     */
    private function _relationPlacementUids(): array
    {
        $uids = [];

        foreach (Vizy::$plugin->getBlockTypes()->getAllBlockTypes() as $blockType) {
            foreach ($blockType->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
                if ($placement->getField() instanceof BaseRelationField) {
                    $uids[$placement->uid] = true;
                }
            }
        }

        return $uids;
    }

    /**
     * The keys of relation fields in Vizy 3 Blocks not yet saved since the upgrade, by Vizy 3 Block Type.
     *
     * @return array<string, array<string, true>>
     */
    private function _legacyRelationKeys(): array
    {
        $relationPlacementUids = $this->_relationPlacementUids();
        $keys = [];

        foreach (Craft::$app->getFields()->getFieldsByType(VizyField::class) as $field) {
            foreach ($field->getLegacySchemaMap() ?? [] as $legacyTypeId => $mapping) {
                foreach ((is_array($mapping) ? $mapping['placementUids'] ?? [] : []) as $legacyKey => $placementUid) {
                    if (is_string($placementUid) && isset($relationPlacementUids[$placementUid])) {
                        $keys[(string)$legacyTypeId][(string)$legacyKey] = true;
                    }
                }
            }
        }

        return $keys;
    }
}
