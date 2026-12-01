<?php
namespace verbb\vizy\migrations;

use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;

final class m261202_110200_element_uid_index extends Migration
{
    // Constants
    // =========================================================================

    /** Named for Vizy, with the table prefix, so it can be told apart from any other `uid` index. */
    public const INDEX = '{{%idx_vizy_elements_uid}}';


    // Public Methods
    // =========================================================================

    /**
     * Content versions and recovery find the Matrix anchors a Vizy document references by
     * their element UID, on every edit page load, save and autosave. Craft doesn't index
     * `elements.uid`, so without this each lookup reads every anchor on the install.
     */
    public function safeUp(): bool
    {
        // Leave any existing index alone, including one Craft or another plugin may add.
        if (Db::findIndex(Table::ELEMENTS, ['uid'], false, $this->db) === null && Db::findIndex(Table::ELEMENTS, ['uid'], true, $this->db) === null) {
            // MySQL builds a secondary index online, without blocking writes to the table.
            $this->createIndex(self::INDEX, Table::ELEMENTS, ['uid'], false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        // Only drop the index this migration created, never one it found in place.
        $name = $this->db->getSchema()->getRawTableName(self::INDEX);

        if (array_key_exists($name, $this->db->getSchema()->findIndexes(Table::ELEMENTS))) {
            $this->dropIndex(self::INDEX, Table::ELEMENTS);
        }

        return true;
    }
}
