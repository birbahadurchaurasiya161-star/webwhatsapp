<?php

namespace App\Services\Meta;

use App\Enums\LeadActivityType;
use App\Enums\LeadSourceType;
use App\Enums\LeadStatus;
use App\Enums\TenantUserStatus;
use App\Models\FacebookLeadForm;
use App\Models\FacebookPage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\TenantUser;
use App\Services\Leads\LeadService;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meta का एक lead (GET /{leadgen_id}) → CRM Lead।  हमेशा tenant context (CurrentTenant::runAs) के अंदर।
 *
 * Duplicate नियम:
 *  1. वही Facebook lead (leadgen_id) दोबारा → कुछ नहीं ("exists") — webhook retry / Sync सुरक्षित
 *  2. उसी phone या email की OPEN lead पहले से → नई lead नहीं; पुरानी की timeline में "Submitted again"
 *     (converted / lost lead हो तो नई lead बनती है — दोबारा पूछताछ = नया मौका)
 *  3. बाकी → नई lead: Source "Facebook", UTM facebook / paid_social / campaign, form का auto-assign
 */
class FacebookLeadImporter
{
    public const SOURCE = 'facebook_lead_ads';

    /** Graph से lead माँगते समय ये fields */
    public const FIELDS = 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,platform,is_organic';

    /** Standard Facebook form fields → Lead columns (बाकी सवाल "requirement" में) */
    private const NAME_KEYS = ['full_name', 'name'];

    private const PHONE_KEYS = ['phone_number', 'phone', 'mobile_number', 'whatsapp_number'];

    private const EMAIL_KEYS = ['email', 'work_email'];

    private const COMPANY_KEYS = ['company_name', 'company'];

    public function __construct(private readonly LeadService $leads) {}

    /**
     * @param  array<string, mixed>  $data  Graph lead object
     * @return 'created'|'duplicate'|'exists'
     */
    public function import(FacebookPage $page, FacebookLeadForm $form, array $data): string
    {
        $leadgenId = (string) ($data['id'] ?? '');
        if ($leadgenId === '') {
            throw new \InvalidArgumentException('Lead id missing.');
        }

        return DB::transaction(function () use ($page, $form, $data, $leadgenId): string {
            if (Lead::withTrashed()->where('external_source', self::SOURCE)->where('external_id', $leadgenId)->exists()) {
                return 'exists';
            }

            $fields = $this->fields($data['field_data'] ?? []);
            $tenant = app(CurrentTenant::class)->get();
            $dial = PhoneNumber::dialCodeFor($tenant?->country_code);

            $name = $this->pick($fields, self::NAME_KEYS)
                ?? trim(($fields['first_name'] ?? '').' '.($fields['last_name'] ?? '')) ?: null;
            $rawPhone = $this->pick($fields, self::PHONE_KEYS);
            $phone = $rawPhone ? (PhoneNumber::normalize($rawPhone, $dial) ?? mb_substr(preg_replace('/\s+/', '', $rawPhone), 0, 20)) : null;
            $email = $this->pick($fields, self::EMAIL_KEYS);
            $email = $email ? Str::lower(trim($email)) : null;

            $used = [...self::NAME_KEYS, ...self::PHONE_KEYS, ...self::EMAIL_KEYS, ...self::COMPANY_KEYS, 'first_name', 'last_name'];
            $answers = array_diff_key($fields, array_flip($used));

            $meta = [
                'leadgen_id' => $leadgenId,
                'page' => $page->name,
                'page_id' => $page->page_id,
                'form' => $form->name,
                'form_id' => $form->form_id,
                'ad' => $data['ad_name'] ?? null,
                'ad_id' => $data['ad_id'] ?? null,
                'adset' => $data['adset_name'] ?? null,
                'campaign' => $data['campaign_name'] ?? null,
                'campaign_id' => $data['campaign_id'] ?? null,
                'platform' => $data['platform'] ?? null,            // fb | ig
                'is_organic' => (bool) ($data['is_organic'] ?? false),
                'submitted_at' => isset($data['created_time']) ? CarbonImmutable::parse($data['created_time'])->utc()->toIso8601String() : null,
                'fields' => $fields,
            ];

            $existing = $this->findOpenDuplicate($phone, $email);
            if ($existing) {
                $attrs = $existing->custom_attributes ?? [];
                $seen = $attrs['facebook']['duplicate_leadgen_ids'] ?? [];
                if (! in_array($leadgenId, $seen, true)) {
                    $attrs['facebook'] = [...($attrs['facebook'] ?? []), 'duplicate_leadgen_ids' => [...array_slice($seen, -49), $leadgenId]];
                    $existing->forceFill(['custom_attributes' => $attrs])->save();
                    $this->leads->log($existing, null, LeadActivityType::Updated, "Submitted again via Facebook Lead Ad ({$form->name})", [
                        'facebook_form' => ['old' => null, 'new' => $form->name],
                        'answers' => ['old' => null, 'new' => $this->answersText($answers) ?: '—'],
                    ]);
                    $form->increment('duplicates_count');
                }

                return 'duplicate';
            }

            $campaign = $data['campaign_name'] ?? null;
            $this->leads->create([
                'name' => $name ? mb_substr($name, 0, 150) : null,
                'phone' => $phone,
                'email' => $email ? mb_substr($email, 0, 191) : null,
                'company' => ($c = $this->pick($fields, self::COMPANY_KEYS)) ? mb_substr($c, 0, 150) : null,
                'requirement' => $this->answersText($answers) ?: null,
                'lead_source_id' => $this->facebookSourceId(),
                'utm_source' => 'facebook',
                'utm_medium' => ($data['is_organic'] ?? false) ? 'organic' : 'paid_social',
                'utm_campaign' => $campaign ? mb_substr(Str::lower($campaign), 0, 150) : null,
                'assigned_user_id' => $this->activeAssignee($form),
                'external_source' => self::SOURCE,
                'external_id' => $leadgenId,
                'custom_attributes' => ['facebook' => $meta],
            ], null);

            $form->increment('leads_count', 1, ['last_lead_at' => now()]);
            $page->forceFill(['last_lead_at' => now()])->save();

            return 'created';
        });
    }

