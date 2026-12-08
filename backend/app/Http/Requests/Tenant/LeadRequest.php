<?php

namespace App\Http\Requests\Tenant;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Rules\ActiveTenantMember;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lead create / update।
 * Frontend से आई हर ID (contact, lead source, team, assigned user) current tenant में ही होनी चाहिए —
 * वरना 422। tenant_id कभी input से नहीं लिया जाता।
 */
class LeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Lead|null $lead */
        $lead = $this->route('lead');
        $required = $lead ? 'sometimes' : 'required';

        return [
            'contact_id' => [$required, 'string', TenantRule::exists('contacts', 'ulid')],
            'title' => [$required, 'string', 'max:191'],
            'status' => ['sometimes', Rule::enum(LeadStatus::class)],
            'value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'currency' => ['nullable', 'string', 'size:3'],
            'lead_source_id' => ['nullable', 'integer', TenantRule::exists('lead_sources', softDeletes: false)],
            'team_id' => ['nullable', 'integer', TenantRule::exists('teams')],
            'assigned_user_id' => ['nullable', 'string', new ActiveTenantMember],
            'expected_close_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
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
        ];
    }
}
