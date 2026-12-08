<?php

namespace App\Http\Requests\Tenant;

use App\Enums\LeadSourceType;
use App\Models\LeadSource;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Custom lead source create / update।
 * Name इसी workspace में unique (दूसरे workspace में वही नाम हो सकता है)।
 * System (default) source का type नहीं बदलता — dashboard widgets उसी पर निर्भर हैं।
 */
class LeadSourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // policy controller में
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('name')) {
            $this->merge(['name' => trim(preg_replace('/\s+/', ' ', (string) $this->input('name')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var LeadSource|null $source */
        $source = $this->route('lead_source');

        return [
            'name' => [$source ? 'sometimes' : 'required', 'string', 'min:2', 'max:100',
                TenantRule::unique('lead_sources', 'name')->ignore($source?->getKey())],
            'type' => ['sometimes', Rule::enum(LeadSourceType::class)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $source = $this->route('lead_source');
            if ($source instanceof LeadSource && $source->is_system && $this->has('type')
                && $this->input('type') !== $source->type?->value) {
                $validator->errors()->add('type', 'The channel of a default source cannot be changed.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.unique' => 'A lead source with this name already exists.'];
    }
}
