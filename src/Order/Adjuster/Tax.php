<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Adjuster;

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Commerce\Order\Adjuster\Contracts\AdjusterInterface;
use CraftCms\Commerce\Order\Adjuster\Contracts\RemovesIncludedTaxInterface;
use CraftCms\Commerce\Order\Data\OrderAdjustment;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Store\Exceptions\StoreNotFoundException;
use CraftCms\Commerce\Tax\Contracts\TaxIdValidatorInterface;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;
use CraftCms\Commerce\Tax\Data\TaxAddressZone;
use CraftCms\Commerce\Tax\Data\TaxRate;
use CraftCms\Commerce\Tax\Models\TaxRate as TaxRateRecord;
use CraftCms\Commerce\Tax\TaxRates;
use CraftCms\Commerce\Tax\VatValidator\Eu;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

use Illuminate\Support\Facades\Log;
use Money\Teller;
use function CraftCms\Cms\t;
use function in_array;

/**
 * Tax Adjustments
 */
class Tax implements AdjusterInterface, RemovesIncludedTaxInterface
{
    public const ADJUSTMENT_TYPE = 'tax';

    private Order $_order;

    private ?Address $_address = null;

    /**
     * @var Collection<TaxRate>
     */
    private Collection $_taxRates;

    private bool $_isEstimated = false;

    /**
     * Tax ID validation results by tax ID and validators, so a recalculation checks each ID once.
     *
     * @var array<string, bool>
     */
    private array $_validTaxIds = [];

    #[\Override]
    public function adjust(Order $order): array
    {
        $this->_order = $order;
        $this->_address = $this->_getTaxAddress();
        $this->_taxRates = $this->getTaxRates($order->storeId);

        return $this->_adjustInternal();
    }

    #[\Override]
    public function removeIncludedTax(Order $order, IncludedTaxRemoval $removal): void
    {
        $this->_order = $order;
        $this->_address = $this->_getTaxAddress();

        foreach ($this->getTaxRates($order->storeId) as $taxRate) {
            if (!$taxRate->enabled || !$taxRate->include) {
                continue;
            }

            $zoneMatches = $this->_zoneMatches($taxRate);
            $removeIncluded = !$zoneMatches && $taxRate->removeIncluded;
            $removeDueToTaxId = $zoneMatches && $taxRate->removeVatIncluded && $this->_hasValidTaxId($taxRate);

            if (!$removeIncluded && !$removeDueToTaxId) {
                continue;
            }

            if (in_array($taxRate->taxable, TaxRateRecord::ORDER_TAXABALES, false)) {
                // Order-level rates tax every line item, whatever its tax category.
                foreach ($order->getLineItems() as $item) {
                    if ($taxRate->taxable === TaxRateRecord::TAXABLE_ORDER_TOTAL_PRICE) {
                        $removal->addPriceRate($item, $taxRate->rate);
                    }
                    $removal->addShippingRate($item, $taxRate->rate);
                }
                $removal->orderShippingRate += $taxRate->rate;

                continue;
            }

            foreach ($order->getLineItems() as $item) {
                if ($item->taxCategoryId != $taxRate->taxCategoryId) {
                    continue;
                }

                if ($taxRate->taxable !== TaxRateRecord::TAXABLE_SHIPPING) {
                    $removal->addPriceRate($item, $taxRate->rate);
                }

                if (in_array($taxRate->taxable, [TaxRateRecord::TAXABLE_SHIPPING, TaxRateRecord::TAXABLE_PRICE_SHIPPING], true)) {
                    $removal->addShippingRate($item, $taxRate->rate);
                }
            }
        }
    }

    private function _adjustInternal(): array
    {
        $adjustments = [];

        foreach ($this->_taxRates as $rate) {
            if (!$rate->enabled) {
                continue;
            }
            $newAdjustments = $this->_getAdjustments($rate);
            if ($newAdjustments) {
                $adjustments[] = $newAdjustments;
            }
        }

        if ($adjustments) {
            $adjustments = array_merge(...$adjustments);
        }

        return $adjustments;
    }

