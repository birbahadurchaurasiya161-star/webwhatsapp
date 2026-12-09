<?php

namespace App\Services\Instagram;

use App\Enums\LeadActivityType;
use App\Enums\LeadSourceType;
use App\Enums\TenantUserStatus;
use App\Jobs\SendInstagramMessage;
use App\Models\Contact;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Leads\LeadService;
use App\Services\Meta\MetaGraphException;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Instagram webhook "messaging" event → Conversation / Message / Lead (हमेशा tenant context में)।
 *
 * Supported events: message (text + attachments, story mention / reply, shared post / reel, deleted, echo),
 * message_reactions, messaging_seen, messaging_postbacks, messaging_referral (ig.me link / ad)।
 *
 * Lead linking (जितना data Meta देता है):
 *  - पहला customer message → Lead (Source Instagram, @username, पहला message = requirement, auto-assign)
 *  - Instagram phone / email नहीं देता → customer chat में खुद लिखे तो पहचान कर lead में भरो
 *    और उसी phone / email वाले मौजूदा Contact से conversation link करो
 */
class InstagramMessagingService
{
    public const LEAD_SOURCE = 'instagram_dm';

    public function __construct(
        private readonly InstagramGraph $graph,
        private readonly InstagramConnectionService $connections,
        private readonly LeadService $leads,
    ) {}

    /** @param  array<string, mixed>  $event  webhook entry.messaging[] का एक item */
    public function handle(InstagramAccount $account, array $event): void
    {
        $echo = (bool) ($event['message']['is_echo'] ?? false);
        $customerId = (string) ($echo ? ($event['recipient']['id'] ?? '') : ($event['sender']['id'] ?? ''));
        if ($customerId === '' || $customerId === $account->ig_user_id || $customerId === $account->app_scoped_id) {
            return;
        }
        $at = isset($event['timestamp']) ? CarbonImmutable::createFromTimestampMs((int) $event['timestamp']) : CarbonImmutable::now();

        DB::transaction(function () use ($account, $event, $echo, $customerId, $at): void {
            $conversation = $this->conversation($account, $customerId, ! $echo);

            match (true) {
                isset($event['message']) => $this->message($conversation, $event['message'], $echo, $at),
                isset($event['reaction']) => $this->reaction($conversation, $event['reaction']),
                isset($event['read']) => $this->read($conversation, $event['read'], $at),
                isset($event['postback']) => $this->postback($conversation, $event['postback'], $at),
                isset($event['referral']) => $this->referral($conversation, $event['referral']),
                default => null,
            };
        });

        $account->forceFill(['last_webhook_at' => now()])->saveQuietly();
    }

    /** CRM से reply (24h window के अंदर) — queue से भेजा जाता है */
    public function send(InstagramConversation $conversation, string $text, User $by): InstagramMessage
    {
        $account = $conversation->account;
        if (! $account?->isUsable()) {
            throw ValidationException::withMessages(['text' => 'This Instagram account needs to be reconnected before you can reply.']);
        }
        if (! $conversation->canReply()) {
            throw ValidationException::withMessages(['text' => 'The 24-hour reply window has closed. Instagram only allows replies within 24 hours of the customer’s last message.']);
        }

        $message = $conversation->messages()->create([
            'tenant_id' => $conversation->tenant_id,
            'direction' => 'out',
            'type' => 'text',
            'body' => $text,
            'sent_by_user_id' => $by->getKey(),
            'status' => 'queued',
        ]);
        $conversation->forceFill([
            'last_message_at' => now(),
            'last_message_preview' => Str::limit($text, 250),
            'unread_count' => 0,
        ])->save();

        SendInstagramMessage::dispatch($conversation->tenant_id, $message->getKey())->afterCommit();

        return $message;
    }

