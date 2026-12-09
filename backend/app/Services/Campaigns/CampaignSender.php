<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignRecipientStatus as R;
use App\Enums\CampaignStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Automation\AutomationActions;
use App\Services\Automation\AutomationContext;
use App\Services\WhatsApp\WhatsAppMessagingService;
use App\Services\WhatsApp\WhatsAppTemplateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Campaign sending queue।
 *
 *  launch()  scheduled time आने पर (या "Send now"): template / number फिर जाँचो → recipients snapshot
 *            (eligible = pending, बाकी = skipped + कारण) → running
 *  tick()    हर मिनट (campaigns:run): rate_per_minute (और number की daily limit) तक pending उठाओ,
 *            हर contact की eligibility *भेजने से ठीक पहले* फिर जाँचो (बीच में STOP किया हो तो skip),
 *            template message बनाओ — Meta को भेजना SendWhatsAppMessage job (मिनट में फैलाकर, retry / backoff के साथ)
 *  Pause      नया कुछ queue नहीं होता; resume पर वहीं से। Cancel = बचे pending → skipped।
 */
class CampaignSender
{
    /** Meta messaging limit tier → 24 घंटे में business-initiated unique contacts */
    private const TIERS = ['TIER_50' => 50, 'TIER_250' => 250, 'TIER_1K' => 1000, 'TIER_2K' => 2000, 'TIER_10K' => 10000, 'TIER_100K' => 100000, 'TIER_UNLIMITED' => null];

    /** Tier पता नहीं → नए business portfolio की शुरुआती limit मानो */
    private const DEFAULT_LIMIT = 250;

    public function __construct(
        private readonly CampaignAudience $audience,
        private readonly CampaignTracker $tracker,
        private readonly WhatsAppMessagingService $messaging,
        private readonly WhatsAppTemplateService $templates,
    ) {}

    /** भेजने से रोकने वाला कारण (template / number) — null = ठीक */
    public function blocker(Campaign $campaign): ?string
    {
        $template = $campaign->template_id ? WhatsappTemplate::query()->find($campaign->template_id) : null;
        if (! $template) {
            return 'The template no longer exists. Edit the campaign and choose an approved template.';
        }
        if (strtoupper((string) $template->status) !== 'APPROVED') {
            return "Template “{$template->name}” is ".strtolower((string) $template->status).' at Meta — only approved templates can be sent.';
        }
        $d = $this->templates->describe($template);
        if (! $d['sendable'] || in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true)) {
            return $d['unsupported_reason'] ?? 'Templates with a media header cannot be used in campaigns yet.';
        }
        $number = WhatsappNumber::query()->with('account')->find($campaign->whatsapp_number_id);
        if (! $number) {
            return 'The WhatsApp number was removed. Edit the campaign and choose another number.';
        }
        if ($number->whatsapp_account_id !== $template->whatsapp_account_id) {
            return 'The template belongs to a different WhatsApp Business Account than the chosen number.';
        }
        $probe = new Conversation(['whatsapp_number_id' => $number->id]);
        $probe->setRelation('whatsappNumber', $number);
        if ($reason = $this->messaging->blockedReason($probe, template: true)) {
            return $reason;
        }
        if (strtoupper((string) $template->category) === 'MARKETING' && strtolower((string) $number->quality_rating?->value) === 'red') {
            return 'This number’s quality rating is low (red). Sending more marketing messages could get it restricted — improve quality first.';
        }

