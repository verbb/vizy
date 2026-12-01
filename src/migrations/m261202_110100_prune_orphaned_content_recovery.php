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
     * Drafts Craft deleted after applying them left their automatic save records behind.
     * Restoring a record needs its owner, and a hard-deleted element can't come back, so
     * only those owner-save rows go. Operation checkpoints, including deletion records,
     * and the records of trashed owners are kept.
     */
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::CONTENT_RECOVERY)) {
            return true;
        }

        $afterId = 0;

        // Read and delete by primary key in small batches, so a large backlog never holds
        // many rows in memory or locks more than one batch of recovery rows at a time.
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
