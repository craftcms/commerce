<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\controllers;

use Craft;
use craft\commerce\gql\resolvers\mutations\Cart as CartResolver;
use craft\commerce\Plugin;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use yii\web\Response;

/**
 * Runs the storefront cart API for the current session, for front ends that use Craft’s session rather than OAuth.
 *
 * Unlike Craft’s `/api` endpoint, requests are made as the signed-in user and need a CSRF token.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class StorefrontController extends BaseFrontEndController
{
    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['graphql'];

    /**
     * Executes a GraphQL operation against the cart API.
     *
     * @return Response
     */
    public function actionGraphql(): Response
    {
        $this->requirePostRequest();

        $query = $this->request->getBodyParam('query');
        $variables = $this->request->getBodyParam('variables');
        $operationName = $this->request->getBodyParam('operationName');

        $scope = [CartResolver::SESSION_SCOPE];
        foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
            $scope[] = "carts.$store->uid:read";
            $scope[] = "carts.$store->uid:save";
        }

        $schema = new GqlSchema([
            'name' => 'Commerce Storefront',
            'uid' => StringHelper::UUID(),
            'scope' => $scope,
            'user' => Craft::$app->getUser()->getIdentity(),
        ]);

        $result = Craft::$app->getGql()->executeQuery(
            $schema,
            is_string($query) ? $query : '',
            is_array($variables) ? $variables : null,
            is_string($operationName) ? $operationName : null,
            Craft::$app->getConfig()->getGeneral()->devMode,
        );

        $this->response->getHeaders()->set('Cache-Control', 'no-store');

        return $this->asJson($result);
    }
}
