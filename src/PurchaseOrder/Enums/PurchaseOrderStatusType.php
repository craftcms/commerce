<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Enums;

use CraftCms\Commerce\Base\EnumHelpersTrait;

use function CraftCms\Cms\t;

/**
 * A purchase order starts as a draft, becomes ordered once it's sent to the supplier (its items then show as
 * incoming at the destination), and moves to partial and received as deliveries are received. An ordered or
 * partially received purchase order can be closed, which cancels whatever is still outstanding.
 */
enum PurchaseOrderStatusType: string
{
    use EnumHelpersTrait;

    case DRAFT = 'draft';
    case ORDERED = 'ordered';
    case PARTIAL = 'partial';
    case RECEIVED = 'received';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => t('Draft', category: 'commerce'),
            self::ORDERED => t('Ordered', category: 'commerce'),
            self::PARTIAL => t('Partial', category: 'commerce'),
            self::RECEIVED => t('Received', category: 'commerce'),
            self::CLOSED => t('Closed', category: 'commerce'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'blue',
            self::ORDERED => 'yellow',
            self::PARTIAL => 'orange',
            self::RECEIVED => 'green',
            self::CLOSED => 'gray',
        };
    }
}
