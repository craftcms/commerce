<?php

namespace craft\commerce\migrations;

use Craft;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\Plugin;
use craft\db\Query;
use craft\migrations\BaseContentRefactorMigration;

/**
 * m240119_073924_content_refactor_elements migration.
 */
class m240119_073924_content_refactor_elements extends BaseContentRefactorMigration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Orders don’t have titles, and most have no custom field values, so most order content rows have nothing
        // to migrate. Delete those in one query, so updateElements() only goes row by row through the rest.
        $contentTableSchema = $this->db->getTableSchema('{{%content}}');
        if ($contentTableSchema) {
            $emptyCondition = ['and', ['title' => null]];
            foreach ($contentTableSchema->getColumnNames() as $column) {
                if (str_starts_with($column, 'field_')) {
                    $emptyCondition[] = [$column => null];
                }
            }
            $this->delete('{{%content}}', [
                'and',
                ['elementId' => (new Query())->select('id')->from(Table::ORDERS)],
                $emptyCondition,
            ]);
        }

        // Migrate order elements
        $this->updateElements(
            (new Query())->from(Table::ORDERS),
            Craft::$app->getFields()->getLayoutByType(Order::class)
        );

        // Migrate products and variants by product type
        foreach (Plugin::getInstance()->getProductTypes()->getAllProductTypes() as $productType) {
            // Update Products
            $this->updateElements(
                (new Query())->from(Table::PRODUCTS)->where(['typeId' => $productType->id]),
                $productType->getProductFieldLayout()
            );

            // Update Variants
            $this->updateElements(
                (new Query())->from(Table::VARIANTS)->where([
                    'primaryOwnerId' => (new Query())->select('id')->from(Table::PRODUCTS)->where(['typeId' => $productType->id]),
                ]),
                $productType->getVariantFieldLayout()
            );
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m240119_073924_content_refactor_elements cannot be reverted.\n";
        return false;
    }
}
