<?php

namespace App\Enums;

/** messages.status */
enum MessageStatus: string
{
    use EnumValues;

    case Queued = 'queued';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Received = 'received';
}
