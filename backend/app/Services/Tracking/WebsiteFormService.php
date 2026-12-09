<?php

namespace App\Services\Tracking;

use App\Enums\LeadActivityType;
use App\Enums\LeadSourceType;
use App\Enums\LeadStatus;
use App\Enums\TenantUserStatus;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\TenantUser;
use App\Models\TrackingLinkClick;
use App\Models\WebsiteForm;
use App\Services\Leads\LeadService;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Website form submission → Lead (हमेशा form के tenant context में)।
 *
 * Attribution (पहले वाला जीतता है):
 *  1. ytc (click id) → वही tracking link → UTM + video + campaign
 *  2. Form में आए utm_* (website ने URL से पकड़े) → LeadSource::matchUtm (youtube / yt → YouTube)
 *  3. कुछ नहीं → Source "Website"
 *
 * Duplicate: उसी phone / email की OPEN lead → नई नहीं; timeline में "Submitted website form again"।
 */
class WebsiteFormService
{
    public function __construct(private readonly LeadService $leads, private readonly CurrentTenant $current) {}

    /**
     * @param  array<string, mixed>  $input  validated
     * @return 'created'|'duplicate'
     */
    public function submit(WebsiteForm $form, array $input): string
    {
        return DB::transaction(function () use ($form, $input): string {
            $click = filled($input['ytc'] ?? null)
                ? TrackingLinkClick::query()->with('link')->where('click_id', (string) $input['ytc'])->lockForUpdate()->first()
                : null;
            $link = $click?->link;

            $utm = [
                'utm_source' => $this->clean($input['utm_source'] ?? null) ?? $link?->utm_source,
                'utm_medium' => $this->clean($input['utm_medium'] ?? null) ?? $link?->utm_medium,
                'utm_campaign' => $this->clean($input['utm_campaign'] ?? null) ?? $link?->utm_campaign,
            ];
            if ($link) {
                // Click id सबसे भरोसेमंद — link की UTM ही मानो
                $utm = ['utm_source' => $link->utm_source, 'utm_medium' => $link->utm_medium ?? $utm['utm_medium'], 'utm_campaign' => $link->utm_campaign ?? $utm['utm_campaign']];
            }

            $tracking = array_filter([
                'form' => $form->name,
                'page_url' => isset($input['page_url']) ? mb_substr((string) $input['page_url'], 0, 500) : null,
                'utm_content' => $this->clean($input['utm_content'] ?? null) ?? $link?->utm_content ?? $link?->youtube_video_id,
                'utm_term' => $this->clean($input['utm_term'] ?? null),
                'click_id' => $click?->click_id,
                'link' => $link?->name,
                'link_code' => $link?->code,
                'youtube_video_id' => $link?->youtube_video_id,
                'video_title' => $link?->video_title,
                'placement' => $link?->placement,
            ]);

            $dial = PhoneNumber::dialCodeFor($this->current->get()?->country_code);
            $phone = filled($input['phone'] ?? null) ? (PhoneNumber::normalize((string) $input['phone'], $dial) ?? mb_substr(preg_replace('/\s+/', '', (string) $input['phone']), 0, 20)) : null;
            $email = filled($input['email'] ?? null) ? Str::lower(trim((string) $input['email'])) : null;

            $form->forceFill(['submissions_count' => $form->submissions_count + 1, 'last_submission_at' => now()])->save();

            $existing = Lead::query()
                ->whereIn('status', LeadStatus::openValues())
                ->where(fn ($q) => $q->when($phone, fn ($q) => $q->orWhere('phone', $phone))->when($email, fn ($q) => $q->orWhere('email', $email)))
                ->latest('id')
                ->first();

            if ($existing) {
                $this->leads->log($existing, null, LeadActivityType::Updated, "Submitted website form again ({$form->name})", array_filter([
                    'message' => filled($input['message'] ?? null) ? ['old' => null, 'new' => Str::limit((string) $input['message'], 500)] : null,
                    'campaign' => $utm['utm_campaign'] ? ['old' => null, 'new' => $utm['utm_campaign']] : null,
                    'tracking_link' => $link ? ['old' => null, 'new' => $link->name] : null,
                ]));
                $click?->forceFill(['lead_id' => $existing->id])->save();

                return 'duplicate';
            }

            $lead = $this->leads->create([
                'name' => filled($input['name'] ?? null) ? mb_substr(trim((string) $input['name']), 0, 150) : null,
                'phone' => $phone,
                'email' => $email ? mb_substr($email, 0, 191) : null,
                'company' => filled($input['company'] ?? null) ? mb_substr(trim((string) $input['company']), 0, 150) : null,
                'requirement' => filled($input['message'] ?? null) ? mb_substr(trim((string) $input['message']), 0, 5000) : null,
                'lead_source_id' => $this->sourceId($utm['utm_source']),
                ...array_map(fn ($v) => $v ? mb_substr(Str::lower($v), 0, 150) : null, $utm),
                'assigned_user_id' => $this->activeMember($form->assigned_user_id),
                'custom_attributes' => ['tracking' => $tracking],
            ], null);

            if ($click) {
                $click->forceFill(['lead_id' => $lead->id])->save();
                $link?->increment('leads_count');
            }

            return 'created';
        });
    }

    private function sourceId(?string $utmSource): ?int
    {
        return LeadSource::matchUtm($utmSource)?->id
            ?? LeadSource::query()->where('type', LeadSourceType::Website->value)->orderByDesc('is_system')->value('id');
    }

    private function clean(mixed $value): ?string
    {
        $v = trim((string) $value);

        return $v === '' ? null : mb_substr($v, 0, 150);
    }

    private function activeMember(?int $userId): ?int
    {
        return $userId && TenantUser::query()->where('tenant_id', $this->current->id())->where('user_id', $userId)
            ->where('status', TenantUserStatus::Active)->exists() ? $userId : null;
    }
}
