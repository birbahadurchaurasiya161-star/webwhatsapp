<?php

namespace App\Enums;

/** campaign_recipients.status */
enum CampaignRecipientStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Queued = 'queued';      // message बना, Meta को भेजा जा रहा / Meta ने लिया (sent webhook बाकी)
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
