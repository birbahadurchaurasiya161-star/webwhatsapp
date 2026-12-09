<?php

namespace App\Services\WhatsApp;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\PricingCategory;
use App\Enums\WhatsappAccountStatus;
use App\Enums\WhatsappNumberStatus;
use App\Jobs\DownloadWhatsAppMedia;
use App\Jobs\RunAutomations;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageStatusEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Campaigns\CampaignTracker;
use App\Services\Contacts\ContactService;
use App\Services\WhatsApp\Events\AccountUpdated;
use App\Services\WhatsApp\Events\InboundMessage;
use App\Services\WhatsApp\Events\NumberUpdated;
use App\Services\WhatsApp\Events\StatusUpdate;
use App\Services\WhatsApp\Events\TemplateStatusChanged;
use App\Services\WhatsApp\Events\WebhookEvent;
use App\Support\Inbox\InboxBroadcaster;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Normalized WhatsApp webhook events → CRM data (current tenant के अंदर, job runAs से)।
 *
 * Idempotent:
 *   InboundMessage  messages.wa_message_id unique → दोबारा आए तो "duplicate"
 *   StatusUpdate    message_status_events (wa_message_id, status) unique → दोबारा आए तो कुछ नहीं बदलता;
 *                   status कभी पीछे नहीं जाता (MessageStatus::canAdvanceTo) — Meta का क्रम गलत हो तब भी
 */
class WhatsAppWebhookProcessor
{
    public function __construct(
        private readonly ContactService $contacts,
        private readonly CurrentTenant $current,
    ) {}

    /**
     * @param  list<WebhookEvent>  $events
     * @return array<string, int>
     */
    public function process(WhatsappAccount $account, ?WhatsappNumber $number, array $events): array
    {
        $summary = [];
        foreach ($events as $event) {
            $result = match (true) {
                $event instanceof InboundMessage && $number !== null => $this->inbound($number, $event),
                $event instanceof StatusUpdate => $this->status($event),
                $event instanceof TemplateStatusChanged => $this->template($account, $event),
                $event instanceof NumberUpdated => $this->number($account, $event),
                $event instanceof AccountUpdated => $this->account($account, $event),
                default => 'skipped',
            };
            $summary[$result] = ($summary[$result] ?? 0) + 1;
        }

        return $summary;
    }

    // ───────────────────────── incoming messages ─────────────────────────

