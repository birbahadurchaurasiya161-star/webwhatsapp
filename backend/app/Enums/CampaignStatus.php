<?php

namespace App\Enums;

/** campaigns.status */
enum CampaignStatus: string
{
    use EnumValues;

    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Running = 'running';
    case Paused = 'paused';
    case Completed = 'completed';
    case Failed = 'failed';
    case Canceled = 'canceled';
}
