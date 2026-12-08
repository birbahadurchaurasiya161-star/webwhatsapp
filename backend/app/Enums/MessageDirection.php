<?php

namespace App\Enums;

/** messages.direction */
enum MessageDirection: string
{
    use EnumValues;

    case Inbound = 'inbound';
    case Outbound = 'outbound';
}
