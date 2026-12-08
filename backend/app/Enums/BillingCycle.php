<?php

namespace App\Enums;

/** subscriptions.billing_cycle */
enum BillingCycle: string
{
    use EnumValues;

    case Monthly = 'monthly';
    case Yearly = 'yearly';
}
