<?php

namespace craft\commerce\migrations;

use craft\commerce\db\Table;
use craft\db\Migration;

/**
 * m261208_000000_add_reservedUntil_to_catalog_pricing_queue migration.
 */
class m261208_000000_add_reservedUntil_to_catalog_pricing_queue extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::CATALOG_PRICING_QUEUE, 'reservedUntil')) {
            $this->addColumn(Table::CATALOG_PRICING_QUEUE, 'reservedUntil', $this->dateTime()->after('reserved'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261208_000000_add_reservedUntil_to_catalog_pricing_queue cannot be reverted.\n";
        return false;
    }
}
