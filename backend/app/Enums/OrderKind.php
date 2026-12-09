<?php

namespace App\Enums;

/** subscription_orders.kind */
enum OrderKind: string
{
    use EnumValues;

    case New = 'new';            // Free / trial / ख़त्म हुई subscription से paid plan
    case Upgrade = 'upgrade';    // चालू paid plan से बड़ा (credit के साथ)
    case Renewal = 'renewal';    // वही plan, अगली period
    case Downgrade = 'downgrade'; // period ख़त्म होने पर छोटे paid plan की पहली period
}
