<?php

namespace App\Services\WhatsApp\Data;

use InvalidArgumentException;

/**
 * भेजा जाने वाला message — provider-neutral।
 * content: type के हिसाब से (text: body/preview_url; template: name/language/components;
 * image|video|audio|document|sticker: media_id या link, caption, filename; reaction: message_id/emoji; interactive: as-is)
 */
final readonly class OutboundMessage
{
    public const TYPES = ['text', 'template', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts', 'interactive', 'reaction'];

    /** @param  array<string, mixed>  $content */
    public function __construct(
        public string $to,
        public string $type,
        public array $content,
        public ?string $replyToProviderId = null,
    ) {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unsupported WhatsApp message type [{$type}].");
        }
    }

    public static function text(string $to, string $body, bool $previewUrl = false, ?string $replyTo = null): self
    {
        return new self($to, 'text', ['body' => $body, 'preview_url' => $previewUrl], $replyTo);
    }

    /** @param  list<array<string, mixed>>  $components */
    public static function template(string $to, string $name, string $language, array $components = []): self
    {
        return new self($to, 'template', array_filter(['name' => $name, 'language' => ['code' => $language], 'components' => $components ?: null]));
    }

    public static function media(string $to, string $type, string $mediaId, ?string $caption = null, ?string $filename = null, ?string $replyTo = null): self
    {
        return new self($to, $type, array_filter(['id' => $mediaId, 'caption' => $caption, 'filename' => $filename]), $replyTo);
    }

    public static function reaction(string $to, string $messageId, string $emoji): self
    {
        return new self($to, 'reaction', ['message_id' => $messageId, 'emoji' => $emoji]);
    }
}
