<?php

namespace App\Enums;

/** contacts.opt_in_status */
enum OptInStatus: string
{
    use EnumValues;

    case OptedIn = 'opted_in';
    case OptedOut = 'opted_out';
    case Unknown = 'unknown';
}
