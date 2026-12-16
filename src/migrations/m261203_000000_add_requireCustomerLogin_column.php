<?php

namespace craft\commerce\migrations;

use craft\commerce\db\Table;
use craft\db\Migration;

/**
 * m261203_000000_add_requireCustomerLogin_column migration.
 */
class m261203_000000_add_requireCustomerLogin_column extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Turn the setting off for existing catalog pricing rules, so they keep matching
        // guests who enter a matching customer’s email address, as they did before.
        if (!$this->db->columnExists(Table::CATALOG_PRICING_RULES, 'requireCustomerLogin')) {
            $this->addColumn(Table::CATALOG_PRICING_RULES, 'requireCustomerLogin', $this->boolean()->notNull()->defaultValue(false));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261203_000000_add_requireCustomerLogin_column cannot be reverted.\n";
        return false;
    }
}
