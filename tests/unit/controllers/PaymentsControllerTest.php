<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\PaymentsController;
use craft\commerce\Plugin;
use craft\web\Request;
use UnitTester;
use yii\web\HttpException;

/**
 * PaymentsControllerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class PaymentsControllerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var PaymentsController
     */
    protected PaymentsController $controller;

    /**
     * @var Request
     */
    protected Request $request;

    protected function _before(): void
    {
        parent::_before();

        $this->controller = new PaymentsController('payments', Plugin::getInstance());
        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
    }

    /**
     * @dataProvider invalidTransactionHashDataProvider
     */
    public function testCompletePaymentWithoutValidTransactionHash(array $queryParams): void
    {
        $this->request->setBodyParams([]);
        $this->request->setQueryParams($queryParams);

        try {
            $this->controller->actionCompletePayment();
            $this->fail('Expected an HTTP 400 exception.');
        } catch (HttpException $e) {
            self::assertSame(400, $e->statusCode);
        }
    }

    /**
     * @return array
     */
    public static function invalidTransactionHashDataProvider(): array
    {
        return [
            'missing hash' => [[]],
            'hash as array' => [['commerceTransactionHash' => ['abc']]],
            'unknown hash' => [['commerceTransactionHash' => 'does-not-exist']],
        ];
    }
}
