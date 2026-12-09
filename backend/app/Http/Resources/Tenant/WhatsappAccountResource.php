<?php

namespace App\Http\Resources\Tenant;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WhatsappAccount — access_token / PIN (secrets) कभी response में नहीं */
class WhatsappAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'waba_id' => $this->waba_id,
            'provider' => $this->provider,
            'connection_method' => $this->connection_method,
            'status' => $this->status?->value,
            'currency' => $this->currency,
            'meta_business_id' => $this->meta_business_id,
            'account_review_status' => $this->account_review_status,
            'business_verification_status' => $this->business_verification_status,
            'token_type' => $this->token_type,
            'token_expires_at' => $this->token_expires_at?->toIso8601String(),
            'has_token' => filled($this->access_token),
            'granted_scopes' => $this->granted_scopes ?? [],
            'webhook_subscribed_at' => $this->webhook_subscribed_at?->toIso8601String(),
            'last_health_check_at' => $this->last_health_check_at?->toIso8601String(),
            'last_error' => $this->last_error,
            'connected_by' => $this->whenLoaded('connectedBy', fn () => $this->connectedBy?->name),
            'numbers' => $this->whenLoaded('numbers', fn () => $this->numbers->map(fn (WhatsappNumber $n) => [
                'id' => $n->id,
                'phone_number_id' => $n->phone_number_id,
                'display_phone_number' => $n->display_phone_number,
                'verified_name' => $n->verified_name,
                'name_status' => $n->name_status,
                'code_verification_status' => $n->code_verification_status,
                'status' => $n->status?->value,
                'quality_rating' => $n->quality_rating?->value,
                'messaging_limit_tier' => $n->messaging_limit_tier,
                'throughput_level' => $n->throughput_level,
                'is_test_number' => (bool) $n->is_test_number,
                'is_registered' => $n->registered_at !== null,
                'is_default' => (bool) $n->is_default,
                'last_synced_at' => $n->last_synced_at?->toIso8601String(),
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
