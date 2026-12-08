<?php

namespace App\Enums;

/** tenant_users.status */
enum TenantUserStatus: string
{
    use EnumValues;

    case Invited = 'invited';
    case Active = 'active';
    case Suspended = 'suspended';
}
