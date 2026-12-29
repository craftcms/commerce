<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Validation;

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Commerce\Payment\Currencies;
use Illuminate\Validation\Rule;

/**
 * The per-attribute rules for {@see \CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder}. Checks that span
 * several attributes, such as the line items, live on the element's `afterValidate()`.
 *
 * Only the blank draft that “New purchase order” creates (the essentials scenario) may skip the supplier,
 * destination, currency and items, so a programmatic save can't send an incomplete order.
 */
class PurchaseOrderRules extends ElementRules
{
    public function rules(): array
    {
        $rules = parent::rules();

        $rules['supplierId'] = Rule::when($this->inScenarios(self::SCENARIO_DEFAULT, self::SCENARIO_LIVE), ['required', 'integer']);
        $rules['destinationLocationId'] = Rule::when($this->inScenarios(self::SCENARIO_DEFAULT, self::SCENARIO_LIVE), ['required', 'integer']);
        $rules['currency'] = Rule::when($this->inScenarios(self::SCENARIO_DEFAULT, self::SCENARIO_LIVE), [
            'required',
            Rule::in(array_column(app(Currencies::class)->getAllCurrenciesList(), 'value')),
        ]);
        $rules['reference'] = ['nullable', 'string', 'max:255'];
        $rules['paymentTerms'] = ['nullable', 'string', 'max:255'];
        $rules['shippingCarrier'] = ['nullable', 'string', 'max:255'];
        $rules['trackingNumber'] = ['nullable', 'string', 'max:255'];
        $rules['supplierNote'] = ['nullable', 'string', 'max:65535'];
        $rules['shippingCost'] = ['numeric', 'min:0'];
        $rules['taxTotal'] = ['numeric', 'min:0'];

        return $rules;
    }
}
