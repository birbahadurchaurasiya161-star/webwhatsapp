<?php

namespace Database\Factories;

use App\Enums\AssignmentStrategy;
use App\Models\Team;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->unique()->randomElement(['Sales', 'Support', 'Billing', 'Onboarding', 'Retention']),
            'assignment_strategy' => AssignmentStrategy::RoundRobin,
            'is_active' => true,
        ];
    }
}