    /** Job से: Meta Send API */
    public function deliver(InstagramMessage $message): void
    {
        $conversation = $message->conversation;
        $account = $conversation->account;

        try {
            $res = $this->graph->post('me/messages', [
                'recipient' => ['id' => $conversation->igsid],
                'message' => ['text' => (string) $message->body],
            ], (string) $account->access_token, $this->connections->key($account));

            $message->forceFill([
                'mid' => $res['message_id'] ?? $message->mid,
                'status' => 'sent',
                'sent_at' => now(),
                'error' => null,
            ])->save();
        } catch (MetaGraphException $e) {
            if ($e->isTransient()) {
                throw $e;   // queue retry
            }
            $this->connections->handleAuthError($account, $e);
            $message->forceFill(['status' => 'failed', 'error' => mb_strimwidth($e->getMessage(), 0, 500)])->save();
        }
    }

    // ───────────────────────── event handlers ─────────────────────────

    private function conversation(InstagramAccount $account, string $igsid, bool $inbound): InstagramConversation
    {
        $conversation = InstagramConversation::query()
            ->where('instagram_account_id', $account->getKey())
            ->where('igsid', $igsid)
            ->lockForUpdate()
            ->first();

        if (! $conversation) {
            $conversation = new InstagramConversation([
                'instagram_account_id' => $account->getKey(),
                'igsid' => $igsid,
                'assigned_user_id' => $this->activeMember($account->assigned_user_id),
            ]);
            $conversation->tenant_id = $account->tenant_id;
            $conversation->save();
        }

        // नाम / username — सिर्फ़ customer के message के बाद मिलता है (उसकी सहमति); हफ़्ते में एक बार ताज़ा
        if ($inbound && (! $conversation->profile_fetched_at || $conversation->profile_fetched_at->lt(now()->subWeek()))) {
            try {
                $profile = $this->graph->get($igsid, ['fields' => 'name,username'], (string) $account->access_token, $this->connections->key($account));
                $conversation->fill([
                    'name' => isset($profile['name']) ? mb_substr((string) $profile['name'], 0, 191) : $conversation->name,
                    'username' => isset($profile['username']) ? mb_substr((string) $profile['username'], 0, 100) : $conversation->username,
                ]);
            } catch (MetaGraphException $e) {
                $this->connections->handleAuthError($account, $e);
            }
            $conversation->profile_fetched_at = now();
            $conversation->save();
        }

        return $conversation;
    }

    private function message(InstagramConversation $conversation, array $m, bool $echo, CarbonImmutable $at): void
    {
        $mid = isset($m['mid']) ? (string) $m['mid'] : null;

        if ($m['is_deleted'] ?? false) {
            if ($mid) {
                $conversation->messages()->where('mid', $mid)->update(['is_deleted' => true, 'body' => null, 'attachments' => null]);
            }

            return;
        }

        if ($mid && $conversation->messages()->where('mid', $mid)->exists()) {
            return;   // webhook retry / हमारा भेजा हुआ (echo)
        }

        [$type, $body, $attachments] = $this->parse($m);

        if ($echo) {
            // हमारा API से भेजा message जिसका mid job अभी save नहीं कर पाया → वही row
            $pending = $mid ? $conversation->messages()->where('direction', 'out')->whereNull('mid')
                ->where('body', $body)->where('created_at', '>=', now()->subMinutes(5))->oldest('id')->first() : null;
            if ($pending) {
                $pending->forceFill(['mid' => $mid, 'status' => 'sent', 'sent_at' => $pending->sent_at ?? $at])->save();

                return;
            }
        }

        $conversation->messages()->create([
            'tenant_id' => $conversation->tenant_id,
            'mid' => $mid,
            'direction' => $echo ? 'out' : 'in',
            'type' => $type,
            'body' => $body,
            'attachments' => $attachments ?: null,
            'status' => $echo ? 'sent' : 'received',
            'sent_at' => $at,
        ]);

        $preview = $body ? Str::limit($body, 250) : '['.str_replace('_', ' ', $type).']';
        $conversation->forceFill([
            'last_message_at' => $at,
            'last_message_preview' => $echo ? 'You: '.Str::limit($preview, 240) : $preview,
        ]);

        if (! $echo) {
            $conversation->forceFill([
                'last_inbound_at' => $at,
                'unread_count' => $conversation->unread_count + 1,
                'status' => 'open',
            ]);
            if (isset($m['referral']) && ! $conversation->referral) {
                $conversation->referral = $this->cleanReferral($m['referral']);
            }
        }
        $conversation->save();

        if (! $echo) {
            $this->linkLead($conversation, $body);
        }
    }

