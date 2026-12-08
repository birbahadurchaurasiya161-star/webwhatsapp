<?php

namespace App\Http\Requests\Tenant;

use App\Enums\OptInStatus;
use App\Models\Contact;
use App\Rules\ActiveTenantMember;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Contact create / update।
 * ध्यान दें: tenant_id यहाँ कभी नहीं — वो हमेशा current tenant से आता है।
 *
 * Duplicate जाँच (सिर्फ़ इसी tenant में; दूसरे business में वही phone/email चल सकता है):
 *  - phone: create पर active contacts से; deleted contact का phone हो तो ContactService उसे restore करता है।
 *           update पर deleted contacts से भी (DB में (tenant_id, phone) unique है)।
 *  - email: active contacts से।
 */
class ContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // permission controller में policy से
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $raw = (string) $this->input('phone');
            $dial = PhoneNumber::dialCodeFor(app(CurrentTenant::class)->get()?->country_code);
            // Normalize न हो पाए तो जैसा था वैसा — regex rule सही error देगा
            $this->merge(['phone' => PhoneNumber::normalize($raw, $dial) ?? preg_replace('/\s+/', '', $raw)]);
        }
        if ($this->filled('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
        foreach (['name', 'company', 'address'] as $field) {
            if ($this->filled($field)) {
                $this->merge([$field => trim(preg_replace('/\s+/', ' ', (string) $this->input($field)))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Contact|null $contact */
        $contact = $this->route('contact');
        $required = $contact ? 'sometimes' : 'required';

        $phoneUnique = TenantRule::unique('contacts', 'phone')->ignore($contact?->getKey());
        if (! $contact) {
            $phoneUnique->whereNull('deleted_at');
        }

        return [
            'name' => [$required, 'string', 'max:150'],
            'phone' => [$required, 'string', 'regex:'.PhoneNumber::E164, $phoneUnique],
            'email' => [
                'nullable', 'email:rfc', 'max:191',
                TenantRule::unique('contacts', 'email')->whereNull('deleted_at')->ignore($contact?->getKey()),
            ],
            'company' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'opt_in_status' => ['sometimes', Rule::enum(OptInStatus::class)],
            'source' => ['nullable', 'string', 'max:30'],
            'custom_attributes' => ['nullable', 'array', 'max:50'],
            // Owner (team member ULID) — दूसरे business का user या inactive member नहीं
            'owner_id' => ['sometimes', 'nullable', 'string', new ActiveTenantMember],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid mobile number with country code, e.g. +919876543210.',
            'phone.unique' => 'A contact with this phone number already exists in your workspace.',
            'email.unique' => 'A contact with this email already exists in your workspace.',
        ];
    }
}
