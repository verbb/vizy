<?php
namespace verbb\vizy\migrations;

use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;

final class m261202_110200_element_uid_index extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * Content versions and recovery find the Matrix anchors a Vizy document references by
     * their element UID, on every edit page load, save and autosave. Craft doesn't index
     * `elements.uid`, so without this each lookup reads every anchor on the install.
     */
    public function safeUp(): bool
    {
        // Leave any existing index alone, including one Craft may add itself.
        if (Db::findIndex(Table::ELEMENTS, ['uid'], false, $this->db) === null && Db::findIndex(Table::ELEMENTS, ['uid'], true, $this->db) === null) {
            // MySQL builds a secondary index online, without blocking writes to the table.
            $this->createIndex(null, Table::ELEMENTS, ['uid'], false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropIndexIfExists(Table::ELEMENTS, ['uid'], false);

        return true;
    }
}
