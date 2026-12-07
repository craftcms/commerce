<?php

namespace craft\commerce\migrations;

use craft\commerce\db\Table;
use craft\db\Migration;

/**
 * m261203_000000_add_inventorytransactions_item_location_index migration.
 */
class m261203_000000_add_inventorytransactions_item_location_index extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createIndexIfMissing(Table::INVENTORYTRANSACTIONS, ['inventoryItemId', 'inventoryLocationId'], false);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261203_000000_add_inventorytransactions_item_location_index cannot be reverted.\n";
        return false;
    }
}
