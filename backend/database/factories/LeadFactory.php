<?php

namespace Database\Factories;

use App\Enums\LeadStatus;
use App\Models\Contact;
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
            // contact हमेशा उसी tenant का (cross-tenant link कभी नहीं)
            'contact_id' => fn (array $a) => Contact::factory()->create(['tenant_id' => $a['tenant_id']]),
            'title' => fake()->sentence(4),
            'status' => LeadStatus::New,
            'value' => fake()->randomFloat(2, 1000, 500000),
            'currency' => 'INR',
        ];
    }
}
