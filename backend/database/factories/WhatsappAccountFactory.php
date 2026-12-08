<?php

namespace Database\Factories;

use App\Enums\WhatsappAccountStatus;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WhatsappAccount>
 */
class WhatsappAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'waba_id' => fake()->unique()->numerify('1###############'),
            'name' => fake()->company(),
            'currency' => 'INR',
            'access_token' => 'TEST-'.Str::random(40),   // नकली test token
            'status' => WhatsappAccountStatus::Active,
        ];
    }
}
