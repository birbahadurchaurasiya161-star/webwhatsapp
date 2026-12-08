<?php

namespace App\Enums;

/** integrations.status */
enum IntegrationStatus: string
{
    use EnumValues;

    case Active = 'active';
    case Error = 'error';
    case Disconnected = 'disconnected';
}