    private function reaction(InstagramConversation $conversation, array $r): void
    {
        $message = isset($r['mid']) ? $conversation->messages()->where('mid', (string) $r['mid'])->first() : null;
        if (! $message) {
            return;
        }
        $message->reactions = ($r['action'] ?? 'react') === 'unreact'
            ? null
            : ['customer' => (string) ($r['emoji'] ?? $r['reaction'] ?? '❤')];
        $message->save();
    }

    /** "Seen" — उस message तक के हमारे सारे messages पढ़े गए */
    private function read(InstagramConversation $conversation, array $r, CarbonImmutable $at): void
    {
        $upTo = isset($r['mid']) ? $conversation->messages()->where('mid', (string) $r['mid'])->value('id') : null;

        $conversation->messages()
            ->where('direction', 'out')
            ->whereNull('read_at')
            ->whereIn('status', ['sent'])
            ->when($upTo, fn ($q) => $q->where('id', '<=', $upTo))
            ->update(['read_at' => $at, 'status' => 'read']);
    }

    private function postback(InstagramConversation $conversation, array $p, CarbonImmutable $at): void
    {
        $this->message($conversation, ['mid' => $p['mid'] ?? null, 'text' => $p['title'] ?? $p['payload'] ?? 'Button tapped', '_type' => 'postback'], false, $at);
    }

    private function referral(InstagramConversation $conversation, array $r): void
    {
        if (! $conversation->referral) {
            $conversation->forceFill(['referral' => $this->cleanReferral($r)])->save();
        }
    }

    /** @return array{0: string, 1: ?string, 2: list<array<string, mixed>>} */
    private function parse(array $m): array
    {
        $text = isset($m['text']) ? mb_substr((string) $m['text'], 0, 5000) : null;
        $attachments = collect($m['attachments'] ?? [])->map(fn ($a) => array_filter([
            'type' => (string) ($a['type'] ?? 'file'),
            'url' => isset($a['payload']['url']) ? (string) $a['payload']['url'] : null,   // Meta CDN — कुछ समय बाद expire
            'title' => $a['payload']['title'] ?? null,
        ]))->values()->all();

        $first = strtolower((string) ($attachments[0]['type'] ?? ''));
        $type = match (true) {
            isset($m['_type']) => $m['_type'],
            (bool) ($m['is_unsupported'] ?? false) => 'unsupported',
            isset($m['reply_to']['story']) => 'story_reply',
            $first === 'story_mention' => 'story_mention',
            in_array($first, ['ig_reel', 'reel'], true) => 'reel',
            in_array($first, ['share', 'ig_post', 'template'], true) => 'share',
            in_array($first, ['image', 'video', 'audio', 'file', 'animated_image'], true) => $first === 'animated_image' ? 'image' : $first,
            default => 'text',
        };

        if (isset($m['reply_to']['story']['url'])) {
            $attachments[] = ['type' => 'story', 'url' => (string) $m['reply_to']['story']['url']];
        }

        return [$type, $text, $attachments];
    }

    private function cleanReferral(array $r): array
    {
        return array_filter([
            'source' => $r['source'] ?? null,          // ADS | IGME (ig.me link) | …
            'type' => $r['type'] ?? null,
            'ref' => isset($r['ref']) ? mb_substr((string) $r['ref'], 0, 200) : null,
            'ad_id' => $r['ad_id'] ?? null,
            'ad_title' => $r['ads_context_data']['ad_title'] ?? null,
        ]);
    }

