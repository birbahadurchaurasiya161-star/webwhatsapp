<?php

namespace App\Http\Requests\Tenant;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Rules\ActiveTenantMember;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Lead create / update।
 * Frontend से आई हर ID (contact, lead source, team, assigned user) current tenant में ही होनी चाहिए —
 * वरना 422। tenant_id कभी input से नहीं लिया जाता।
 * Dates (follow_up_at, reminder_at) ISO-8601 में (timezone के साथ) आती हैं, UTC में save होती हैं।
 */
class LeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // policy controller में
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('phone')) {
            $raw = (string) $this->input('phone');
            $dial = PhoneNumber::dialCodeFor(app(CurrentTenant::class)->get()?->country_code);
            $this->merge(['phone' => PhoneNumber::normalize($raw, $dial) ?? preg_replace('/\s+/', '', $raw)]);
        }
        if ($this->filled('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $field) {
            if ($this->filled($field)) {
                $this->merge([$field => mb_strtolower(trim((string) $this->input($field)))]);
            }
        }
        foreach (['name', 'company'] as $field) {
            if ($this->filled($field)) {
                $this->merge([$field => trim(preg_replace('/\s+/', ' ', (string) $this->input($field)))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Lead|null $lead */
        $lead = $this->route('lead');
        $required = $lead ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'phone' => [$required, 'string', 'regex:'.PhoneNumber::E164],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'company' => ['nullable', 'string', 'max:150'],
            'requirement' => ['nullable', 'string', 'max:5000'],
            'status' => ['sometimes', Rule::enum(LeadStatus::class)],
            'lost_reason' => ['nullable', 'string', 'max:255'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'currency' => ['nullable', 'string', 'size:3'],
            'contact_id' => ['nullable', 'string', TenantRule::exists('contacts', 'ulid')],
            // Active source ही; update में lead का मौजूदा (अब बंद) source रखना ठीक है
            'lead_source_id' => ['nullable', 'integer', TenantRule::exists('lead_sources', softDeletes: false)
                ->where(fn ($q) => $q->where('is_active', true)->when($lead?->lead_source_id, fn ($q, int $id) => $q->orWhere('id', $id)))],
            'utm_source' => ['nullable', 'string', 'max:150'],
            'utm_medium' => ['nullable', 'string', 'max:150'],
            'utm_campaign' => ['nullable', 'string', 'max:150'],
            'team_id' => ['nullable', 'integer', TenantRule::exists('teams')],
            'assigned_user_id' => ['nullable', 'string', new ActiveTenantMember],
            'expected_close_date' => ['nullable', 'date_format:Y-m-d'],
            'follow_up_at' => ['nullable', 'date'],
            'reminder_at' => ['nullable', 'date'],
        ];
    }

    /** Reminder: follow-up के बिना नहीं, और follow-up के बाद नहीं (update में पुराना follow-up भी देखते हैं) */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->filled('reminder_at')) {
                return;
            }
            $followUp = $this->has('follow_up_at') ? $this->input('follow_up_at') : $this->route('lead')?->follow_up_at;
            if (! $followUp) {
                $validator->errors()->add('reminder_at', 'Set a follow-up date before adding a reminder.');
            } elseif (Carbon::parse($this->input('reminder_at'))->gt(Carbon::parse($followUp))) {
                $validator->errors()->add('reminder_at', 'The reminder must be on or before the follow-up time.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid mobile number with country code, e.g. +919876543210.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'contact_id' => 'contact',
            'lead_source_id' => 'lead source',
            'team_id' => 'team',
            'assigned_user_id' => 'assigned user',
            'follow_up_at' => 'follow-up date',
            'reminder_at' => 'reminder',
        ];
    }
}
