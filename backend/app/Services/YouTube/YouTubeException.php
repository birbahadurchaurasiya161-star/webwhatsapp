<?php

namespace App\Services\YouTube;

use RuntimeException;

/** Google / YouTube API error — type से तय: quota (रुको), auth (reconnect), transient (retry), other */
class YouTubeException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'other', public readonly int $httpStatus = 0)
    {
        parent::__construct($message);
    }

    public static function quota(string $message): self
    {
        return new self($message, 'quota', 403);
    }

    public function isQuota(): bool
    {
        return $this->kind === 'quota';
    }

    public function isAuth(): bool
    {
        return $this->kind === 'auth';
    }

    public function isTransient(): bool
    {
        return $this->kind === 'transient';
    }
}
