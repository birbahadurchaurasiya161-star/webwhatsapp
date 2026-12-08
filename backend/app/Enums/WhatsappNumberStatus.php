<?php

namespace App\Enums;

/** whatsapp_numbers.status */
enum WhatsappNumberStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Connected = 'connected';
    case Flagged = 'flagged';
    case Restricted = 'restricted';
    case Disconnected = 'disconnected';
}