    /** [{name, values: [...]}] → ['full_name' => 'Asha', 'city' => 'Pune'] */
    private function fields(array $fieldData): array
    {
        $out = [];
        foreach ($fieldData as $f) {
            $key = Str::snake(Str::lower((string) ($f['name'] ?? '')));
            if ($key === '') {
                continue;
            }
            $out[mb_substr($key, 0, 80)] = mb_substr(implode(', ', array_map('strval', (array) ($f['values'] ?? []))), 0, 1000);
        }

        return $out;
    }

    private function pick(array $fields, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (filled($fields[$k] ?? null)) {
                return trim($fields[$k]);
            }
        }

        return null;
    }

    /** Custom सवाल-जवाब → पढ़ने लायक text ("Budget: 5 lakh\nCity: Pune") */
    private function answersText(array $answers): string
    {
        return mb_substr(collect($answers)
            ->filter(fn ($v) => filled($v))
            ->map(fn ($v, $k) => Str::of($k)->replace('_', ' ')->ucfirst()->limit(80).': '.$v)
            ->implode("\n"), 0, 5000);
    }

    private function findOpenDuplicate(?string $phone, ?string $email): ?Lead
    {
        if (! $phone && ! $email) {
            return null;
        }

        return Lead::query()
            ->whereIn('status', LeadStatus::openValues())
            ->where(fn ($q) => $q
                ->when($phone, fn ($q) => $q->orWhere('phone', $phone))
                ->when($email, fn ($q) => $q->orWhere('email', $email)))
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }

    private function facebookSourceId(): ?int
    {
        return LeadSource::query()->where('type', LeadSourceType::FacebookAds->value)
            ->orderByDesc('is_system')->orderBy('id')->value('id')
            ?? LeadSource::query()->where('slug', 'facebook')->value('id');
    }

    /** Form का default assignee — अगर अब भी इस workspace का active member है */
    private function activeAssignee(FacebookLeadForm $form): ?int
    {
        if (! $form->assigned_user_id) {
            return null;
        }

        return TenantUser::query()
            ->where('tenant_id', $form->tenant_id)
            ->where('user_id', $form->assigned_user_id)
            ->where('status', TenantUserStatus::Active)
            ->exists() ? $form->assigned_user_id : null;
    }
}
