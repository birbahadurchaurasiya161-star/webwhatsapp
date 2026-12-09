<?php

namespace App\Services\Automation;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\OptInStatus;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Billing\Entitlements;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Rule-based WhatsApp automation engine।
 *
 *  Inbound message → STOP / START (opt-out / opt-in, हमेशा पहले) → welcome / keyword / outside_hours rules
 *  Lead बना         → lead_created rules
 *  Scheduler        → unanswered (team ने जवाब नहीं दिया) / no_customer_reply (customer चुप) follow-ups
 *
 * Duplicate protection: हर (automation, event) का एक dedupe key — automation_runs पर unique index;
 * वही webhook दोबारा / दो workers → दूसरा insert fail → action दोबारा नहीं चलता।
 * Cooldown: एक contact पर उसी automation का दोबारा चलना रोकता है।
 */
class AutomationEngine
{
    /** WhatsApp policy: customer का opt-out request तुरंत माना जाए */
    public const STOP_WORDS = ['stop', 'stop all', 'unsubscribe', 'opt out', 'optout', 'opt-out'];

    public const START_WORDS = ['start', 'unstop', 'subscribe', 'opt in', 'optin', 'opt-in'];

    /** Follow-ups इससे पुराने events पर नहीं (पहली बार enable करने पर पुरानी chats पर बौछार नहीं) */
    private const FOLLOW_UP_LOOKBACK_DAYS = 7;

    public function __construct(
        private readonly AutomationActions $actions,
        private readonly CurrentTenant $current,
    ) {}

    // ───────────────────────── Inbound WhatsApp message ─────────────────────────

