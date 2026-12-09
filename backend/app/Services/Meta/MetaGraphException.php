<?php

namespace App\Services\Meta;

use RuntimeException;

/**
 * Graph API error — Meta के error code से तय होता है कि आगे क्या करना है:
 *  - auth error (190 / 102 / 10 / 200-299) → token बेकार या permission हटी → "Reconnect required"
 *  - transient (1, 2, 4, 17, 32, 341, 613, 80001…, HTTP 5xx) → queue job बाद में फिर कोशिश करे
 */
class MetaGraphException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $metaCode = null,
        public readonly ?int $subcode = null,
        public readonly int $httpStatus = 0,
    ) {
        parent::__construct($message);
    }

    public function isAuthError(): bool
    {
        return in_array($this->metaCode, [190, 102, 10], true)
            || ($this->metaCode !== null && $this->metaCode >= 200 && $this->metaCode <= 299);
    }

    public function isTransient(): bool
    {
        return $this->httpStatus >= 500
            || $this->httpStatus === 429
            || $this->httpStatus === 0
            || in_array($this->metaCode, [1, 2, 4, 17, 32, 341, 613, 80001, 80002, 80004, 80006], true);
    }
}
