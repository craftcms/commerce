<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Data;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Support\Url;
use CraftCms\Commerce\Database\Table;
use DateTime;
use Illuminate\Validation\Rule;

/**
 * A company that the store buys stock from. Purchase orders are placed with a supplier.
 */
class Supplier extends Component
{
    public ?int $id = null;

    public string $name = '';

    public ?string $contactName = null;

    public ?string $email = null;

    public ?string $phone = null;

    public ?string $address = null;

    /**
     * The ISO currency code the supplier invoices in. New purchase orders default to it.
     */
    public ?string $currency = null;

    /**
     * Payment terms agreed with the supplier, such as “Net 30”. New purchase orders default to them.
     */
    public ?string $paymentTerms = null;

    /**
     * The carrier the supplier usually ships with. Purchase orders ordered without a carrier use it.
     */
    public ?string $shippingCarrier = null;

    /**
     * How many days the supplier usually takes to deliver. Purchase orders ordered without an expected delivery date
     * are expected this many days later.
     */
    public ?int $leadTimeDays = null;

    public ?string $notes = null;

    public ?string $uid = null;

    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;

    public ?DateTime $dateDeleted = null;

    public function __toString(): string
    {
        return $this->name;
    }

    public function getCpEditUrl(): string
    {
        return Url::cpUrl('commerce/inventory/purchase-orders/suppliers/' . $this->id);
    }

    #[\Override]
    public function getRules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(Table::SUPPLIERS, 'name')->ignore($this->id)->whereNull('dateDeleted'),
            ],
            'email' => ['nullable', 'email', 'max:255'],
            'contactName' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'paymentTerms' => ['nullable', 'string', 'max:255'],
            'shippingCarrier' => ['nullable', 'string', 'max:255'],
            'leadTimeDays' => ['nullable', 'integer', 'min:0', 'max:365'],
        ];
    }
}
