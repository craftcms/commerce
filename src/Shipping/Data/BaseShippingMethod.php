<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Shipping\Data;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Json;
use CraftCms\Commerce\Customer\Conditions\ShippingMethodCustomerCondition;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Order\Conditions\ShippingMethodOrderCondition;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Shipping\Contracts\ShippingMethodInterface;
use CraftCms\Commerce\Shipping\Contracts\ShippingRuleInterface;
use CraftCms\Commerce\Store\Concerns\StoreTrait;
use CraftCms\Commerce\Store\Contracts\HasStoreInterface;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;
use DateTime;
use Illuminate\Support\Collection;

abstract class BaseShippingMethod extends Component implements ShippingMethodInterface, HasStoreInterface
{
    use StoreTrait;

    public ?int $id = null;

    public ?string $name = null;

    public ?string $handle = null;

    public ?string $icon = null;

    public ?string $color = null;

    public bool $enabled = true;

    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;

    private ?ShippingMethodOrderCondition $_orderCondition = null;

    private ?ShippingMethodCustomerCondition $_customerCondition = null;

    /**
     * @var array<string, ShippingRuleInterface|null>
     */
    private array $_matchingRuleByOrderNumber = [];

    public function getType(): string
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function getId(): ?int
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function getName(): string
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function getHandle(): string
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function getCpEditUrl(): string
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function getShippingRules(): Collection
    {
        return collect();
    }

    public function getIsEnabled(): bool
    {
        throw new \BadMethodCallException('Not implemented.');
    }

    public function setOrderCondition(ShippingMethodOrderCondition|string|array|null $condition): void
    {
        if (empty($condition)) {
            $this->_orderCondition = null;
            return;
        }

        if (is_string($condition)) {
            $condition = Json::decodeIfJson($condition);
        }

        if (!$condition instanceof ShippingMethodOrderCondition) {
            $condition['class'] = ShippingMethodOrderCondition::class;
            // Inject storeId so condition rules can call getCondition()->getStore() during init.
            if ($this->storeId !== null && !isset($condition['storeId'])) {
                $condition['storeId'] = $this->storeId;
            }
            $condition = Conditions::createCondition($condition);
        }
        $condition->forProjectConfig = false;

        /** @var ShippingMethodOrderCondition $condition */
        $this->_orderCondition = $condition;
    }

    public function getOrderCondition(): ShippingMethodOrderCondition
    {
        $condition = $this->_orderCondition ?? new ShippingMethodOrderCondition();
        $condition->mainTag = 'div';
        $condition->name = 'orderCondition';
        $condition->storeId = $this->storeId;

        return $condition;
    }

    public function setCustomerCondition(ShippingMethodCustomerCondition|string|array|null $condition): void
    {
        if (empty($condition)) {
            $this->_customerCondition = null;
            return;
        }

        if (is_string($condition)) {
            $condition = Json::decodeIfJson($condition);
        }

        if (!$condition instanceof ShippingMethodCustomerCondition) {
            $condition['class'] = ShippingMethodCustomerCondition::class;
            $condition = Conditions::createCondition($condition);
        }
        $condition->forProjectConfig = false;

        /** @var ShippingMethodCustomerCondition $condition */
        $this->_customerCondition = $condition;
    }

    public function getCustomerCondition(): ShippingMethodCustomerCondition
    {
        $condition = $this->_customerCondition ?? new ShippingMethodCustomerCondition();
        $condition->mainTag = 'div';
        $condition->name = 'customerCondition';

        return $condition;
    }

    public function matchOrder(Order $order): bool
    {
        if (!$this->getOrderCondition()->matchElement($order)) {
            return false;
        }

        $customer = $order->getCustomer();
        if (!$customer && !empty($this->getCustomerCondition()->getConditionRules()->getRules())) {
            return false;
        }

        if ($customer && !$this->getCustomerCondition()->matchElement($customer)) {
            return false;
        }

        if ($this->getMatchingShippingRule($order)) {
            return true;
        }

        return false;
    }

    public function getMatchingShippingRule(Order $order): ?ShippingRuleInterface
    {
        if (array_key_exists($order->number, $this->_matchingRuleByOrderNumber)) {
            return $this->_matchingRuleByOrderNumber[$order->number];
        }

        foreach ($this->getShippingRules() as $rule) {
            /** @var ShippingRuleInterface $rule */
            if ($rule->matchOrder($order)) {
                return $this->_matchingRuleByOrderNumber[$order->number] = $rule;
            }
        }

        return $this->_matchingRuleByOrderNumber[$order->number] = null;
    }

    /**
     * @return void
     */
    public function clearMatchingShippingRuleCache(): void
    {
        $this->_matchingRuleByOrderNumber = [];
    }

    public function getPriceForOrder(Order $order): float
    {
        $shippingRule = $this->getMatchingShippingRule($order);
        $lineItems = $order->getLineItems();

        if (!$shippingRule) {
            return 0;
        }

        $nonShippableItems = [];

        foreach ($lineItems as $item) {
            if ($item->getIsShippable()) {
                continue;
            }

            $nonShippableItems[$item->id] = $item->id;
        }

        if (count($lineItems) == count($nonShippableItems)) {
            return 0;
        }

        // Rules are entered in the same terms as prices. Total them as entered for the minimum and maximum rates, and
        // take out removed included tax per line item and per order, the way the Shipping adjuster does.
        // Round each amount the way the Shipping adjuster does, so the quote matches the charge.
        $removal = $order->getIncludedTaxRemoval();
        $teller = $order->getTeller();
        $currency = $order->getStore()->getCurrency();
        $minRate = Currency::round($shippingRule->getMinRate(), $currency);
        $maxRate = Currency::round($shippingRule->getMaxRate(), $currency);
        $amount = Currency::round($shippingRule->getBaseRate(), $currency);
        $netAmount = IncludedTaxRemoval::remove($amount, $removal->orderShippingRate, $teller);

        foreach ($order->getLineItems() as $item) {
            if ($item->getHasFreeShipping()) {
                continue;
            }

            if (!$item->getIsShippable()) {
                continue;
            }

            $percentageRate = $shippingRule->getPercentageRate($item->shippingCategoryId);
            $perItemRate = $shippingRule->getPerItemRate($item->shippingCategoryId);
            $weightRate = $shippingRule->getWeightRate($item->shippingCategoryId);

            $subtotal = $item->qty * ($item->getSalePrice() + $item->getIncludedTaxRemoved());
            $percentageAmount = $subtotal * $percentageRate;
            $perItemAmount = $item->qty * $perItemRate;
            $weightAmount = ($item->weight * $item->qty) * $weightRate;

            $itemAmount = Currency::round($percentageAmount + $perItemAmount + $weightAmount, $currency);
            $amount += $itemAmount;
            $netAmount += IncludedTaxRemoval::remove($itemAmount, $removal->shippingRate($item), $teller);
        }

        if ($amount < $minRate) {
            $netAmount += IncludedTaxRemoval::remove($minRate - $amount, $removal->orderShippingRate, $teller);
            $amount = $minRate;
        }

        if ($maxRate && $amount > $maxRate) {
            $netAmount += IncludedTaxRemoval::remove($maxRate - $amount, $removal->orderShippingRate, $teller);
        }

        return $netAmount;
    }
}
