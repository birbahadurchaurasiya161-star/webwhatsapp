<?php

namespace App\Http\Resources\Tenant;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WhatsappAccount — access_token (Meta का secret) कभी response में नहीं */
class WhatsappAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'waba_id' => $this->waba_id,
            'status' => $this->status?->value,
            'currency' => $this->currency,
            'token_expires_at' => $this->token_expires_at?->toIso8601String(),
            'numbers' => $this->whenLoaded('numbers', fn () => $this->numbers->map(fn (WhatsappNumber $n) => [
                'id' => $n->id,
                'display_phone_number' => $n->display_phone_number,
                'verified_name' => $n->verified_name,
                'status' => $n->status?->value,
                'quality_rating' => $n->quality_rating?->value,
                'is_default' => (bool) $n->is_default,
            ])),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
