<?php

namespace App\Http\Resources\Tenant;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Task — public id = ULID; tenant_id / numeric ids कभी बाहर नहीं */
class TaskResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = fn (string $relation) => $this->whenLoaded($relation, fn () => $this->{$relation}
            ? ['id' => $this->{$relation}->ulid, 'name' => $this->{$relation}->name]
            : null);

        return [
            'id' => $this->ulid,
            'title' => $this->title,
            'description' => $this->description,
            'priority' => $this->priority?->value,
            'status' => $this->status?->value,
            'due_at' => $this->due_at?->toIso8601String(),
            'reminder_at' => $this->reminder_at?->toIso8601String(),
            'reminder_sent_at' => $this->reminder_sent_at?->toIso8601String(),
            'is_overdue' => $this->isOverdue(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'lead' => $this->whenLoaded('lead', fn () => $this->lead
                ? ['id' => $this->lead->ulid, 'name' => $this->lead->name, 'phone' => $this->lead->phone, 'status' => $this->lead->status?->value]
                : null),
            'contact' => $this->whenLoaded('contact', fn () => $this->contact
                ? ['id' => $this->contact->ulid, 'name' => $this->contact->name, 'phone' => $this->contact->phone, 'is_customer' => $this->contact->customer_since !== null]
                : null),
            'assigned_user' => $user('assignedUser'),
            'created_by' => $user('creator'),
            'completed_by' => $user('completer'),
            'is_mine' => $this->created_by !== null && $this->created_by === $request->user()?->getKey(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
