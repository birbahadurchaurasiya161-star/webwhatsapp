<?php

namespace Database\Factories;

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\WhatsappNumber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'contact_id' => fn (array $a) => Contact::factory()->create(['tenant_id' => $a['tenant_id']]),
            'whatsapp_number_id' => fn (array $a) => WhatsappNumber::factory()->create(['tenant_id' => $a['tenant_id']]),
            'status' => ConversationStatus::Open,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
            'window_expires_at' => now()->addDay(),
        ];
    }
}
