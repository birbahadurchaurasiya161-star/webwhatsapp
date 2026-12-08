<?php

namespace App\Enums;

/** messages.pricing_category */
enum PricingCategory: string
{
    use EnumValues;

    case Marketing = 'marketing';
    case Utility = 'utility';
    case Authentication = 'authentication';
    case Service = 'service';
}
