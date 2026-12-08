<?php

namespace App\Http\Requests\Tenant;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Rules\ActiveTenantMember;
use App\Support\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Task create / update।
 * lead_id / contact_id (ULID) और assignee — सब current tenant के ही होने चाहिए, वरना 422।
 * Task एक समय में एक ही record (lead या contact) से जुड़ता है। Dates ISO-8601 (timezone के साथ)।
 */
class TaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // policy controller में
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('title')) {
            $this->merge(['title' => trim(preg_replace('/\s+/', ' ', (string) $this->input('title')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->route('task') ? 'sometimes' : 'required';

        return [
            'title' => [$required, 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'lead_id' => ['nullable', 'string', 'prohibits:contact_id', TenantRule::exists('leads', 'ulid')],
            'contact_id' => ['nullable', 'string', TenantRule::exists('contacts', 'ulid')],
            'assigned_user_id' => ['nullable', 'string', new ActiveTenantMember],
            'priority' => ['sometimes', Rule::enum(TaskPriority::class)],
            'status' => ['sometimes', Rule::enum(TaskStatus::class)],
            'due_at' => ['nullable', 'date'],
            'reminder_at' => ['nullable', 'date'],
        ];
    }

    /** Reminder: due date के बिना नहीं, और due के बाद नहीं (update में पुराना due भी देखते हैं) */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->filled('reminder_at')) {
                return;
            }
            /** @var Task|null $task */
            $task = $this->route('task');
            $due = $this->has('due_at') ? $this->input('due_at') : $task?->due_at;
            if (! $due) {
                $validator->errors()->add('reminder_at', 'Set a due date before adding a reminder.');
            } elseif (Carbon::parse($this->input('reminder_at'))->gt(Carbon::parse($due))) {
                $validator->errors()->add('reminder_at', 'The reminder must be on or before the due time.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['lead_id.prohibits' => 'Link the task to a lead or a contact, not both.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'lead_id' => 'lead',
            'contact_id' => 'contact',
            'assigned_user_id' => 'assigned user',
            'due_at' => 'due date',
            'reminder_at' => 'reminder',
        ];
    }
}
