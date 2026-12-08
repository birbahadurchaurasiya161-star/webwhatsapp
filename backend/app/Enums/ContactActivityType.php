<?php

namespace App\Enums;

/** contact_activities.type */
enum ContactActivityType: string
{
    use EnumValues;

    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case Imported = 'imported';
    case LeadConverted = 'lead_converted';
}
