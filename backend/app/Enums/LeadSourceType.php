<?php

namespace App\Enums;

/** lead_sources.type */
enum LeadSourceType: string
{
    use EnumValues;

    case Whatsapp = 'whatsapp';
    case Website = 'website';
    case FacebookAds = 'facebook_ads';
    case Instagram = 'instagram';
    case Import = 'import';
    case Api = 'api';
    case Manual = 'manual';
    case Other = 'other';
}
