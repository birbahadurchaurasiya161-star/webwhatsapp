<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignRecipientStatus as R;
use App\Enums\CampaignStatus;
use App\Enums\MessageStatus;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Campaign message के status (Meta webhook / send result) → recipient + campaign report।
 * Status कभी पीछे नहीं जाता। Report के counters हमेशा recipients से गिने जाते हैं (कोई अनुमान नहीं)।
 *
 * Auto-pause (Meta के संकेत — आगे भेजना number / account को नुकसान पहुँचाता):
 *  131048 spam rate limit, 368 / 131031 account restricted / locked, 132015 / 132016 template paused / disabled,
 *  132001 template नहीं मिला, auth errors (0, 190 …), और बहुत ज़्यादा failures (≥ 20 में से आधे)।
 * 131050 → contact.marketing_opted_out_at (आगे की marketing campaigns से अपने-आप बाहर)।
 */
class CampaignTracker
{
    private const RANK = ['pending' => 0, 'queued' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    /** code → campaign pause का कारण */
    private const PAUSE_CODES = [
        '131048' => 'WhatsApp limited sending from this number because many messages were blocked or reported as spam. Review your audience and content before resuming.',
        '368' => 'Meta restricted this WhatsApp account for policy violations. Check WhatsApp Manager before resuming.',
        '131031' => 'This WhatsApp account is locked by Meta. Check WhatsApp Manager before resuming.',
        '132015' => 'Meta paused this template because of low quality. Use another approved template or wait for Meta to unpause it.',
        '132016' => 'Meta disabled this template because of low quality. Choose another approved template.',
        '132001' => 'The template no longer exists in this language or is not approved. Choose another template.',
        '190' => 'WhatsApp access is no longer valid. Reconnect WhatsApp in Integrations, then resume.',
        '0' => 'WhatsApp access is no longer valid. Reconnect WhatsApp in Integrations, then resume.',
        '131005' => 'WhatsApp access was denied. Reconnect WhatsApp in Integrations, then resume.',
    ];

    public const FAILURE_SAMPLE = 20;

    public function sync(Message $message): void
    {
        try {
            $this->apply($message);
        } catch (Throwable $e) {
            report($e);   // report की गड़बड़ी message भेजने / webhook को न रोके
        }
    }

    private function apply(Message $message): void
    {
        $recipient = CampaignRecipient::query()->where('campaign_id', $message->campaign_id)->where('message_id', $message->id)->first();
        if (! $recipient) {
            return;
        }

        $next = match ($message->status) {
            MessageStatus::Queued, MessageStatus::Accepted => R::Queued,
            MessageStatus::Sent => R::Sent,
            MessageStatus::Delivered => R::Delivered,
            MessageStatus::Read => R::Read,
            MessageStatus::Failed => R::Failed,
            default => null,
        };
        if (! $next) {
            return;
        }

        $current = $recipient->status->value;
        $advance = $next === R::Failed
            ? $current !== R::Failed->value && ($message->status === MessageStatus::Failed)
            : (self::RANK[$next->value] ?? 0) > (self::RANK[$current] ?? -1) && $current !== R::Failed->value;

        $recipient->fill([
            'sent_at' => $recipient->sent_at ?? $message->sent_at,
            'delivered_at' => $recipient->delivered_at ?? $message->delivered_at,
            'read_at' => $recipient->read_at ?? $message->read_at,
        ]);
        if ($advance) {
            $recipient->status = $next;
            if ($next === R::Failed) {
                $recipient->fill([
                    'failed_at' => $message->failed_at ?? now(),
                    'error_code' => $message->error_code,
                    'error_message' => mb_strimwidth((string) $message->error_message, 0, 500, '…') ?: 'The message could not be delivered.',
                ]);
            }
        }
        if (! $recipient->isDirty()) {
            return;
        }
        $recipient->save();

        $campaign = Campaign::query()->find($recipient->campaign_id);
        if (! $campaign) {
            return;
        }

        if ($advance && $next === R::Failed) {
            $this->onFailure($campaign, $recipient, (string) $message->error_code);
        }
        $this->recount($campaign);
    }

    private function onFailure(Campaign $campaign, CampaignRecipient $recipient, string $code): void
    {
        if ($code === '131050') {
            Contact::query()->whereKey($recipient->contact_id)->whereNull('marketing_opted_out_at')->update(['marketing_opted_out_at' => now()]);
        }

        if (isset(self::PAUSE_CODES[$code])) {
            $this->pause($campaign, self::PAUSE_CODES[$code]);

            return;
        }

        // बहुत ज़्यादा failures → रुको (गलत audience / template / number की समस्या)
        $done = CampaignRecipient::query()->where('campaign_id', $campaign->id)->whereIn('status', [R::Sent, R::Delivered, R::Read, R::Failed])->count();
        $failed = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Failed)->count();
        if ($done >= self::FAILURE_SAMPLE && $failed * 2 >= $done) {
            $this->pause($campaign, "Paused automatically: {$failed} of {$done} messages failed. Check the report for the reasons before resuming.");
        }
    }

    /** Running / scheduled campaign को रोको (कारण UI में दिखता है) */
    public function pause(Campaign $campaign, string $reason): void
    {
        Campaign::query()->whereKey($campaign->id)
            ->whereIn('status', [CampaignStatus::Running->value, CampaignStatus::Scheduled->value])
            ->update(['status' => CampaignStatus::Paused->value, 'pause_reason' => mb_strimwidth($reason, 0, 500, '…'), 'paused_at' => now()]);
    }

    /** Customer ने campaign message के बाद (7 दिन में) लिखा → replied */
    public function reply(Message $inbound): void
    {
        try {
            $recipient = CampaignRecipient::query()
                ->where('contact_id', $inbound->contact_id)
                ->whereNull('replied_at')
                ->whereIn('status', [R::Queued, R::Sent, R::Delivered, R::Read])
                ->where('updated_at', '>=', now()->subDays(7))
                ->latest('id')
                ->first();
            if (! $recipient) {
                return;
            }
            $recipient->forceFill(['replied_at' => $inbound->sent_at ?? now()])->save();
            if ($campaign = Campaign::query()->find($recipient->campaign_id)) {
                $this->recount($campaign);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Counters recipients से (हमेशा सही) */
    public function recount(Campaign $campaign): void
    {
        $by = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $n = fn (R ...$s) => (int) collect($s)->sum(fn (R $x) => $by[$x->value] ?? 0);

        Campaign::query()->whereKey($campaign->id)->update([
            'total_recipients' => $n(R::Pending, R::Queued, R::Sent, R::Delivered, R::Read, R::Failed),
            // "sent" = Meta ने भेजा (sent या आगे) — accepted / queued नहीं गिना
            'sent_count' => $n(R::Sent, R::Delivered, R::Read),
            'delivered_count' => $n(R::Delivered, R::Read),
            'read_count' => $n(R::Read),
            'failed_count' => $n(R::Failed),
            'skipped_count' => $n(R::Skipped),
            'replied_count' => CampaignRecipient::query()->where('campaign_id', $campaign->id)->whereNotNull('replied_at')->count(),
        ]);
    }
}
