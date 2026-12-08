<?php

namespace Database\Factories;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'email' => fake()->companyEmail(),
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
            'currency' => 'INR',
            'locale' => 'en',
            'status' => TenantStatus::Active,
        ];
    }
}