    public function handleInbound(Message $message): void
    {
        if ($message->direction !== MessageDirection::Inbound) {
            return;   // अपने भेजे messages पर कभी नहीं (loop नहीं)
        }
        $conversation = Conversation::query()->with(['whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])->find($message->conversation_id);
        $contact = Contact::query()->find($message->contact_id);
        if (! $conversation || ! $contact) {
            return;
        }
        $text = $this->normalize($message->body);

        // 1. Opt-out / opt-in keywords — हर rule से पहले
        if ($text !== null && in_array($text, self::STOP_WORDS, true)) {
            $this->optOut($contact, $conversation, $message);

            return;
        }
        if ($text !== null && in_array($text, self::START_WORDS, true) && $contact->opt_in_status !== OptInStatus::OptedIn) {
            $contact->forceFill(['opt_in_status' => OptInStatus::OptedIn, 'opted_in_at' => now(), 'opted_out_at' => null])->save();
            $this->systemLog('opt_in', $message, $conversation, $contact, 'The customer sent “'.$message->body.'” — marked as opted in to WhatsApp messages.');
        }
        if ($contact->opt_in_status === OptInStatus::OptedOut) {
            return;   // opted out → कोई automation नहीं
        }

        $ctx = new AutomationContext('inbound', $conversation, $contact, null, $message);
        foreach ($this->active(Automation::INBOUND_TRIGGERS) as $automation) {
            if (! $this->matchesInbound($automation, $message, $conversation, $text)) {
                continue;
            }
            $ctx->trigger = $automation->trigger;
            $run = $this->run($automation, "msg:{$message->id}", $ctx);
            if ($run && in_array($run->status, ['succeeded', 'partial'], true) && $automation->stop_processing) {
                break;   // एक message पर एक ही जवाब (बाकी कम priority वाले नहीं)
            }
        }
    }

    // ───────────────────────── Lead created ─────────────────────────

    public function handleLeadCreated(Lead $lead): void
    {
        $contact = $lead->contact_id ? Contact::query()->find($lead->contact_id) : null;
        $conversation = $contact ? Conversation::query()->with(['whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])->where('contact_id', $contact->id)->latest('last_message_at')->first() : null;
        $ctx = new AutomationContext('lead_created', $conversation, $contact, $lead);

        foreach ($this->active(['lead_created']) as $automation) {
            $sources = array_filter((array) ($automation->conditions['lead_source_ids'] ?? []));
            if ($sources && ! in_array($lead->lead_source_id, array_map('intval', $sources), true)) {
                continue;
            }
            $run = $this->run($automation, "lead:{$lead->id}", $ctx);
            if ($run && in_array($run->status, ['succeeded', 'partial'], true) && $automation->stop_processing) {
                break;
            }
        }
    }

    // ───────────────────────── Follow-ups (scheduler) ─────────────────────────

    /** Current tenant के follow-up rules — लौटाता है कितनी बार चले */
    public function runFollowUps(): int
    {
        $count = 0;
        foreach ($this->active(Automation::FOLLOW_UP_TRIGGERS) as $automation) {
            $after = max(5, (int) ($automation->conditions['after_minutes'] ?? 60));
            $since = collect([$automation->activated_at, now()->subDays(self::FOLLOW_UP_LOOKBACK_DAYS)])->filter()->max();

            $conversations = Conversation::query()
                ->with(['whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])
                ->whereIn('status', [ConversationStatus::Open, ConversationStatus::Pending])
                ->where('last_message_at', '>=', $since)
                ->where('last_message_at', '<=', now()->subMinutes($after))
                ->orderBy('last_message_at')
                ->limit(200)
                ->get();

            foreach ($conversations as $conversation) {
                $trigger = $this->followUpMessage($automation, $conversation, $after, $since);
                if (! $trigger) {
                    continue;
                }
                $contact = Contact::query()->find($conversation->contact_id);
                if (! $contact || $contact->opt_in_status === OptInStatus::OptedOut) {
                    continue;
                }
                $ctx = new AutomationContext($automation->trigger, $conversation, $contact, null, $trigger);
                if ($this->run($automation, "{$automation->trigger}:{$trigger->id}", $ctx)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /** इस chat का वह message जिस पर follow-up बनता है (या null) */
    private function followUpMessage(Automation $automation, Conversation $conversation, int $after, mixed $since): ?Message
    {
        if ($automation->trigger === 'unanswered') {
            // आख़िरी message customer का (या automation का, team का नहीं) — team ने जवाब नहीं दिया
            $last = Message::query()->where('conversation_id', $conversation->id)
                ->where(fn ($q) => $q->where('direction', MessageDirection::Inbound)->orWhereNotNull('sent_by_user_id'))
                ->latest('id')->first();

            return $last && $last->direction === MessageDirection::Inbound
                && $last->sent_at && $last->sent_at->lte(now()->subMinutes($after)) && $last->sent_at->gte($since)
                ? $last : null;
        }

        // no_customer_reply: आख़िरी message हमारा (और fail नहीं) — customer ने जवाब नहीं दिया
        $last = Message::query()->where('conversation_id', $conversation->id)->latest('id')->first();

        return $last && $last->direction === MessageDirection::Outbound && $last->status !== MessageStatus::Failed
            && $last->created_at->lte(now()->subMinutes($after)) && $last->created_at->gte($since)
            && ! isset($last->payload['automation'])   // follow-up पर follow-up नहीं
            ? $last : null;
    }

    // ───────────────────────── core ─────────────────────────

    private function run(Automation $automation, string $dedupeKey, AutomationContext $ctx): ?AutomationRun
    {
        $base = [
            'tenant_id' => $automation->tenant_id,
            'automation_id' => $automation->id,
            'trigger' => $automation->trigger,
            'dedupe_key' => mb_substr($dedupeKey, 0, 191),
            'conversation_id' => $ctx->conversation?->id,
            'contact_id' => $ctx->contact?->id,
            'lead_id' => $ctx->lead?->id,
            'message_id' => $ctx->message?->id,
            'created_at' => now(),
        ];

        // Cooldown: इसी contact पर हाल में चला हो
        $cooling = $automation->cooldown_minutes > 0 && $ctx->contact && AutomationRun::query()
            ->where('automation_id', $automation->id)->where('contact_id', $ctx->contact->id)
            ->whereIn('status', ['succeeded', 'partial'])
            ->where('created_at', '>=', now()->subMinutes($automation->cooldown_minutes))
            ->exists();

        try {
            // पहले "claim" — unique (automation_id, dedupe_key) duplicate को यहीं रोकता है
            $run = AutomationRun::create([...$base, 'status' => $cooling ? 'skipped' : 'running', 'reason' => $cooling ? "Cooldown: already ran for this customer in the last {$automation->cooldown_minutes} minutes." : null]);
        } catch (UniqueConstraintViolationException) {
            return null;   // यह event पहले ही संभाला जा चुका
        }
        if ($cooling) {
            return $run;
        }

        try {
            $results = $this->actions->run($automation, $ctx);
        } catch (Throwable $e) {
            report($e);
            $results = [['type' => 'engine', 'status' => 'failed', 'detail' => 'Unexpected error while running the automation.']];
        }

        $statuses = array_column($results, 'status');
        $status = match (true) {
            $statuses === [] => 'skipped',
            ! array_diff($statuses, ['done']) => 'succeeded',
            in_array('done', $statuses, true) => 'partial',
            in_array('failed', $statuses, true) => 'failed',
            default => 'skipped',
        };
        $run->forceFill([
            'status' => $status,
            'results' => $results,
            'conversation_id' => $ctx->conversation?->id,   // action ने नई chat / lead बनाई हो
            'lead_id' => $ctx->lead?->id,
            'reason' => $status === 'succeeded' ? null : mb_strimwidth((string) collect($results)->firstWhere('status', '!=', 'done')['detail'], 0, 500, '…'),
        ])->save();

        Automation::query()->whereKey($automation->id)->update([
            'runs_count' => $automation->runs_count + 1,
            'failures_count' => $automation->failures_count + ($status === 'failed' ? 1 : 0),
            'last_run_at' => now(),
        ]);

        return $run;
    }

    private function matchesInbound(Automation $automation, Message $message, Conversation $conversation, ?string $text): bool
    {
        $c = (array) ($automation->conditions ?? []);
        $numbers = array_filter((array) ($c['number_ids'] ?? []));
        if ($numbers && ! in_array($conversation->whatsapp_number_id, array_map('intval', $numbers), true)) {
            return false;
        }

        return match ($automation->trigger) {
            'keyword' => $text !== null && $this->keywordMatches($c, $text),
            'welcome' => $this->isWelcome($c, $message),
            'outside_hours' => ! BusinessHours::isOpen($c, (string) (Tenant::query()->whereKey($automation->tenant_id)->value('timezone') ?: 'UTC')),
            default => false,
        };
    }

    /** @param  array<string, mixed>  $c */
    private function keywordMatches(array $c, string $text): bool
    {
        foreach ((array) ($c['keywords'] ?? []) as $keyword) {
            $k = $this->normalize((string) $keyword);
            if ($k === null) {
                continue;
            }
            $hit = match ($c['match'] ?? 'contains') {
                'exact' => $text === $k,
                'starts_with' => str_starts_with($text, $k),
                default => (bool) preg_match('/(^|[^\p{L}\p{N}])'.preg_quote($k, '/').'($|[^\p{L}\p{N}])/u', $text),
            };
            if ($hit) {
                return true;
            }
        }

        return false;
    }

    /** पहला message — या `returning_after_days` से ज़्यादा बाद लौटा customer */
    private function isWelcome(array $c, Message $message): bool
    {
        $previous = Message::query()->where('contact_id', $message->contact_id)
            ->where('direction', MessageDirection::Inbound)
            ->where('id', '<', $message->id)
            ->latest('id')->first();
        if (! $previous) {
            return true;
        }
        $days = (int) ($c['returning_after_days'] ?? 0);

        return $days > 0 && $previous->sent_at && $previous->sent_at->lt(($message->sent_at ?? now())->copy()->subDays($days));
    }

    private function optOut(Contact $contact, Conversation $conversation, Message $message): void
    {
        if ($contact->opt_in_status !== OptInStatus::OptedOut) {
            $contact->forceFill(['opt_in_status' => OptInStatus::OptedOut, 'opted_out_at' => now()])->save();
        }
        $this->systemLog('opt_out', $message, $conversation, $contact, 'The customer sent “'.$message->body.'” — opted out. No more automated or business messages will be sent.');
    }

    private function systemLog(string $trigger, Message $message, Conversation $conversation, Contact $contact, string $reason): void
    {
        try {
            AutomationRun::create([
                'tenant_id' => $conversation->tenant_id,
                'automation_id' => null,
                'trigger' => $trigger,
                'dedupe_key' => "msg:{$message->id}",
                'conversation_id' => $conversation->id,
                'contact_id' => $contact->id,
                'message_id' => $message->id,
                'status' => 'succeeded',
                'reason' => mb_strimwidth($reason, 0, 500, '…'),
                'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // duplicate delivery
        }
    }

    /** @return Collection<int, Automation> */
    private function active(array $triggers): Collection
    {
        // Plan में automation नहीं (downgrade / trial ख़त्म) → rules नहीं चलते; opt-out keywords फिर भी ऊपर संभलते हैं
        $tenant = app(CurrentTenant::class)->get();
        if ($tenant && ! app(Entitlements::class)->hasFeature($tenant, 'automation')) {
            return new Collection;
        }

        return Automation::query()->where('is_active', true)->whereIn('trigger', $triggers)
            ->orderBy('priority')->orderBy('id')->get();
    }

    /** lowercase, extra spaces / किनारे के विराम-चिह्न हटाकर */
    private function normalize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
        $t = trim($t, " \t\n\r\0\x0B.!?,;:'\"");

        return $t === '' ? null : $t;
    }
}
