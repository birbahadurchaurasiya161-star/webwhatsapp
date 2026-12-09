<?php

namespace App\Enums;

/** subscription_orders.status */
enum OrderStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Paid = 'paid';
    case Canceled = 'canceled';
    case Expired = 'expired';
}
