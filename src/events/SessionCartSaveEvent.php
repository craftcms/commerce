<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\events;

use craft\commerce\elements\Order;
use yii\base\Event;

/**
 * Describes a session cart save initiated by the cart service.
 *
 * @since 5.8.0
 */
class SessionCartSaveEvent extends Event
{
    /**
     * @var Order The cart about to be saved.
     */
    public Order $cart;

    /**
     * @var array<string, true> The reasons that triggered this save, keyed by name.
     */
    public array $reasons;
}
