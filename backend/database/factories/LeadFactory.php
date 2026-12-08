<?php

namespace Database\Factories;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->name(),
            'phone' => '+91'.fake()->unique()->numerify('8#########'),
            'requirement' => fake()->sentence(6),
            'status' => LeadStatus::New,
            'value' => fake()->randomFloat(2, 1000, 500000),
            'currency' => 'INR',
        ];
    }
}
