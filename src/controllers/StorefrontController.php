<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\controllers;

use Craft;
use craft\commerce\helpers\Gql as GqlHelper;
use yii\web\Response;

/**
 * Runs the storefront cart API for the current session, for front ends that use Craft’s session rather than OAuth.
 *
 * Unlike Craft’s `/api` endpoint, requests are made as the signed-in user and need a CSRF token.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 * @deprecated in 5.8.0. Use Craft’s `graphql/api` action with the `statefulDomains` config setting instead.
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

        Craft::$app->getDeprecator()->log(
            'commerce/storefront/graphql',
            'The `commerce/storefront/graphql` action is deprecated. Send storefront GraphQL requests to Craft’s `graphql/api` action, and add the front end’s domain to the `statefulDomains` config setting.',
            __FILE__,
            __LINE__,
        );

        $query = $this->request->getBodyParam('query');
        $variables = $this->request->getBodyParam('variables');
        $operationName = $this->request->getBodyParam('operationName');

        $result = Craft::$app->getGql()->executeQuery(
            GqlHelper::storefrontSchema(Craft::$app->getUser()->getIdentity()),
            is_string($query) ? $query : '',
            is_array($variables) ? $variables : null,
            is_string($operationName) ? $operationName : null,
            Craft::$app->getConfig()->getGeneral()->devMode,
        );

        $this->response->getHeaders()->set('Cache-Control', 'no-store');

        return $this->asJson($result);
    }
}
