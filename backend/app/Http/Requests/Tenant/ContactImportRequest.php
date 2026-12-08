<?php

namespace App\Http\Requests\Tenant;

use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /contacts/import (multipart)
 *   file                 CSV, अधिकतम 2 MB
 *   duplicate_action     skip (default) | update — workspace में पहले से मौजूद mobile पर
 *   default_country_code 91 — जिन numbers में country code नहीं (default: business का देश)
 */
class ContactImportRequest extends FormRequest
{
    public const MAX_KB = 2048;

    public function authorize(): bool
    {
        return true; // policy controller में
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.self::MAX_KB, 'mimes:csv,txt', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel,text/x-csv'],
            'duplicate_action' => ['nullable', Rule::in(['skip', 'update'])],
            'default_country_code' => ['nullable', 'regex:/^\+?[1-9]\d{0,3}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.max' => 'The CSV file may not be larger than 2 MB.',
            'file.mimes' => 'Please upload a .csv file.',
            'file.mimetypes' => 'Please upload a .csv file.',
            'default_country_code.regex' => 'Enter a country code like 91.',
        ];
    }

    public function dialCode(): ?string
    {
        $code = $this->validated('default_country_code');

        return $code
            ? ltrim((string) $code, '+')
            : PhoneNumber::dialCodeFor(app(CurrentTenant::class)->get()?->country_code);
    }
}