    // ───────────────────────── lead linking ─────────────────────────

    private function linkLead(InstagramConversation $conversation, ?string $text): void
    {
        $account = $conversation->account;
        $lead = $conversation->lead;

        if (! $lead && $account->auto_create_leads) {
            $externalId = mb_substr($account->ig_user_id.':'.$conversation->igsid, 0, 64);
            $lead = Lead::query()->where('external_source', self::LEAD_SOURCE)->where('external_id', $externalId)->first();

            if (! $lead) {
                $referral = $conversation->referral ?? [];
                $fromAd = strtoupper((string) ($referral['source'] ?? '')) === 'ADS';
                $lead = $this->leads->create([
                    'name' => mb_substr($conversation->displayName(), 0, 150),
                    'requirement' => $text ? 'Instagram message: '.Str::limit($text, 1000) : null,
                    'lead_source_id' => LeadSource::query()->where('type', LeadSourceType::Instagram->value)->orderByDesc('is_system')->orderBy('id')->value('id'),
                    'utm_source' => 'instagram',
                    'utm_medium' => $fromAd ? 'paid_social' : 'dm',
                    'utm_campaign' => isset($referral['ad_title']) ? mb_substr(Str::lower($referral['ad_title']), 0, 150) : (isset($referral['ref']) ? mb_substr($referral['ref'], 0, 150) : null),
                    'assigned_user_id' => $conversation->assigned_user_id,
                    'external_source' => self::LEAD_SOURCE,
                    'external_id' => $externalId,
                    'custom_attributes' => ['instagram' => array_filter([
                        'username' => $conversation->username,
                        'account' => '@'.$account->username,
                        'conversation_id' => $conversation->ulid,
                        'referral' => $referral ?: null,
                    ])],
                ], null);
            }

            $conversation->forceFill(['lead_id' => $lead->getKey()])->save();
        }

        if ($text) {
            $this->captureContactDetails($conversation, $lead, $text);
        }
    }

    /** Customer ने chat में phone / email लिखा → lead में भरो + मौजूदा contact से link */
    private function captureContactDetails(InstagramConversation $conversation, ?Lead $lead, string $text): void
    {
        $email = preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m) ? Str::lower($m[0]) : null;
        $phone = null;
        if (preg_match_all('/\+?\d[\d\s\-().]{8,18}\d/', $text, $matches)) {
            $dial = PhoneNumber::dialCodeFor(app(CurrentTenant::class)->get()?->country_code);
            foreach ($matches[0] as $candidate) {
                $digits = preg_replace('/\D/', '', $candidate);
                if (strlen($digits) >= 10 && strlen($digits) <= 15) {
                    $phone = PhoneNumber::normalize($candidate, $dial);
                    if ($phone) {
                        break;
                    }
                }
            }
        }
        if (! $email && ! $phone) {
            return;
        }

        if ($lead) {
            $changes = [];
            if ($phone && ! $lead->phone) {
                $changes['phone'] = ['old' => null, 'new' => $phone];
            }
            if ($email && ! $lead->email) {
                $changes['email'] = ['old' => null, 'new' => $email];
            }
            if ($changes) {
                $lead->forceFill(array_map(fn ($c) => $c['new'], $changes))->save();
                $this->leads->log($lead, null, LeadActivityType::Updated, 'Contact details shared in Instagram chat', $changes);
            }
        }

        if (! $conversation->contact_id) {
            $contact = Contact::query()
                ->where(fn ($q) => $q->when($phone, fn ($q) => $q->orWhere('phone', $phone))->when($email, fn ($q) => $q->orWhere('email', $email)))
                ->first();
            if ($contact) {
                $conversation->forceFill(['contact_id' => $contact->getKey()])->save();
            }
        }
    }

    private function activeMember(?int $userId): ?int
    {
        if (! $userId) {
            return null;
        }

        return TenantUser::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('user_id', $userId)
            ->where('status', TenantUserStatus::Active)
            ->exists() ? $userId : null;
    }
}
