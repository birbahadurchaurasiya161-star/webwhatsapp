<?php

namespace App\Services\WhatsApp;

use RuntimeException;

/**
 * Provider error — domain code सिर्फ़ kind देखता है, provider के codes नहीं:
 *  auth       → token बेकार / permission हटी → account "Needs reconnect"
 *  rate       → throughput / pair rate / API limit → backoff के साथ retry
 *  transient  → network / provider की अस्थायी गड़बड़ी → retry
 *  policy     → 24h window बंद, template समस्या, account locked / payment → retry नहीं, user को बताओ
 *  recipient  → number पर WhatsApp नहीं / user ने marketing रोकी → retry नहीं
 *  invalid    → गलत request (हमारी गलती) → retry नहीं, log
 *  config     → platform पर provider configure नहीं
 */
class WhatsAppProviderException extends RuntimeException
{
    public const AUTH = 'auth';

    public const RATE = 'rate';

    public const TRANSIENT = 'transient';

    public const POLICY = 'policy';

    public const RECIPIENT = 'recipient';

    public const INVALID = 'invalid';

    public const CONFIG = 'config';

    public function __construct(
        string $message,
        public readonly string $kind = self::INVALID,
        public readonly ?string $providerCode = null,
        public readonly ?string $details = null,
        public readonly int $httpStatus = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return in_array($this->kind, [self::RATE, self::TRANSIENT], true);
    }

    public function needsReconnect(): bool
    {
        return $this->kind === self::AUTH;
    }
}