    /**
     * @return OrderAdjustment[]
     */
    private function _getAdjustments(TaxRate $taxRate): array
    {
        $adjustments = [];
        $zoneMatches = $this->_zoneMatches($taxRate);

        // Included tax that doesn't apply was already taken out of the prices by removeIncludedTax().
        if (!$zoneMatches || $this->_hasValidTaxId($taxRate)) {
            return [];
        }

        // We have taxes to add!

        // Is this an order level tax rate?
        if (in_array($taxRate->taxable, TaxRateRecord::ORDER_TAXABALES, false)) {
            $allItemsTaxFree = true;
            foreach ($this->_order->getLineItems() as $item) {
                if ($item->getIsTaxable()) {
                    $allItemsTaxFree = false;
                }
            }

            // Will not have any taxes, even for order level taxes.
            if ($allItemsTaxFree) {
                return [];
            }

            $orderTaxableAmount = 0;

            if ($taxRate->taxable === TaxRateRecord::TAXABLE_ORDER_TOTAL_PRICE) {
                $orderTaxableAmount = $this->_getOrderTotalTaxablePrice($this->_order);
            }

            if ($taxRate->taxable === TaxRateRecord::TAXABLE_ORDER_TOTAL_SHIPPING) {
                $orderTaxableAmount = $this->_order->getTotalShippingCost();
            }

            $orderTax = $this->_getTaxAmount($orderTaxableAmount, $taxRate->rate, $taxRate->include);

            $adjustment = $this->_createAdjustment($taxRate);
            $adjustment->amount = $orderTax;

            if ($taxRate->include) {
                $adjustment->included = true;
            }

            return [$adjustment];
        }

        // not an order level tax rate, create line item adjustments.
        foreach ($this->_order->getLineItems() as $item) {
            if ($item->taxCategoryId == $taxRate->taxCategoryId && $item->getIsTaxable()) {
                if ($taxRate->taxable == TaxRateRecord::TAXABLE_PURCHASABLE) {
                    // salePrice + (discount / qty), since discount amounts are negative
                    $purchasableAmount = $this->_getTeller()->add(
                        $item->salePrice,
                        $this->_getTeller()->divide(
                            $item->getDiscount(),
                            $item->qty
                        )
                    );
                    $purchasableTax = $this->_getTaxAmount((float)$purchasableAmount, $taxRate->rate, $taxRate->include);
                    $itemTax = (float)$this->_getTeller()->multiply($purchasableTax, $item->qty); //already rounded
                } else {
                    $taxableAmount = $item->getTaxableSubtotal($taxRate->taxable);
                    $itemTax = $this->_getTaxAmount($taxableAmount, $taxRate->rate, $taxRate->include);
                }

                $adjustment = $this->_createAdjustment($taxRate);
                $adjustment->amount = $itemTax;
                $adjustment->setLineItem($item);

                if ($taxRate->include) {
                    $adjustment->included = true;
                }

                $adjustments[] = $adjustment;
            }
        }

        return $adjustments;
    }

    /**
     * @throws StoreNotFoundException
     * @throws \RuntimeException
     */
    protected function getTaxRates(?int $storeId = null): Collection
    {
        return app(TaxRates::class)->getAllEnabledTaxRates($storeId);
    }

    private function _getTaxAmount($taxableAmount, $rate, $included): float
    {
        $teller = $this->_getTeller();
        if (!$included) {
            $incTax = $teller->multiply($taxableAmount, (1 + $rate));
            $tax = $teller->subtract($incTax, $taxableAmount);
        } else {
            $exTax = $teller->divide($taxableAmount, (1 + $rate));
            $tax = $teller->subtract($taxableAmount, $exTax);
        }

        return (float)$tax;
    }

    private function _zoneMatches(TaxRate $taxRate): bool
    {
        return $taxRate->getIsEverywhere() || ($taxRate->getTaxZone() && $this->_matchAddress($taxRate->getTaxZone()));
    }

    /**
     * Whether the rate's zone matches and its tax ID validators accept the tax address's organization tax ID.
     */
    private function _hasValidTaxId(TaxRate $taxRate): bool
    {
        if (!$taxRate->hasTaxIdValidators() || !$this->_zoneMatches($taxRate)) {
            return false;
        }

        $validators = $taxRate->getSelectedEnabledTaxIdValidators();
        $key = ($this->_address->organizationTaxId ?? '') . ':' . implode(',', array_map(fn($validator) => $validator::class, $validators));

        return $this->_validTaxIds[$key] ??= $this->organizationTaxIdIsValidTaxId($validators);
    }

