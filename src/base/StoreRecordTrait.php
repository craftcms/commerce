<?php

namespace craft\commerce\base;

use craft\commerce\records\Store;
use craft\db\ActiveRecord;
use yii\db\ActiveQueryInterface;

/**
 * Store Record Trait
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 * @phpstan-require-extends ActiveRecord
 */
trait StoreRecordTrait
{
    /**
     * @return ActiveQueryInterface
     */
    public function getStore(): ActiveQueryInterface
    {
        return $this->hasOne(Store::class, ['id' => 'storeId']);
    }
}
