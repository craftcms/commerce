<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace  craft\commerce\elements\conditions\orders;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\commerce\elements\db\OrderQuery;
use craft\commerce\elements\Order;
use craft\commerce\Plugin;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use yii\base\InvalidConfigException;
use yii\db\Expression;

/**
 * Customer Condition Rule
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.2.0
 * @todo Switch parent class to `BaseElementSelectConditionRule` in Commerce 6.0 once it supports negative matching (it currently lacks `OPERATOR_NOT_IN` support that this rule needs)
 */
class CustomerConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    /**
     * @var bool Whether the rule only matches when the customer is signed in. Only used by gateway conditions.
     * @since 5.7.10
     */
    public bool $requireSignedIn = false;

    /**
     * @inheritdoc
     */
    protected bool $reloadOnOperatorChange = true;

    /**
     * @inheritdoc
     */
    public function getLabel(): string
    {
        return Craft::t('commerce', 'Customer');
    }

    /**
     * @return array
     * @deprecated in 4.3.1.
     */
    protected function options(): array
    {
        return User::find()
            ->status(null)
            ->limit(null)
            ->indexBy('id')
            ->collect()
            ->map(fn(User $customer) => $customer->fullName ? sprintf('%s (%s)', $customer->fullName, $customer->email) : $customer->email)
            ->all();
    }

    /**
     * @inheritDoc
     */
    protected function inputHtml(): string
    {
        $users = User::find()->status(null)->limit(null)->id($this->values)->all();

        $html = Cp::elementSelectHtml([
            'name' => 'values',
            'elements' => $users,
            'elementType' => User::class,
            'sources' => null,
            'criteria' => null,
            'condition' => null,
            'single' => false,
        ]);

        if (!$this->_usesSignedInSetting()) {
            return $html;
        }

        // Stack the setting under the customer selection
        return Html::tag('div', $html . Cp::lightswitchFieldHtml([
            'id' => 'requireSignedIn',
            'name' => 'requireSignedIn',
            'label' => Craft::t('commerce', 'Must be signed in'),
            'on' => $this->requireSignedIn,
        ]), ['class' => 'flex-grow']);
    }

    /**
     * @inheritdoc
     */
    public function getConfig(): array
    {
        $config = parent::getConfig();

        if ($this->_usesSignedInSetting()) {
            $config['requireSignedIn'] = $this->requireSignedIn;
        }

        return $config;
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        return array_merge(parent::defineRules(), [
            [['requireSignedIn'], 'boolean'],
        ]);
    }

    /**
     * @inheritdoc
     */
    public function getExclusiveQueryParams(): array
    {
        return ['customerId'];
    }

    /**
     * @throws InvalidConfigException
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var OrderQuery $query */
        $paramValue = $this->paramValue();
        if ($this->operator === self::OPERATOR_NOT_IN) {
            // Account for the fact the querying using a combination of `not` and `in` doesn't match `null` in the column
            $query->andWhere(Db::parseParam(new Expression('coalesce([[commerce_orders.customerId]], -1)'), $paramValue));
        } else {
            $query->customerId($paramValue);
        }
    }

    /**
     * @throws InvalidConfigException
     */
    public function matchElement(ElementInterface $element): bool
    {
        /** @var Order $element */
        $customerId = $element->getCustomerId();

        // A guest can make any user a cart’s customer by entering their email address
        if (
            $customerId &&
            $this->requireSignedIn &&
            $this->_usesSignedInSetting() &&
            !$element->isCompleted &&
            !Plugin::getInstance()->getCustomers()->isCurrentRequestForCustomer($customerId)
        ) {
            return false;
        }

        return $this->matchValue((string)$customerId);
    }

    /**
     * Returns whether the “Must be signed in” setting applies, which is only the case for gateway conditions using the “is one of” operator.
     */
    private function _usesSignedInSetting(): bool
    {
        return $this->operator === self::OPERATOR_IN && $this->getCondition() instanceof GatewayOrderCondition;
    }
}
