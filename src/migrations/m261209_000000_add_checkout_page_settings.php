<?php

namespace craft\commerce\migrations;

use craft\commerce\db\Table;
use craft\db\Migration;

/**
 * m261209_000000_add_checkout_page_settings migration.
 *
 * Adds the checkout settings columns that were added to `m261105_000000_create_checkouts_tables` after it first ran.
 */
class m261209_000000_add_checkout_page_settings extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $columns = [
            'useCustomReturnUrl' => $this->boolean()->notNull()->defaultValue(false),
            'completeHeading' => $this->string(),
            'completeMessage' => $this->text(),
            'allowQtyChanges' => $this->boolean()->notNull()->defaultValue(true),
        ];

        foreach ($columns as $name => $type) {
            if (!$this->db->columnExists(Table::CHECKOUTS, $name)) {
                $this->addColumn(Table::CHECKOUTS, $name, $type);
            }
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261209_000000_add_checkout_page_settings cannot be reverted.\n";
        return false;
    }
}
