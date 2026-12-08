<?php

namespace App\Enums;

/** subscriptions.status */
enum SubscriptionStatus: string
{
    use EnumValues;

    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Canceled = 'canceled';
    case Expired = 'expired';
}
