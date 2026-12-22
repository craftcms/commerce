<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\CartController;
use craft\commerce\controllers\DownloadsController;
use craft\commerce\elements\Order;
use craft\commerce\models\Pdf;
use craft\commerce\Plugin;
use craft\mail\Message;
use craftcommercetests\fixtures\StoreFixture;
use UnitTester;

/**
 * Guards against the links in the default PDF download and cart recovery emails
 * being HTML-encoded twice in the HTML part (`&amp;amp;`).
 *
 * https://github.com/craftcms/commerce/issues/4506
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class SystemMessageLinksTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'stores' => [
                'class' => StoreFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getCache()->flush();
        $request = Craft::$app->getRequest();
        $request->enableCsrfValidation = false;
        $request->headers->set('X-Http-Method-Override', 'POST');
    }

    public function testPdfDownloadEmailLinkIsEncodedOnce(): void
    {
        $store = Plugin::getInstance()->getStores()->getCurrentStore();
        self::assertTrue(Plugin::getInstance()->getPdfs()->savePdf(new Pdf([
            'storeId' => $store->id,
            'name' => 'Receipt',
            'handle' => 'receipt',
            'templatePath' => 'shop/pdf/order',
            'isDefault' => true,
            'enabled' => true,
        ])));

        $order = $this->_createOrder();

        Craft::$app->getRequest()->setBodyParams([
            'orderNumberHash' => Craft::$app->getSecurity()->hashData($order->number),
            'pdfHandle' => 'receipt',
            'option' => 'receipt',
        ]);
        (new DownloadsController('downloads', Plugin::getInstance()))->runAction('pdf-challenge');

        $this->_assertLinkEncodedOnce('number=' . $order->number . '&');
    }

    public function testCartRecoveryEmailLinkIsEncodedOnce(): void
    {
        $cart = $this->_createOrder();

        Craft::$app->getRequest()->setBodyParams([
            'cartNumberHash' => Craft::$app->getSecurity()->hashData($cart->number),
        ]);
        (new CartController('cart', Plugin::getInstance()))->runAction('cart-challenge');

        $this->_assertLinkEncodedOnce('number=' . $cart->number . '&');
    }

    private function _createOrder(): Order
    {
        $order = new Order([
            'number' => Plugin::getInstance()->getCarts()->generateCartNumber(),
            'orderSiteId' => Craft::$app->getSites()->getCurrentSite()->id,
            'storeId' => Plugin::getInstance()->getStores()->getCurrentStore()->id,
        ]);
        $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail('system-message-links@test.craft'));
        self::assertTrue(Craft::$app->getElements()->saveElement($order, false));

        return $order;
    }

    /**
     * @param string $query The start of the link's query string, decoded
     */
    private function _assertLinkEncodedOnce(string $query): void
    {
        /** @var Message $message */
        $message = $this->tester->grabLastSentEmail();
        $email = $message->getSymfonyEmail();

        self::assertStringContainsString($query, $email->getTextBody());

        $html = $email->getHtmlBody();
        self::assertStringContainsString(htmlspecialchars($query), $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }
}
