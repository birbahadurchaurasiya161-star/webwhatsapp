<?php

namespace App\Http\Resources\Tenant;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Conversation */
class ConversationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'status' => $this->status?->value,
            'contact' => $this->whenLoaded('contact', fn () => [
                'id' => $this->contact->ulid,
                'name' => $this->contact->name,
                'phone' => $this->contact->phone,
            ]),
            'whatsapp_number' => $this->whenLoaded('whatsappNumber', fn () => $this->whatsappNumber?->display_phone_number),
            'assigned_agent' => $this->whenLoaded('assignedAgent', fn () => $this->assignedAgent?->display_name),
            'last_message_preview' => $this->last_message_preview,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'unread_count' => $this->unread_count,
            'window_expires_at' => $this->window_expires_at?->toIso8601String(),
        ];
    }
}