    private function inbound(WhatsappNumber $number, InboundMessage $e): string
    {
        if (Message::withoutTenantScope()->where('wa_message_id', $e->providerMessageId)->exists()) {
            return 'duplicate';
        }

        // WhatsApp username वाले users (सिर्फ़ BSUID, phone नहीं) — contacts.phone ज़रूरी है, अभी support नहीं
        $phone = $e->fromWaId ? PhoneNumber::normalize('+'.$e->fromWaId) : null;
        if ($phone === null) {
            return 'skipped_no_phone';
        }

        try {
            DB::transaction(function () use ($number, $e, $phone) {
                $contact = $this->contactFor($phone, $e);
                $conversation = $this->conversationFor($contact, $number);
                [$type, $body] = $this->typeAndBody($e);

                $message = Message::create([
                    'tenant_id' => $number->tenant_id,
                    'conversation_id' => $conversation->id,
                    'contact_id' => $contact->id,
                    'whatsapp_number_id' => $number->id,
                    'direction' => MessageDirection::Inbound,
                    'type' => $type,
                    'body' => $body,
                    'payload' => $e->raw,
                    'media_id' => $e->media['id'] ?? null,      // file बाद में media API से (30 दिन तक)
                    'media_mime_type' => $e->media['mime_type'] ?? null,
                    'wa_message_id' => $e->providerMessageId,
                    'reply_to_message_id' => $e->contextMessageId ? Message::query()->where('wa_message_id', $e->contextMessageId)->value('id') : null,
                    'status' => MessageStatus::Received,
                    'sent_at' => $e->timestamp,
                ]);
                if ($message->media_id) {
                    DownloadWhatsAppMedia::dispatch($message->tenant_id, $message->id)->afterCommit();
                }
                // Automations (STOP / welcome / keyword / business hours) — commit के बाद queue में
                RunAutomations::dispatch($message->tenant_id, 'message', $message->id)->afterCommit();
                app(CampaignTracker::class)->reply($message);   // campaign "replied" गिनती

                // Conversation: पुराना (देर से आया) message preview / window को पीछे न ले जाए
                $at = $e->timestamp->toMutable();
                if ($conversation->last_message_at === null || $at->gte($conversation->last_message_at)) {
                    $conversation->last_message_at = $at;
                    $conversation->last_message_preview = mb_strimwidth($body ?? '['.$type->value.']', 0, 250, '…');
                }
                if ($conversation->last_inbound_at === null || $at->gte($conversation->last_inbound_at)) {
                    $conversation->last_inbound_at = $at;
                    $conversation->window_expires_at = $at->copy()->addDay();   // 24-घंटे customer service window
                }
                $conversation->unread_count++;
                $conversation->save();

                if ($contact->last_message_at === null || $at->gt($contact->last_message_at)) {
                    $contact->forceFill(['last_message_at' => $at])->save();
                }

                app(InboxBroadcaster::class)->conversation($conversation, 'message.received', $message->id);
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';   // दो workers ने एक साथ वही message उठाया
        }

        return 'message';
    }

    private function contactFor(string $phone, InboundMessage $e): Contact
    {
        $waId = (string) $e->fromWaId;
        $contact = Contact::query()
            ->where(fn ($q) => $q->where('wa_id', $waId)->orWhere('phone', $phone)
                ->when($e->fromBsuid, fn ($q) => $q->orWhere('bsuid', $e->fromBsuid)))
            ->orderByRaw('wa_id = ? desc', [$waId])
            ->first();

        if (! $contact) {
            return $this->contacts->create(array_filter([
                'tenant_id' => $this->current->id(),
                'name' => $e->profileName,
                'phone' => $phone,
                'wa_id' => $waId,
                'bsuid' => $e->fromBsuid,
                'source' => 'whatsapp',
            ], fn ($v) => $v !== null), null);
        }

        $updates = array_filter([
            'wa_id' => $contact->wa_id ? null : $waId,
            'bsuid' => $contact->bsuid || ! $e->fromBsuid ? null : $e->fromBsuid,
            'name' => filled($contact->name) ? null : $e->profileName,   // CRM में रखा नाम कभी overwrite नहीं
        ], fn ($v) => $v !== null);
        if ($updates) {
            $contact->forceFill($updates)->save();
        }

        return $contact;
    }

    private function conversationFor(Contact $contact, WhatsappNumber $number): Conversation
    {
        $conversation = Conversation::query()
            ->where('contact_id', $contact->id)
            ->where('whatsapp_number_id', $number->id)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (! $conversation) {
            return Conversation::create([
                'tenant_id' => $number->tenant_id,
                'contact_id' => $contact->id,
                'whatsapp_number_id' => $number->id,
                'status' => ConversationStatus::Open,
            ]);
        }

        // Resolved / closed chat में नया message → फिर से open
        if (in_array($conversation->status, [ConversationStatus::Resolved, ConversationStatus::Closed], true)) {
            $conversation->status = ConversationStatus::Open;
            $conversation->resolved_at = null;
        }

        return $conversation;
    }

    /** @return array{0: MessageType, 1: ?string} */
    private function typeAndBody(InboundMessage $e): array
    {
        $type = match ($e->messageType) {
            'button' => MessageType::Interactive,                 // template quick-reply button
            default => MessageType::tryFrom($e->messageType),
        };

        return $type
            ? [$type, $e->text]
            : [MessageType::System, 'Unsupported WhatsApp message type: '.$e->messageType];
    }

    // ───────────────────────── delivery status ─────────────────────────

    /** History insert + message update एक transaction में — बीच में fail हो तो retry पर दोबारा पूरा चले */
    private function status(StatusUpdate $e): string
    {
        return DB::transaction(fn () => $this->applyStatus($e));
    }

    private function applyStatus(StatusUpdate $e): string
    {
        $message = Message::query()->where('wa_message_id', $e->providerMessageId)->lockForUpdate()->first();

        $inserted = DB::table('message_status_events')->insertOrIgnore([
            'tenant_id' => $this->current->id(),
            'message_id' => $message?->id,
            'wa_message_id' => $e->providerMessageId,
            'status' => mb_substr($e->status, 0, 20),
            'recipient_id' => $e->recipientId ? mb_substr($e->recipientId, 0, 64) : null,
            'error_code' => $e->errorCode ? mb_substr($e->errorCode, 0, 20) : null,
            'error_title' => $e->errorTitle,
            'pricing' => $e->pricing ? json_encode($e->pricing) : null,
            'occurred_at' => $e->timestamp,
            'received_at' => now(),
        ]);
        if (! $inserted) {
            return 'duplicate';
        }

        $next = MessageStatus::tryFrom($e->status);
        if (! $message || ! $next) {
            return 'status_recorded';   // message अभी हमारे पास नहीं (या अनजान status) — history में रखा
        }

        $this->applyToMessage($message, $next, $e->timestamp->toMutable(), $e->errorCode, $e->errorTitle, $e->errorDetails, $e->pricing);
        $message->save();
        $this->broadcastMessage($message);

        return 'status';
    }

    /**
     * Send से पहले आए status webhooks (wamid save होने से पहले — race) को message से जोड़ो और लागू करो।
     * Messaging job wamid मिलते ही यह चलाता है।
     */
    public function applyRecordedStatuses(Message $message): void
    {
        if (! $message->wa_message_id) {
            return;
        }

        DB::transaction(function () use ($message) {
            $events = MessageStatusEvent::query()->where('wa_message_id', $message->wa_message_id)->whereNull('message_id')->orderBy('occurred_at')->lockForUpdate()->get();
            if ($events->isEmpty()) {
                return;
            }
            foreach ($events as $event) {
                $event->forceFill(['message_id' => $message->id])->save();
                if ($next = MessageStatus::tryFrom($event->status)) {
                    $this->applyToMessage($message, $next, ($event->occurred_at ?? now())->toMutable(), $event->error_code, $event->error_title, null, $event->pricing);
                }
            }
            $message->save();
            $this->broadcastMessage($message);
        });
    }

    private function broadcastMessage(Message $message): void
    {
        if ($message->campaign_id) {
            app(CampaignTracker::class)->sync($message);   // campaign report / auto-pause
        }
        if ($conversation = Conversation::query()->find($message->conversation_id)) {
            app(InboxBroadcaster::class)->conversation($conversation, 'message.status', $message->id);
        }
    }

    /** @param  array<string, mixed>|null  $pricing */
    private function applyToMessage(Message $message, MessageStatus $next, Carbon $at, ?string $errorCode, ?string $errorTitle, ?string $errorDetails, ?array $pricing): void
    {
        $column = ['sent' => 'sent_at', 'delivered' => 'delivered_at', 'read' => 'read_at', 'failed' => 'failed_at'][$next->value] ?? null;
        // असली timestamp — पहले अनुमान से भरा (जैसे read से delivered) हो तो सबसे पहला समय रखो
        if ($column && ($message->{$column} === null || $at->lt($message->{$column}))) {
            $message->{$column} = $at;
        }
        // read पहले आया तो delivered / sent भी हुए थे
        if ($next === MessageStatus::Read) {
            $message->delivered_at ??= $at;
        }
        if (in_array($next, [MessageStatus::Delivered, MessageStatus::Read], true)) {
            $message->sent_at ??= $at;
        }

        if ($message->status === null || $message->status->canAdvanceTo($next)) {
            $message->status = $next;
        }
        if ($next === MessageStatus::Failed && $message->status === MessageStatus::Failed) {
            $message->error_code = $errorCode ? mb_substr($errorCode, 0, 20) : null;
            $message->error_message = mb_strimwidth(trim(($errorTitle ?? 'Message failed').($errorDetails ? ': '.$errorDetails : '')), 0, 500);
        }
        if ($pricing) {
            $message->pricing_category = PricingCategory::tryFrom(strtolower((string) ($pricing['category'] ?? ''))) ?? $message->pricing_category;
            $message->billable = isset($pricing['billable']) ? (bool) $pricing['billable'] : $message->billable;
        }
    }

    // ───────────────────────── account-level events ─────────────────────────

    private function template(WhatsappAccount $account, TemplateStatusChanged $e): string
    {
        $template = WhatsappTemplate::query()
            ->where('whatsapp_account_id', $account->id)
            ->where(fn ($q) => $q->when($e->providerTemplateId, fn ($q) => $q->where('provider_template_id', $e->providerTemplateId))
                ->when($e->name && $e->language, fn ($q) => $q->orWhere(fn ($q) => $q->where('name', $e->name)->where('language', $e->language))))
            ->first();
        if (! $template) {
            return 'template_unknown';   // Templates sync (Phase E) में आएगा
        }

        $template->fill(array_filter([
            'status' => $e->status,
            'category' => $e->category,
            'quality_score' => $e->qualityScore,
        ]));
        if ($e->status) {
            $template->rejected_reason = $e->status === 'REJECTED' ? $e->reason : null;
        }
        $template->save();

        return 'template';
    }

    private function number(WhatsappAccount $account, NumberUpdated $e): string
    {
        $digits = preg_replace('/\D/', '', (string) $e->displayPhoneNumber);
        $number = $digits === '' ? null : WhatsappNumber::query()->where('whatsapp_account_id', $account->id)->get()
            ->first(fn (WhatsappNumber $n) => preg_replace('/\D/', '', (string) $n->display_phone_number) === $digits);
        if (! $number) {
            return 'number_unknown';
        }

        $event = strtoupper((string) $e->event);
        if ($e->field === 'phone_number_quality_update') {
            if ($e->currentLimit) {
                $number->messaging_limit_tier = mb_substr($e->currentLimit, 0, 30);
            }
            if ($event === 'FLAGGED') {
                $number->status = WhatsappNumberStatus::Flagged;
            } elseif ($event === 'UNFLAGGED' && $number->status === WhatsappNumberStatus::Flagged) {
                $number->status = WhatsappNumberStatus::Connected;
            }
        } elseif ($e->field === 'phone_number_name_update') {
            // decision: APPROVED / REJECTED / DEFERRED — Meta का फ़ैसला ही, अपने-आप approve नहीं
            $number->name_status = $event !== '' ? mb_substr($event, 0, 30) : $number->name_status;
            if ($event === 'APPROVED' && $e->requestedName) {
                $number->verified_name = mb_substr($e->requestedName, 0, 150);
            }
        }
        $number->save();

        return 'number';
    }

    private function account(WhatsappAccount $account, AccountUpdated $e): string
    {
        $event = strtoupper((string) ($e->event ?? $e->raw['decision'] ?? ''));

        if ($e->field === 'account_review_update' && $event !== '') {
            $account->account_review_status = mb_substr($event, 0, 20);
            if ($event === 'REJECTED') {
                $account->status = WhatsappAccountStatus::Restricted;
            }
        } elseif ($e->field === 'account_update') {
            match ($event) {
                'DISABLED_UPDATE', 'ACCOUNT_DELETED' => $account->status = WhatsappAccountStatus::Banned,
                'ACCOUNT_VIOLATION', 'ACCOUNT_RESTRICTION' => $account->status = WhatsappAccountStatus::Restricted,
                default => null,
            };
            if ($event !== '') {
                $account->last_error = mb_strimwidth('Meta account update: '.str_replace('_', ' ', strtolower($event)), 0, 500);
            }
        } else {
            return 'account_skipped';
        }
        $account->save();

        return 'account';
    }
}
