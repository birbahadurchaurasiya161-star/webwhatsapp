<?php

namespace App\Enums;

/**
 * हर enum में values() — validation rules और seeders में काम आता है:
 * Rule::in(ContactOptInStatus::values())
 */
trait EnumValues
{
    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