    private function _matchAddress(TaxAddressZone $zone): bool
    {
        //when having no address check default tax zones only
        if (!$this->_address) {
            return $zone->default;
        }

        return $zone->getCondition()->matchElement($this->_address);
    }

    private function organizationTaxIdIsValidTaxId(array $validators): bool
    {
        if (!$this->_address) {
            return false;
        }
        if (!$this->_address->organizationTaxId) {
            return false;
        }

        if (!$this->_address->getCountryCode()) {
            return false;
        }

        $validOrganizationTaxId = Cache::has('commerce:validVatId:' . $this->_address->organizationTaxId);

        // If we do not have a valid VAT ID in cache, see if we can get one from the API
        if (!$validOrganizationTaxId) {
            $validOrganizationTaxId = $this->validateTaxIdNumber($this->_address->organizationTaxId, $validators);
        }

        if ($validOrganizationTaxId) {
            Cache::forever('commerce:validVatId:' . $this->_address->organizationTaxId, '1');
            return true;
        }

        Cache::forget('commerce:validVatId:' . $this->_address->organizationTaxId);
        return false;
    }

    #[\Deprecated(message: 'in 5.3.0. Use `validateTaxIdNumber()` instead, passing the validators you want to check the ID with.')]
    protected function validateVatNumber(string $businessVatId): bool
    {
        $oldValidator = [new Eu()];
        return $this->validateTaxIdNumber($businessVatId, $oldValidator);
    }

    /**
     * @param TaxIdValidatorInterface[] $validators
     */
    protected function validateTaxIdNumber(string $organizationTaxId, array $validators = []): bool
    {
        try {
            foreach ($validators as $validator) {
                if ($validator->validate($organizationTaxId)) {
                    return true;
                }
            }
        } catch (Exception $e) {
            Log::error('Communication with VAT API failed: ' . $e->getMessage());

            return false;
        }

        return false;
    }

    private function _createAdjustment(TaxRate $rate): OrderAdjustment
    {
        $adjustment = new OrderAdjustment();
        $adjustment->type = self::ADJUSTMENT_TYPE;
        $adjustment->name = t($rate->name, category: 'site');
        $adjustment->description = $rate->rate * 100 . '%';
        $adjustment->setOrder($this->_order);
        $adjustment->isEstimated = $this->_isEstimated;
        $adjustment->sourceSnapshot = $rate->toArray();

        return $adjustment;
    }

    /**
     * Returns the total price of the order, minus any tax adjustments.
     */
    private function _getOrderTotalTaxablePrice(Order $order): float
    {
        $itemTotal = $order->getItemSubtotal();

        $allNonIncludedAdjustmentsTotal = $order->getAdjustmentsTotal();
        $taxAdjustments = $order->getTotalTax();
        $includedTaxAdjustments = $order->getTotalTaxIncluded();

        $totals = (float)$this->_getTeller()->add($itemTotal, $allNonIncludedAdjustmentsTotal);
        $adjustments = (float)$this->_getTeller()->add($taxAdjustments, $includedTaxAdjustments);

        return (float)$this->_getTeller()->subtract(
            $totals,
            $adjustments
        );
    }

    private function _getTaxAddress(): ?Address
    {
        $this->_isEstimated = false;
        if (!$this->_order->getStore()->getUseBillingAddressForTax()) {
            $address = $this->_order->getShippingAddress();
            if (!$address) {
                $address = $this->_order->getEstimatedShippingAddress();
                $this->_isEstimated = true;
            }
        } else {
            $address = $this->_order->getBillingAddress();
            if (!$address) {
                $address = $this->_order->getEstimatedBillingAddress();
                $this->_isEstimated = true;
            }
        }

        return $address;
    }

    /**
     * @throws \RuntimeException
     */
    private function _getTeller(): Teller
    {
        return app(Currencies::class)->getTeller($this->_order->currency);
    }
}
