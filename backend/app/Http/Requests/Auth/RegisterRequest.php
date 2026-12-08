<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Registration form की server-side validation।
 * (Frontend भी जाँचता है, पर असली सुरक्षा यही है — browser की जाँच को कोई भी bypass कर सकता है)
 */
class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Validation से पहले डेटा साफ़ करना: फालतू spaces हटाना, email lowercase, phone से spaces/dashes हटाना */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => is_string($this->name) ? trim(preg_replace('/\s+/', ' ', $this->name)) : $this->name,
            'business_name' => is_string($this->business_name) ? trim(preg_replace('/\s+/', ' ', $this->business_name)) : $this->business_name,
            'email' => is_string($this->email) ? strtolower(trim($this->email)) : $this->email,
            'phone' => is_string($this->phone) ? preg_replace('/[\s\-().]/', '', $this->phone) : $this->phone,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'business_name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'string', 'email:rfc,strict', 'max:191', Rule::unique('users', 'email')],
            // E.164: + देश कोड + नंबर, कुल 8–15 अंक (जैसे +919876543210)
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'An account with this email already exists. Try signing in instead.',
            'phone.regex' => 'Enter a valid mobile number with country code, e.g. +919876543210.',
            'password.confirmed' => 'Passwords do not match.',
        ];
    }

    public function attributes(): array
    {
        return [
            'business_name' => 'business name',
            'phone' => 'mobile number',
        ];
    }
}