        return null;
    }

    /** Scheduled → running (snapshot)। false = रुका (कारण campaign पर) */
    public function launch(Campaign $campaign): bool
    {
        if ($reason = $this->blocker($campaign)) {
            $this->tracker->pause($campaign, $reason);

            return false;
        }

        $claimed = Campaign::query()->whereKey($campaign->id)->where('status', CampaignStatus::Scheduled->value)
            ->update(['status' => CampaignStatus::Running->value, 'started_at' => now(), 'pause_reason' => null, 'paused_at' => null]);
        if (! $claimed) {
            return false;   // दूसरे worker ने ले लिया / status बदल गया
        }
        $campaign->refresh();

        $marketing = strtoupper((string) $campaign->template_category) === 'MARKETING';
        $recent = $marketing ? $this->audience->recentlyMessaged($campaign->id) : [];
        $this->audience->query((array) $campaign->audience_filter)
            ->select(['id', 'phone', 'country_code', 'opt_in_status', 'marketing_opted_out_at'])
            ->chunkById(1000, function ($contacts) use ($campaign, $marketing, $recent) {
                $now = now();
                $rows = [];
                foreach ($contacts as $c) {
                    $reason = $this->audience->reason($c, $marketing, $recent);
                    $rows[] = [
                        'tenant_id' => $campaign->tenant_id, 'campaign_id' => $campaign->id, 'contact_id' => $c->id,
                        'status' => $reason ? R::Skipped->value : R::Pending->value, 'skip_reason' => $reason,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table('campaign_recipients')->insertOrIgnore($rows);
            });

        $this->tracker->recount($campaign);
        $this->finishIfDone($campaign);

        return true;
    }

    /** एक मिनट का batch। लौटाता है कितने messages queue हुए */
    public function tick(Campaign $campaign): int
    {
        if ($campaign->status !== CampaignStatus::Running) {
            return 0;
        }
        if ($reason = $this->blocker($campaign)) {
            $this->tracker->pause($campaign, $reason);

            return 0;
        }
        $number = WhatsappNumber::query()->with('account')->findOrFail($campaign->whatsapp_number_id);
        $template = WhatsappTemplate::query()->findOrFail($campaign->template_id);

        $batch = min($campaign->rate_per_minute, $this->remainingToday($number));
        if ($batch <= 0) {
            return 0;   // daily messaging limit — अगले मिनटों में अपने-आप आगे (limit खुलने पर)
        }

        // Claim: pending → queued (दो workers एक ही recipient नहीं उठाते)
        $claimed = DB::transaction(function () use ($campaign, $batch) {
            $ids = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Pending)
                ->orderBy('id')->limit($batch)->lockForUpdate()->pluck('id');
            if ($ids->isNotEmpty()) {
                CampaignRecipient::query()->whereIn('id', $ids)->update(['status' => R::Queued->value, 'updated_at' => now()]);
            }

            return $ids;
        });

        $marketing = strtoupper((string) $template->category) === 'MARKETING';
        $recent = $marketing ? $this->audience->recentlyMessaged($campaign->id) : [];
        $spacing = $claimed->count() > 1 ? 60 / $claimed->count() : 0;
        $queued = 0;

        foreach ($claimed->values() as $i => $id) {
            $recipient = CampaignRecipient::query()->find($id);
            $contact = Contact::query()->find($recipient?->contact_id);
            if (! $recipient || ! $contact) {
                $recipient?->forceFill(['status' => R::Skipped, 'skip_reason' => 'unsubscribed'])->save();

                continue;
            }
            // भेजने से ठीक पहले फिर से — snapshot के बाद STOP / opt-out हुआ हो
            if ($reason = $this->audience->reason($contact, $marketing, $recent)) {
                $recipient->forceFill(['status' => R::Skipped, 'skip_reason' => $reason])->save();

                continue;
            }

            try {
                $message = $this->messaging->startWithTemplate($contact, $number, null, $template, $this->values($campaign, $contact), null,
                    ['campaign' => ['id' => $campaign->ulid, 'name' => $campaign->name]],
                    ['campaign_id' => $campaign->id, 'delay' => (int) round($i * $spacing)],
                );
                $recipient->forceFill(['message_id' => $message->id])->save();
                $this->tracker->sync($message->fresh());   // sync queue में job पहले चल चुका हो सकता है
                $queued++;
            } catch (ValidationException $e) {
                $recipient->forceFill(['status' => R::Failed, 'failed_at' => now(), 'error_message' => mb_strimwidth((string) collect($e->errors())->flatten()->first(), 0, 500, '…')])->save();
            } catch (Throwable $e) {
                report($e);
                $recipient->forceFill(['status' => R::Pending])->save();   // अगले मिनट फिर कोशिश
            }
        }

        $this->tracker->recount($campaign);
        $this->finishIfDone($campaign->refresh());

        return $queued;
    }

    /** Pending खत्म → completed (queued वाले के status बाद में भी आते रहते हैं) */
    public function finishIfDone(Campaign $campaign): void
    {
        if ($campaign->status !== CampaignStatus::Running) {
            return;
        }
        $left = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Pending)->exists();
        if (! $left) {
            Campaign::query()->whereKey($campaign->id)->where('status', CampaignStatus::Running->value)
                ->update(['status' => CampaignStatus::Completed->value, 'completed_at' => now()]);
        }
    }

    /** Meta messaging limit: 24 घंटे में इस number से business-initiated (template) unique contacts */
    public function remainingToday(WhatsappNumber $number): int
    {
        $limit = $this->dailyLimit($number);
        if ($limit === null) {
            return PHP_INT_MAX;
        }
        $used = Message::query()->where('whatsapp_number_id', $number->id)
            ->where('direction', MessageDirection::Outbound)->where('type', MessageType::Template)
            ->where('created_at', '>=', now()->subDay())
            ->distinct()->count('contact_id');

        return max(0, $limit - $used);
    }

    public function dailyLimit(WhatsappNumber $number): ?int
    {
        $tier = strtoupper((string) $number->messaging_limit_tier);

        return array_key_exists($tier, self::TIERS) ? self::TIERS[$tier] : self::DEFAULT_LIMIT;
    }

    /** template_variables के placeholders ({{contact.first_name}} …) इस contact के लिए */
    private function values(Campaign $campaign, Contact $contact): array
    {
        $v = (array) $campaign->template_variables;
        $render = app(AutomationActions::class);
        $ctx = new AutomationContext('campaign', null, $contact);
        $r = fn ($x) => $render->render((string) $x, $ctx);

        return [
            'header_text' => isset($v['header_text']) && $v['header_text'] !== null ? $r($v['header_text']) : null,
            'body' => array_map($r, array_values((array) ($v['body'] ?? []))),
            'buttons' => array_map($r, (array) ($v['buttons'] ?? [])),
        ];
    }
}
