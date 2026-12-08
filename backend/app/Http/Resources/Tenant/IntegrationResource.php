<?php

namespace App\Http\Resources\Tenant;

use App\Models\Integration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Integration — credentials (API keys) कभी response में नहीं, सिर्फ़ "हैं या नहीं" */
class IntegrationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'name' => $this->name,
            'status' => $this->status?->value,
            'has_credentials' => $this->getRawOriginal('credentials') !== null,
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'last_error' => $this->last_error,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
