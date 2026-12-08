<?php

namespace App\Enums;

/** whatsapp_accounts.status */
enum WhatsappAccountStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Active = 'active';
    case Disconnected = 'disconnected';
    case Restricted = 'restricted';
    case Banned = 'banned';
}
