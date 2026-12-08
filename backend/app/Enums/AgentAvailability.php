<?php

namespace App\Enums;

/** agents.availability */
enum AgentAvailability: string
{
    use EnumValues;

    case Online = 'online';
    case Away = 'away';
    case Offline = 'offline';
}
