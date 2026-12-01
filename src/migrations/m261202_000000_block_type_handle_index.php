<?php
namespace verbb\vizy\migrations;

use verbb\vizy\db\Table;

use craft\db\Migration;

/**
 * Makes the Block Type handle index non-unique, as Craft does for sections, volumes and other
 * Project Config-synced tables.
 *
 * Project Config applies one Block Type at a time, so a deploy that moves a handle from one
 * Block Type to another, or swaps two, briefly has the handle on both rows. Handles stay unique
 * where it matters: in Block Type validation, and in the check of the whole incoming schema that
 * runs before a deploy writes anything.
 */
final class m261202_000000_block_type_handle_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::BLOCK_TYPES)) {
            return true;
        }

        // Added before the unique one is dropped, so lookups by handle are never unindexed.
        $this->createIndexIfMissing(Table::BLOCK_TYPES, ['handle'], false);
        $this->dropIndexIfExists(Table::BLOCK_TYPES, ['handle'], true);

        return true;
    }

    public function safeDown(): bool
    {
        // Restoring the unique index would bring back the deploys this migration lets through.
        return false;
    }
}
