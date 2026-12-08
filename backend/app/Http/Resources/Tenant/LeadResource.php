<?php

namespace App\Http\Resources\Tenant;

use App\Enums\LeadStatus;
use App\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Lead — public id = ULID; tenant_id / numeric ids (contact, user) कभी बाहर नहीं */
class LeadResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'company' => $this->company,
            'requirement' => $this->requirement,
            'status' => $this->status?->value,
            'value' => $this->value,
            'currency' => $this->currency,
            'contact' => $this->whenLoaded('contact', fn () => $this->contact ? [
                'id' => $this->contact->ulid,
                'name' => $this->contact->name,
                'phone' => $this->contact->phone,
                'is_customer' => $this->contact->customer_since !== null,
            ] : null),
            'source' => $this->whenLoaded('source', fn () => $this->source
                ? ['id' => $this->source->id, 'name' => $this->source->name]
                : null),
            'utm_source' => $this->utm_source,
            'utm_medium' => $this->utm_medium,
            'utm_campaign' => $this->utm_campaign,
            'assigned_user' => $this->whenLoaded('assignedUser', fn () => $this->assignedUser
                ? ['id' => $this->assignedUser->ulid, 'name' => $this->assignedUser->name]
                : null),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator
                ? ['id' => $this->creator->ulid, 'name' => $this->creator->name]
                : null),
            'team' => $this->whenLoaded('team', fn () => $this->team
                ? ['id' => $this->team->id, 'name' => $this->team->name]
                : null),
            'expected_close_date' => $this->expected_close_date?->toDateString(),
            'follow_up_at' => $this->follow_up_at?->toIso8601String(),
            'reminder_at' => $this->reminder_at?->toIso8601String(),
            'reminder_sent_at' => $this->reminder_sent_at?->toIso8601String(),
            'is_overdue' => $this->follow_up_at !== null && $this->follow_up_at->isPast()
                && ! ($this->status instanceof LeadStatus && $this->status->isClosed()),
            'converted_at' => $this->converted_at?->toIso8601String(),
            'lost_at' => $this->lost_at?->toIso8601String(),
            'lost_reason' => $this->lost_reason,
            'notes_count' => $this->whenCounted('notes'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
