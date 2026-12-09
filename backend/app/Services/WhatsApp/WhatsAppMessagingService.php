<?php

namespace App\Services\WhatsApp;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\OptInStatus;
use App\Enums\WhatsappAccountStatus;
use App\Enums\WhatsappNumberStatus;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Campaigns\CampaignTracker;
use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\Data\OutboundMessage;
use App\Support\Inbox\InboxBroadcaster;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp messages भेजना (Cloud API) — current tenant में।
 *
 *  sendText / sendMedia   नियम जाँचो → message "queued" (DB) → SendWhatsAppMessage job
 *  deliver (job)          media upload → POST /{phone_number_id}/messages → wamid → "accepted"
 *                         sent / delivered / read / failed सिर्फ़ Meta webhooks से (कोई नकली status नहीं)
 *
 * Conversation rules (Meta):
 *  - Free-form (text / media) सिर्फ़ customer के आख़िरी message से 24 घंटे तक (customer service window)।
 *    window बंद → सिर्फ़ approved template (Templates module — अलग)।
 *  - Customer ने opt-out किया → कुछ नहीं भेजते।
 *  - हमेशा उसी business number से जिस पर customer ने लिखा (window number-wise होती है)।
 */
class WhatsAppMessagingService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly WhatsAppApiLogger $logger,
        private readonly WhatsAppWebhookProcessor $statuses,
        private readonly WhatsAppConnectionService $connections,
        private readonly WhatsAppTemplateService $templates,
    ) {}

    public function windowOpen(Conversation $conversation): bool
    {
        return $conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture();
    }

    /** भेज सकते हैं? नहीं तो साफ़ कारण (UI composer के ऊपर)। null = हाँ */
    /** $template = true: 24-घंटे window लागू नहीं (approved template window के बाहर भी भेजा जा सकता है) */
    public function blockedReason(Conversation $conversation, bool $template = false): ?string
    {
        $number = $conversation->whatsappNumber;
        $account = $number?->account;

        return match (true) {
            ! $number || $number->trashed() || $number->status === WhatsappNumberStatus::Disconnected => 'This WhatsApp number is no longer connected. Reconnect it in Integrations to reply.',
            ! $account || ! $account->access_token => 'WhatsApp is disconnected for this number. Reconnect it in Integrations.',
            ! $this->providers->for($account)->isConfigured() => 'WhatsApp is not configured on this platform yet (Meta app ID / secret missing). Please contact support.',
            $account->status === WhatsappAccountStatus::Error => 'WhatsApp needs to be reconnected (the access token stopped working). Go to Integrations → Reconnect.',
            in_array($account->status, [WhatsappAccountStatus::Restricted, WhatsappAccountStatus::Banned], true) => 'Meta has restricted this WhatsApp Business Account, so messages cannot be sent.',
            $conversation->contact?->opt_in_status === OptInStatus::OptedOut => 'This contact opted out of WhatsApp messages.',
            ! $template && ! $this->windowOpen($conversation) => 'The 24-hour customer service window is closed. WhatsApp only allows an approved template message until the customer writes again.',
            default => null,
        };
    }

    /** $by = null → system / automation (payload['automation'] में कौन) */
    public function sendText(Conversation $conversation, ?User $by, string $text, ?Message $replyTo = null, array $meta = []): Message
    {
        $this->assertCanSend($conversation);

        return $this->queue($conversation, $by, [
            'type' => MessageType::Text,
            'body' => $text,
            'reply_to_message_id' => $replyTo?->id,
            ...($meta ? ['payload' => $meta] : []),
        ]);
    }

    public function sendMedia(Conversation $conversation, User $by, UploadedFile $file, ?string $caption = null, ?Message $replyTo = null): Message
    {
        $this->assertCanSend($conversation);
        [$type, $mime] = $this->validateMedia($file);

        $ext = $file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin';
        $path = $file->storeAs("whatsapp/{$conversation->tenant_id}/outbound", Str::ulid()->toBase32().'.'.strtolower($ext), config('whatsapp.media.disk'));
        if (! $path) {
            throw ValidationException::withMessages(['file' => 'The file could not be saved. Please try again.']);
        }

        // Caption सिर्फ़ image / video / document पर (audio / sticker पर Meta नहीं लेता)
        $caption = in_array($type, ['image', 'video', 'document'], true) && filled($caption) ? $caption : null;

        return $this->queue($conversation, $by, [
            'type' => MessageType::from($type),
            'body' => $caption,
            'media_path' => $path,
            'media_mime_type' => $mime,
            'media_size' => $file->getSize(),
            'payload' => ['filename' => $this->safeFilename($file->getClientOriginalName(), $ext)],
            'reply_to_message_id' => $replyTo?->id,
        ]);
    }

    /**
     * Approved template — window बंद हो तब भी (Meta नियम)। Header media हो तो file ज़रूरी।
     *
     * @param  array{header_text?: string|null, body?: list<string>, buttons?: array<int|string, string>}  $values
     */
    /** $extra: campaign_id (campaign message), delay (seconds — campaign sending queue की रफ़्तार) */
    public function sendTemplate(Conversation $conversation, ?User $by, WhatsappTemplate $template, array $values, ?UploadedFile $headerFile = null, array $meta = [], array $extra = []): Message
    {
        $this->assertCanSend($conversation, template: true);
        if ($template->whatsapp_account_id !== $conversation->whatsappNumber->whatsapp_account_id) {
            throw ValidationException::withMessages(['template' => 'This template belongs to a different WhatsApp Business Account than this chat’s number.']);
        }

        $prepared = $this->templates->prepareSend($template, $values, $headerFile !== null);
        $media = [];
        if (in_array($prepared['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && $headerFile) {
            [$type, $mime] = $this->validateMedia($headerFile);
            if ($type !== strtolower($prepared['header_format'])) {
                throw ValidationException::withMessages(['header_file' => 'This template needs a '.strtolower($prepared['header_format']).' header, not a '.$type.'.']);
            }
            $ext = $headerFile->guessExtension() ?: 'bin';
            $media = [
                'media_path' => $headerFile->storeAs("whatsapp/{$conversation->tenant_id}/outbound", Str::ulid()->toBase32().'.'.strtolower($ext), config('whatsapp.media.disk')),
                'media_mime_type' => $mime,
                'media_size' => $headerFile->getSize(),
            ];
        }

        return $this->queue($conversation, $by, [
            'type' => MessageType::Template,
            'template_id' => $template->id,
            'campaign_id' => $extra['campaign_id'] ?? null,
            'body' => $prepared['body'],
            ...$media,
            'payload' => [
                'template' => ['name' => $template->name, 'language' => $template->language, 'category' => $template->category],
                'header' => $prepared['header'],
                'header_format' => $prepared['header_format'],
                'footer' => $prepared['footer'],
                'buttons' => $prepared['buttons'],
                'components' => $prepared['components'],
                'filename' => isset($media['media_path']) ? $this->safeFilename($headerFile->getClientOriginalName(), $headerFile->guessExtension() ?: 'bin') : null,
                ...$meta,
            ],
        ], (int) ($extra['delay'] ?? 0));
    }

    /**
     * नई chat (या पुरानी बंद window वाली) — contact + चुना हुआ business number + template।
     *
     * @param  array{header_text?: string|null, body?: list<string>, buttons?: array<int|string, string>}  $values
     */
    public function startWithTemplate(Contact $contact, WhatsappNumber $number, ?User $by, WhatsappTemplate $template, array $values, ?UploadedFile $headerFile = null, array $meta = [], array $extra = []): Message
    {
        if (! $contact->phone) {
            throw ValidationException::withMessages(['contact_id' => 'This contact has no phone number.']);
        }
        $conversation = Conversation::query()->where('contact_id', $contact->id)->where('whatsapp_number_id', $number->id)->latest('id')->first()
            ?? Conversation::create(['tenant_id' => $contact->tenant_id, 'contact_id' => $contact->id, 'whatsapp_number_id' => $number->id, 'status' => ConversationStatus::Open]);

        return $this->sendTemplate($conversation, $by, $template, $values, $headerFile, $meta, $extra);
    }

    /**
     * Job से: Cloud API को भेजो। Provider exception ऊपर जाता है (job तय करता है retry या fail)।
     */
    public function deliver(Message $message): void
    {
        if ($message->status !== MessageStatus::Queued || $message->wa_message_id) {
            return;   // पहले ही भेजा जा चुका (retry / दूसरा worker)
        }

        $conversation = $message->conversation()->with(['contact', 'whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])->first();
        if (! $conversation) {
            $this->markFailed($message, null, 'The conversation no longer exists.');

            return;
        }
        // Queue में रहते window बंद हुई / number हटा — API को भेजे बिना साफ़ कारण
        if ($reason = $this->blockedReason($conversation, template: $message->type === MessageType::Template)) {
            $this->markFailed($message, null, $reason);

            return;
        }

        $number = $conversation->whatsappNumber;
        $provider = $this->providers->for($number);
        $to = $conversation->contact->wa_id ?: ltrim((string) $conversation->contact->phone, '+');
        $replyTo = $message->reply_to_message_id ? Message::query()->whereKey($message->reply_to_message_id)->value('wa_message_id') : null;

        $result = $this->logger->during('send_message', $number->whatsapp_account_id, function () use ($message, $provider, $number, $to, $replyTo) {
            if ($message->type === MessageType::Text) {
                $outbound = OutboundMessage::text($to, (string) $message->body, (bool) preg_match('~https?://~i', (string) $message->body), $replyTo);
            } elseif ($message->type === MessageType::Template) {
                if ($message->media_path && ! $message->media_id) {
                    $this->uploadFor($message, $provider, $number);
                }
                $components = json_decode(str_replace('"__MEDIA_ID__"', json_encode((string) $message->media_id), (string) json_encode($message->payload['components'] ?? [])), true);
                $outbound = OutboundMessage::template($to, (string) $message->payload['template']['name'], (string) $message->payload['template']['language'], $components);
            } else {
                if (! $message->media_id) {
                    $this->uploadFor($message, $provider, $number);
                }
                $outbound = OutboundMessage::media($to, $message->type->value, (string) $message->media_id, $message->body ?: null,
                    $message->type === MessageType::Document ? ($message->payload['filename'] ?? null) : null, $replyTo);
            }

            return $provider->send($number, $outbound);
        });

        // Meta ने request ली — यह "sent" नहीं है; sent / delivered / read webhook से आएँगे
        $message->forceFill(['wa_message_id' => $result->providerMessageId, 'status' => MessageStatus::Accepted, 'error_code' => null, 'error_message' => null])->save();
        $this->statuses->applyRecordedStatuses($message);
        $this->broadcast($message, 'message.status');
    }

    public function markFailed(Message $message, ?string $code, string $reason, ?WhatsAppProviderException $e = null): void
    {
        $message->forceFill([
            'status' => MessageStatus::Failed,
            'failed_at' => now(),
            'error_code' => $code ? mb_substr($code, 0, 20) : null,
            'error_message' => mb_strimwidth($reason, 0, 500),
        ])->save();
        $this->broadcast($message, 'message.status');

        // Token रद्द → account "Needs reconnect" + email (एक बार)
        if ($e?->needsReconnect() && ($account = $message->whatsappNumber()->withTrashed()->first()?->account)) {
            $this->connections->markNeedsReconnect($account, $e->getMessage());
        }
    }

    /** @return array{0: string, 1: string} [whatsapp type, mime] */
    public function validateMedia(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'The file did not upload correctly. Please try again.']);
        }

        // Extension नहीं — file की असली bytes से MIME (finfo)
        $mime = strtolower((string) ((new \finfo(FILEINFO_MIME_TYPE))->file((string) $file->getRealPath()) ?: ''));
        $mime = match ($mime) {
            'audio/x-m4a', 'audio/m4a' => 'audio/mp4',
            'audio/mp3' => 'audio/mpeg',
            default => $mime,
        };

        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            $rule = config("whatsapp.media.{$type}");
            if (! in_array($mime, $rule['mimes'], true)) {
                continue;
            }
            if ($file->getSize() > $rule['max_bytes']) {
                throw ValidationException::withMessages(['file' => sprintf('WhatsApp allows %s files up to %s. This file is %s.', $type, $this->human($rule['max_bytes']), $this->human((int) $file->getSize()))]);
            }

            return [$type, $mime];
        }

        throw ValidationException::withMessages(['file' => 'WhatsApp does not support this file type. Send JPG/PNG images, MP4/3GP videos, AAC/AMR/MP3/M4A/OGG audio, WEBP stickers, or PDF, Word, Excel, PowerPoint and TXT documents.']);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function uploadFor(Message $message, Contracts\WhatsAppProvider $provider, WhatsappNumber $number): void
    {
        $disk = Storage::disk(config('whatsapp.media.disk'));
        if (! $message->media_path || ! $disk->exists($message->media_path)) {
            throw new WhatsAppProviderException('The file for this message is missing. Please send it again.', WhatsAppProviderException::INVALID);
        }
        $mediaId = $provider->uploadMedia($number, new MediaFile((string) $disk->get($message->media_path), (string) $message->media_mime_type, $message->payload['filename'] ?? null));
        $message->forceFill(['media_id' => $mediaId])->save();   // retry पर दोबारा upload नहीं
    }

    private function assertCanSend(Conversation $conversation, bool $template = false): void
    {
        $conversation->loadMissing(['contact', 'whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')]);
        if ($reason = $this->blockedReason($conversation, $template)) {
            throw ValidationException::withMessages(['message' => $reason]);
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function queue(Conversation $conversation, ?User $by, array $attributes, int $delay = 0): Message
    {
        $message = DB::transaction(function () use ($conversation, $by, $attributes) {
            $message = Message::create([
                'tenant_id' => $conversation->tenant_id,
                'conversation_id' => $conversation->id,
                'contact_id' => $conversation->contact_id,
                'whatsapp_number_id' => $conversation->whatsapp_number_id,
                'direction' => MessageDirection::Outbound,
                'status' => MessageStatus::Queued,
                'sent_by_user_id' => $by?->getKey(),
                ...$attributes,
            ]);

            $conversation->forceFill([
                'last_message_at' => now(),
                'last_message_preview' => mb_strimwidth($message->body ?? '['.$message->type->value.']', 0, 250, '…'),
                // Automation का भेजना team का जवाब नहीं — unread / first response वैसे ही
                'first_response_at' => $by ? ($conversation->first_response_at ?? now()) : $conversation->first_response_at,
                'unread_count' => $by ? 0 : (int) $conversation->unread_count,
                'status' => in_array($conversation->status, [ConversationStatus::Closed, ConversationStatus::Resolved], true) ? ConversationStatus::Open : $conversation->status,
            ])->save();

            return $message;
        });

        SendWhatsAppMessage::dispatch($message->tenant_id, $message->id)->delay($delay > 0 ? now()->addSeconds($delay) : null);
        $this->broadcast($message, 'message.sent');

        return $message;
    }

    private function broadcast(Message $message, string $type): void
    {
        if ($message->campaign_id) {
            app(CampaignTracker::class)->sync($message);   // campaign report / auto-pause
        }
        if ($conversation = Conversation::query()->find($message->conversation_id)) {
            app(InboxBroadcaster::class)->conversation($conversation, $type, $message->id);
        }
    }

    private function safeFilename(string $name, string $ext): string
    {
        $base = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', '_', pathinfo($name, PATHINFO_FILENAME)), ' ._') ?: 'file';

        return mb_substr($base, 0, 100).'.'.strtolower($ext);
    }

    private function human(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? round($bytes / 1024 / 1024, 1).' MB' : round($bytes / 1024).' KB';
    }
}
