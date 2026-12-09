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

    /** Delivery क्रम — status webhooks गलत क्रम में आएँ तो भी पीछे न जाए (failed अंतिम) */
    public function rank(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
            self::Failed => 4,
            self::Received => 0,
        };
    }

    public function canAdvanceTo(self $next): bool
    {
        // read के बाद failed नहीं (Meta कभी-कभी देर से failed भेजता है जब message पहुँच चुका)
        return $next->rank() > $this->rank() && ! ($next === self::Failed && $this->rank() >= self::Delivered->rank());
    }
}
