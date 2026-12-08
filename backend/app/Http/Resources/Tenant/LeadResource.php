<?php

namespace App\Http\Resources\Tenant;

use App\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Lead */
class LeadResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'title' => $this->title,
            'status' => $this->status?->value,
            'value' => $this->value,
            'currency' => $this->currency,
            'contact' => $this->whenLoaded('contact', fn () => [
                'id' => $this->contact->ulid,
                'name' => $this->contact->name,
                'phone' => $this->contact->phone,
            ]),
            'source' => $this->whenLoaded('source', fn () => $this->source
                ? ['id' => $this->source->id, 'name' => $this->source->name]
                : null),
            'assigned_user' => $this->whenLoaded('assignedUser', fn () => $this->assignedUser
                ? ['id' => $this->assignedUser->ulid, 'name' => $this->assignedUser->name]
                : null),
            'team' => $this->whenLoaded('team', fn () => $this->team
                ? ['id' => $this->team->id, 'name' => $this->team->name]
                : null),
            'expected_close_date' => $this->expected_close_date?->toDateString(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
