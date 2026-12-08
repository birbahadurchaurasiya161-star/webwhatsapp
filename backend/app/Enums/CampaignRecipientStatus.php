<?php

namespace App\Enums;

/** campaign_recipients.status */
enum CampaignRecipientStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
