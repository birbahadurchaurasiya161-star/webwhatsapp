<?php

namespace App\Http\Resources\Tenant;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contact — public id = ULID; tenant_id / numeric id कभी बाहर नहीं */
class ContactResource extends JsonResource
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
            'address' => $this->address,
            'country_code' => $this->country_code,
            'opt_in_status' => $this->opt_in_status?->value,
            'source' => $this->source,
            'customer_since' => $this->customer_since?->toIso8601String(),
            'custom_attributes' => $this->custom_attributes ?? (object) [],
            'owner' => $this->whenLoaded('owner', fn () => $this->owner
                ? ['id' => $this->owner->ulid, 'name' => $this->owner->name]
                : null),
            'leads_count' => $this->whenCounted('leads'),
            'conversations_count' => $this->whenCounted('conversations'),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
