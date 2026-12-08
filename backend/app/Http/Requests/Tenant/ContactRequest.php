<?php

namespace App\Http\Requests\Tenant;

use App\Enums\OptInStatus;
use App\Models\Contact;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Contact create / update।
 * ध्यान दें: tenant_id यहाँ कभी नहीं — वो हमेशा current tenant से आता है।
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
            $this->merge(['phone' => preg_replace('/[\s\-().]/', '', (string) $this->input('phone'))]);
        }
        if ($this->has('email') && $this->input('email') !== null) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Contact|null $contact */
        $contact = $this->route('contact');
        $required = $contact ? 'sometimes' : 'required';

        return [
            'name' => ['nullable', 'string', 'max:150'],
            'phone' => [
                $required, 'string', 'regex:/^\+[1-9]\d{7,14}$/',
                // एक tenant में एक phone एक ही बार; दूसरे tenant में वही phone चल सकता है
                TenantRule::unique('contacts', 'phone')->ignore($contact?->getKey()),
            ],
            'email' => ['nullable', 'email', 'max:191'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'opt_in_status' => ['sometimes', Rule::enum(OptInStatus::class)],
            'source' => ['nullable', 'string', 'max:30'],
            'custom_attributes' => ['nullable', 'array', 'max:50'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter the phone number with country code, e.g. +919876543210.',
            'phone.unique' => 'A contact with this phone number already exists in your workspace.',
        ];
    }
}
