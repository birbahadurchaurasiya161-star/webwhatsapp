<?php

namespace Database\Factories;

use App\Enums\OptInStatus;
use App\Models\Contact;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->name(),
            'phone' => '+91'.fake()->unique()->numerify('9#########'),
            'country_code' => 'IN',
            'opt_in_status' => OptInStatus::OptedIn,
            'opted_in_at' => now(),
            'source' => 'manual',
        ];
    }
}
