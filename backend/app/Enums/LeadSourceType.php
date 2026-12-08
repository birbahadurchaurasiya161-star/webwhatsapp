<?php

namespace App\Enums;

/** lead_sources.type — source किस channel का है (dashboard widgets / report icons) */
enum LeadSourceType: string
{
    use EnumValues;

    case Whatsapp = 'whatsapp';
    case Website = 'website';
    case FacebookAds = 'facebook_ads';
    case Instagram = 'instagram';
    case GoogleAds = 'google_ads';
    case Youtube = 'youtube';
    case Import = 'import';
    case Api = 'api';
    case Manual = 'manual';
    case Other = 'other';
}
