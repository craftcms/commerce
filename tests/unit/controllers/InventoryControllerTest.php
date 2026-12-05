<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\InventoryController;
use craft\commerce\Plugin;
use craft\web\Request;
use UnitTester;
use yii\base\InvalidRouteException;
use yii\web\MethodNotAllowedHttpException;

/**
 * InventoryControllerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class InventoryControllerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var InventoryController
     */
    protected InventoryController $controller;

    /**
     * @var Request
     */
    protected Request $request;

    /**
     * @inheritDoc
     */
    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getUser()->setIdentity(
            Craft::$app->getUsers()->getUserById('1')
        );

        $this->controller = new InventoryController('inventory', Plugin::getInstance());
        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
        $this->request->headers->set('Accept', 'application/json');
    }

    /**
     * @return array
     */
    public static function getRequestsDataProvider(): array
    {
        return [
            'item-save' => ['item-save', [
                'inventoryItemId' => 1,
                'harmonizedSystemCode' => 'GET',
            ]],
            'update-levels' => ['update-levels', [
                'updateAction' => 'set',
                'quantity' => 41,
                'note' => 'GET',
                'inventoryLocationId' => 1,
                'ids' => [1],
                'type' => 'available',
            ]],
            'save-inventory-movement' => ['save-inventory-movement', [
                'inventoryMovement' => [
                    'fromInventoryLocationId' => 1,
                    'toInventoryLocationId' => 1,
                    'note' => 'GET',
                    'fromInventoryTransactionType' => 'available',
                    'toInventoryTransactionType' => 'qualityControl',
                    'inventoryItemId' => 1,
                    'quantity' => 1,
                ],
            ]],
        ];
    }

    /**
     * @dataProvider getRequestsDataProvider
     * @param string $action
     * @param array $params
     * @return void
     * @throws InvalidRouteException
     */
    public function testInventoryChangesRejectGetRequests(string $action, array $params): void
    {
        $this->request->headers->set('X-Http-Method-Override', 'GET');
        $this->request->setQueryParams($params);

        $this->expectException(MethodNotAllowedHttpException::class);
        $this->controller->runAction($action);
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testUpdateLevelsStillAcceptsPostRequests(): void
    {
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $this->request->setBodyParams([
            'updateAction' => 'adjust',
            'quantity' => 0,
            'note' => '',
            'inventoryLocationId' => 1,
            'ids' => [1],
            'type' => 'available',
        ]);

        // A zero adjustment returns before anything is written.
        $response = $this->controller->runAction('update-levels');

        self::assertSame('No inventory changes made.', $response->data['message'] ?? null);
    }
}
