<?php

namespace App\Services\WhatsApp\Meta;

use App\Services\WhatsApp\Events\AccountUpdated;
use App\Services\WhatsApp\Events\InboundMessage;
use App\Services\WhatsApp\Events\NumberUpdated;
use App\Services\WhatsApp\Events\StatusUpdate;
use App\Services\WhatsApp\Events\TemplateStatusChanged;
use App\Services\WhatsApp\Events\WebhookEvent;
use Carbon\CarbonImmutable;

/**
 * Meta webhook payload (object = whatsapp_business_account) → normalized events।
 *
 * {object, entry: [{id: WABA_ID, changes: [{field, value}]}]}
 *  - field "messages": value.metadata.phone_number_id + contacts[] + messages[] / statuses[] / errors[]
 *  - template / quality / account fields: value में event + ids
 *
 * गलत / अधूरा data चुपचाप छोड़ा जाता है (एक खराब item पूरे batch को न रोके)।
 */
class MetaWebhookParser
{
    private const TEMPLATE_FIELDS = ['message_template_status_update', 'message_template_quality_update', 'template_category_update', 'message_template_components_update'];

    private const NUMBER_FIELDS = ['phone_number_quality_update', 'phone_number_name_update'];

    /** @return list<WebhookEvent> */
    public function parse(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return [];
        }

        $events = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $wabaId = isset($entry['id']) ? (string) $entry['id'] : null;
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $time = (int) ($entry['time'] ?? $value['timestamp'] ?? 0);

                array_push($events, ...match (true) {
                    $field === 'messages' => $this->messages($wabaId, $value),
                    in_array($field, self::TEMPLATE_FIELDS, true) && $wabaId !== null => [$this->template($wabaId, $field, $value, $time)],
                    in_array($field, self::NUMBER_FIELDS, true) && $wabaId !== null => [$this->number($wabaId, $field, $value, $time)],
                    $wabaId !== null && $field !== '' => [new AccountUpdated($wabaId, $field, isset($value['event']) ? (string) $value['event'] : null, $time, $value)],
                    default => [],
                });
            }
        }

        return $events;
    }

    /** @return list<WebhookEvent> */
    private function messages(?string $wabaId, array $value): array
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($phoneNumberId === '') {
            return [];
        }

        // contacts[] : wa_id / user_id → profile name
        $profiles = [];
        foreach ((array) ($value['contacts'] ?? []) as $c) {
            $key = (string) ($c['wa_id'] ?? $c['user_id'] ?? '');
            if ($key !== '') {
                $profiles[$key] = ['name' => $c['profile']['name'] ?? null, 'bsuid' => $c['user_id'] ?? null];
            }
        }

        $events = [];
        foreach ((array) ($value['messages'] ?? []) as $m) {
            if (! isset($m['id'])) {
                continue;
            }
            $from = isset($m['from']) ? (string) $m['from'] : null;
            $profile = $profiles[$from ?? ''] ?? $profiles[(string) ($m['from_user_id'] ?? '')] ?? [];
            $type = (string) ($m['type'] ?? 'unsupported');
            $media = null;
            if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) && isset($m[$type]['id'])) {
                $media = array_filter([
                    'id' => (string) $m[$type]['id'],
                    'mime_type' => $m[$type]['mime_type'] ?? null,
                    'sha256' => $m[$type]['sha256'] ?? null,
                    'caption' => $m[$type]['caption'] ?? null,
                    'filename' => $m[$type]['filename'] ?? null,
                ], fn ($v) => $v !== null);
            }

            $events[] = new InboundMessage(
                phoneNumberIdValue: $phoneNumberId,
                wabaIdValue: $wabaId,
                providerMessageId: (string) $m['id'],
                fromWaId: $from,
                fromBsuid: isset($m['from_user_id']) ? (string) $m['from_user_id'] : ($profile['bsuid'] ?? null),
                profileName: isset($profile['name']) ? mb_substr((string) $profile['name'], 0, 150) : null,
                messageType: $type,
                text: $this->text($type, $m),
                media: $media,
                contextMessageId: isset($m['context']['id']) ? (string) $m['context']['id'] : null,
                timestamp: $this->time($m['timestamp'] ?? null),
                raw: $m,
            );
        }

        foreach ((array) ($value['statuses'] ?? []) as $s) {
            if (! isset($s['id'], $s['status'])) {
                continue;
            }
            $error = $s['errors'][0] ?? null;
            $events[] = new StatusUpdate(
                phoneNumberIdValue: $phoneNumberId,
                wabaIdValue: $wabaId,
                providerMessageId: (string) $s['id'],
                status: strtolower((string) $s['status']),
                recipientId: isset($s['recipient_id']) ? (string) $s['recipient_id'] : (isset($s['recipient_user_id']) ? (string) $s['recipient_user_id'] : null),
                timestamp: $this->time($s['timestamp'] ?? null),
                errorCode: isset($error['code']) ? (string) $error['code'] : null,
                errorTitle: isset($error['title']) ? mb_substr((string) $error['title'], 0, 255) : null,
                errorDetails: isset($error['error_data']['details']) ? mb_substr((string) $error['error_data']['details'], 0, 500) : (isset($error['message']) ? mb_substr((string) $error['message'], 0, 500) : null),
                pricing: is_array($s['pricing'] ?? null) ? $s['pricing'] : null,
                raw: $s,
            );
        }

        return $events;
    }

    private function template(string $wabaId, string $field, array $v, int $time): TemplateStatusChanged
    {
        return new TemplateStatusChanged(
            wabaIdValue: $wabaId,
            field: $field,
            providerTemplateId: isset($v['message_template_id']) ? (string) $v['message_template_id'] : null,
            name: $v['message_template_name'] ?? null,
            language: $v['message_template_language'] ?? null,
            status: isset($v['event']) && $field === 'message_template_status_update' ? strtoupper((string) $v['event']) : null,
            category: $v['new_category'] ?? null,
            qualityScore: $v['new_quality_score'] ?? null,
            reason: isset($v['reason']) && $v['reason'] !== 'NONE' ? (string) $v['reason'] : null,
            timestamp: $time,
            raw: $v,
        );
    }

    private function number(string $wabaId, string $field, array $v, int $time): NumberUpdated
    {
        return new NumberUpdated(
            wabaIdValue: $wabaId,
            field: $field,
            displayPhoneNumber: isset($v['display_phone_number']) ? (string) $v['display_phone_number'] : null,
            event: isset($v['event']) ? (string) $v['event'] : ($v['decision'] ?? null),
            currentLimit: $v['current_limit'] ?? $v['max_daily_conversation_per_phone'] ?? null,
            requestedName: $v['requested_verified_name'] ?? null,
            timestamp: $time,
            raw: $v,
        );
    }

    /** Preview text (inbox list / search) — type के हिसाब से */
    private function text(string $type, array $m): ?string
    {
        $text = match ($type) {
            'text' => $m['text']['body'] ?? null,
            'image', 'video', 'document' => $m[$type]['caption'] ?? null,
            'button' => $m['button']['text'] ?? null,
            'interactive' => $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? null,
            'reaction' => $m['reaction']['emoji'] ?? null,
            'location' => trim(($m['location']['name'] ?? '').' '.($m['location']['address'] ?? '')) ?: null,
            default => null,
        };

        return $text === null ? null : mb_substr((string) $text, 0, 4096);
    }

    private function time(mixed $ts): CarbonImmutable
    {
        return is_numeric($ts) ? CarbonImmutable::createFromTimestampUTC((int) $ts) : CarbonImmutable::now();
    }
}
