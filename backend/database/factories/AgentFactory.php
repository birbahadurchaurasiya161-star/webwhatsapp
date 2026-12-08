<?php

namespace Database\Factories;

use App\Enums\AgentAvailability;
use App\Models\Agent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Agent>
 */
class AgentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'user_id' => User::factory(),
            'display_name' => fake()->firstName(),
            'availability' => AgentAvailability::Online,
            'max_concurrent_chats' => 10,
            'is_active' => true,
        ];
    }
}
