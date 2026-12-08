<?php

namespace App\Enums;

/** tenants.status */
enum TenantStatus: string
{
    use EnumValues;

    case Trialing = 'trialing';
    case Active = 'active';
    case Suspended = 'suspended';
    case Canceled = 'canceled';
}
