<?php

namespace App\Enums;

/** messages.status */
enum MessageStatus: string
{
    use EnumValues;

    case Queued = 'queued';          // हमारी queue में, अभी WhatsApp को नहीं भेजा
    case Accepted = 'accepted';      // Cloud API ने request ली (wamid मिला) — "sent" webhook से ही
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
            self::Accepted => 1,
            self::Sent => 2,
            self::Delivered => 3,
            self::Read => 4,
            self::Failed => 5,
            self::Received => 0,
        };
    }

    public function canAdvanceTo(self $next): bool
    {
        // read के बाद failed नहीं (Meta कभी-कभी देर से failed भेजता है जब message पहुँच चुका)
        return $next->rank() > $this->rank() && ! ($next === self::Failed && $this->rank() >= self::Delivered->rank());
    }
}
