<?php

namespace Database\Factories;

use App\Enums\QualityRating;
use App\Enums\WhatsappNumberStatus;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WhatsappNumber>
 */
class WhatsappNumberFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'whatsapp_account_id' => fn (array $a) => WhatsappAccount::factory()->create(['tenant_id' => $a['tenant_id']]),
            'phone_number_id' => fake()->unique()->numerify('1##############'),
            'display_phone_number' => '+91 '.fake()->numerify('9#### #####'),
            'verified_name' => fake()->company(),
            'quality_rating' => QualityRating::Green,
            'status' => WhatsappNumberStatus::Connected,
            'is_default' => true,
        ];
    }
}
