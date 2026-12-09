<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Inbox में कुछ बदला (नया message, status, assignment, note…) — Reverb से उन्हीं को जो वह chat देख सकते हैं।
 * Payload में सिर्फ़ ids / type; message text या contact details नहीं।
 */
class InboxUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param  list<string>  $channels  InboxChannels names */
    public function __construct(
        public readonly array $channels,
        public readonly string $type,
        public readonly string $conversationId,
        public readonly ?int $messageId = null,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $name) => new PrivateChannel($name), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'inbox.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return array_filter([
            'type' => $this->type,
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
        ], fn ($v) => $v !== null);
    }
}
