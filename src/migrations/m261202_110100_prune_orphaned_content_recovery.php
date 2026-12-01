<?php
namespace verbb\vizy\migrations;

use verbb\vizy\db\Table;

use craft\db\Migration;
use craft\db\Query;

final class m261202_110100_prune_orphaned_content_recovery extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * Remove automatic save records whose owner no longer exists: drafts Craft deleted after
     * applying them, drafts an author discarded, and owners deleted permanently, including
     * trashed ones garbage collection removed. Restoring a record needs its owner, and a
     * hard-deleted element can't come back. Operation checkpoints, including deletion
     * records, and the records of trashed owners are kept.
     */
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::CONTENT_RECOVERY)) {
            return true;
        }

        $afterId = 0;

        // Read and delete by primary key in batches, so a large backlog never holds many rows
        // in memory. Craft runs the update in one transaction, so the deletes commit with it.
        // Nothing else writes these rows, so their locks don't hold up other queries.
        do {
            $ids = (new Query())->select('r.id')
                ->from(['r' => Table::CONTENT_RECOVERY])
                ->leftJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.ownerId]]')
                ->where(['r.reason' => 'owner-save', 'e.id' => null])
                ->andWhere(['>', 'r.id', $afterId])
                ->orderBy(['r.id' => SORT_ASC])
                ->limit(500)
                ->column($this->db);

            if ($ids !== []) {
                $afterId = (int)end($ids);
                $this->db->createCommand()->delete(Table::CONTENT_RECOVERY, ['id' => $ids])->execute();
            }
        } while (count($ids) === 500);

        return true;
    }

    public function safeDown(): bool
    {
        // The pruned records can't be brought back.
        return false;
    }
}
