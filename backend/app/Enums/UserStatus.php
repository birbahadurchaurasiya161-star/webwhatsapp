<?php

namespace App\Enums;

/** users.status */
enum UserStatus: string
{
    use EnumValues;

    case Active = 'active';
    case Disabled = 'disabled';
}
