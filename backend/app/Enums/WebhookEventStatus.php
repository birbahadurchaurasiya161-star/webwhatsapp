<?php

namespace App\Enums;

/** webhook_events.status */
enum WebhookEventStatus: string
{
    use EnumValues;

    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';
    case Ignored = 'ignored';
}
