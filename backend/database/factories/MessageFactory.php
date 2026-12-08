<?php

namespace Database\Factories;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            // tenant/contact/number हमेशा conversation से (एक ही tenant)
            'tenant_id' => fn (array $a) => Conversation::withoutTenantScope()->find($a['conversation_id'])->tenant_id,
            'contact_id' => fn (array $a) => Conversation::withoutTenantScope()->find($a['conversation_id'])->contact_id,
            'whatsapp_number_id' => fn (array $a) => Conversation::withoutTenantScope()->find($a['conversation_id'])->whatsapp_number_id,
            'direction' => MessageDirection::Inbound,
            'type' => MessageType::Text,
            'body' => fake()->sentence(),
            'wa_message_id' => 'wamid.'.fake()->unique()->regexify('[A-Za-z0-9]{32}'),
            'status' => MessageStatus::Received,
        ];
    }
}
