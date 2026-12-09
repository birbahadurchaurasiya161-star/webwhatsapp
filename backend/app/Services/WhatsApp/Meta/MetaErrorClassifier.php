<?php

namespace App\Services\WhatsApp\Meta;

use App\Services\WhatsApp\WhatsAppProviderException as E;

/**
 * Meta Graph / WhatsApp Cloud API error codes → kind + साफ़ message।
 * Source: developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes
 * (नए / अनजान codes: HTTP status से अंदाज़ा — 5xx transient, 429 rate, बाकी invalid)
 */
class MetaErrorClassifier
{
    private const AUTH = [0, 10, 102, 190, 131005];

    private const RATE = [4, 17, 32, 613, 80007, 130429, 131048, 131056, 133016];

    private const TRANSIENT = [1, 2, 131000, 131016, 133004];

    private const RECIPIENT = [131021, 131026, 131050];

    private const POLICY = [368, 130472, 131031, 131042, 131045, 131047, 131049, 131051, 131052, 131053, 131057, 132000, 132001, 132005, 132007, 132012, 132015, 132016, 132068, 132069, 133005, 133006, 133008, 133009, 133010, 133015];

    private const MESSAGES = [
        131047 => 'More than 24 hours have passed since the customer last replied. Send an approved template instead.',
        131026 => 'This message could not be delivered. The number may not be on WhatsApp or may not accept messages.',
        131021 => 'You cannot send a message to your own business number.',
        131050 => 'This customer has stopped receiving marketing messages from your business.',
        131049 => 'WhatsApp did not deliver this marketing message to keep the customer’s experience healthy. Try again later.',
        131031 => 'This WhatsApp Business Account is locked. Check Meta Business Suite for details.',
        131042 => 'There is a payment problem on this WhatsApp Business Account. Add or fix the payment method in Meta Business Suite.',
        131056 => 'Too many messages were sent to this customer in a short time. Please wait a moment.',
        130429 => 'WhatsApp sending rate limit reached for this number. Messages will retry shortly.',
        131048 => 'WhatsApp limited sending from this number because many messages were blocked or reported as spam.',
        132000 => 'The template variables do not match the approved template.',
        132001 => 'This template does not exist in this language, or is not approved yet.',
        132015 => 'This template is paused because of low quality.',
        132016 => 'This template is disabled because of low quality.',
        368 => 'This WhatsApp Business Account is temporarily blocked for policy violations.',
        190 => 'WhatsApp access has expired or was removed. Please reconnect WhatsApp.',
        131005 => 'WhatsApp permission was removed. Please reconnect WhatsApp.',
        133016 => 'Too many registration attempts for this number. Try again later.',
        133005 => 'The two-step verification PIN does not match.',
    ];

    /** @param  array<string, mixed>  $error  Graph error object */
    public static function fromGraph(array $error, int $httpStatus, ?int $retryAfter = null): E
    {
        $code = isset($error['code']) ? (int) $error['code'] : null;
        $details = $error['error_data']['details'] ?? $error['error_user_msg'] ?? $error['message'] ?? null;
        $kind = self::kind($code, $error['type'] ?? null, $httpStatus);

        $message = ($code !== null ? self::MESSAGES[$code] ?? null : null) ?? match ($kind) {
            E::AUTH => 'WhatsApp access is no longer valid. Please reconnect WhatsApp.',
            E::RATE => 'WhatsApp rate limit reached. Please try again shortly.',
            E::TRANSIENT => 'WhatsApp is temporarily unavailable. Please try again.',
            default => (string) ($error['error_user_msg'] ?? $error['message'] ?? 'WhatsApp request failed.'),
        };

        return new E($message, $kind, $code !== null ? (string) $code : null, is_string($details) ? mb_substr($details, 0, 500) : null, $httpStatus, $retryAfter);
    }

    public static function kind(?int $code, ?string $type, int $httpStatus): string
    {
        return match (true) {
            $code !== null && in_array($code, self::AUTH, true), $code !== null && $code >= 200 && $code <= 299 => E::AUTH,
            $code !== null && in_array($code, self::RATE, true), $httpStatus === 429 => E::RATE,
            $code !== null && in_array($code, self::RECIPIENT, true) => E::RECIPIENT,
            $code !== null && in_array($code, self::POLICY, true), $code !== null && $code >= 132000 && $code < 133000 => E::POLICY,
            $code !== null && in_array($code, self::TRANSIENT, true), $httpStatus >= 500 => E::TRANSIENT,
            $httpStatus === 401 => E::AUTH,
            default => E::INVALID,
        };
    }
}
