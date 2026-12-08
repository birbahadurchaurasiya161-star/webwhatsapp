<?php

namespace App\Http\Resources\Tenant;

use App\Models\LeadNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LeadNote */
class LeadNoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'user' => $this->user ? ['id' => $this->user->ulid, 'name' => $this->user->name] : null,
            'is_mine' => $this->user_id !== null && $this->user_id === $request->user()?->getKey(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
