<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\web\assets\checkout;

use Craft;
use craft\web\AssetBundle;

/**
 * Hosted checkout asset bundle.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class CheckoutAsset extends AssetBundle
{
    /**
     * @inheritdoc
     */
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';

        parent::init();
    }

    /**
     * Returns the URL of a file in the bundle, such as a built-in gateway’s checkout module.
     *
     * @param string $file The file’s path within the bundle, such as `gateways/dummy.js`
     */
    public static function moduleUrl(string $file): string
    {
        return Craft::$app->getAssetManager()->getPublishedUrl(__DIR__ . '/dist', true, $file);
    }
}
