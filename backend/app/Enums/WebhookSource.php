<?php

namespace App\Enums;

/** webhook_events.source */
enum WebhookSource: string
{
    use EnumValues;

    case Meta = 'meta';
    case Razorpay = 'razorpay';
    case Stripe = 'stripe';
    case Integration = 'integration';
}
