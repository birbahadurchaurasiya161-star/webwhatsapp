<?php

namespace App\Enums;

/** whatsapp_numbers.quality_rating */
enum QualityRating: string
{
    use EnumValues;

    case Green = 'green';
    case Yellow = 'yellow';
    case Red = 'red';
    case Unknown = 'unknown';
}
