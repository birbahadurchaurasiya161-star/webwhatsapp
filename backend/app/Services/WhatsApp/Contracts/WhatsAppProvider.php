<?php

namespace App\Services\WhatsApp\Contracts;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\Data\AccountSnapshot;
use App\Services\WhatsApp\Data\ConnectedAccount;
use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\Data\NumberSnapshot;
use App\Services\WhatsApp\Data\OnboardingPayload;
use App\Services\WhatsApp\Data\OutboundMessage;
use App\Services\WhatsApp\Data\SendResult;
use App\Services\WhatsApp\Data\TemplateDraft;
use App\Services\WhatsApp\Data\TemplateSnapshot;
use App\Services\WhatsApp\Data\TokenStatus;
use App\Services\WhatsApp\Events\WebhookEvent;
use App\Services\WhatsApp\WhatsAppProviderException;

/**
 * WhatsApp provider contract — Meta Cloud API अभी; बाद में कोई भी BSP (360dialog, Gupshup, Twilio…)।
 * Domain services सिर्फ़ यही जानते हैं; provider के URLs / error codes बाहर नहीं आते।
 * हर method गलती पर WhatsAppProviderException (kind: auth | rate | transient | policy | recipient | invalid | config)।
 *
 * @throws WhatsAppProviderException
 */
interface WhatsAppProvider
{
    public function key(): string;

    public function isConfigured(): bool;

    // ── Onboarding / account ──

    public function completeSignup(OnboardingPayload $payload): ConnectedAccount;

    /**
     * पहले से बना token (Meta developer test setup / system user token) से WABA जोड़ना —
     * token की validity, app, permissions और WABA access provider पर जाँचे जाते हैं।
     *
     * @param  list<string>  $phoneNumberIds
     */
    public function connectWithToken(string $accessToken, string $wabaId, array $phoneNumberIds = []): ConnectedAccount;

    /** Stored token अभी valid है? (expiry, permissions) */
    public function checkToken(WhatsappAccount $account): TokenStatus;

    public function syncAccount(WhatsappAccount $account): AccountSnapshot;

    /** @return list<NumberSnapshot> */
    public function syncNumbers(WhatsappAccount $account): array;

    public function registerNumber(WhatsappNumber $number, string $pin): void;

    public function subscribeWebhooks(WhatsappAccount $account): void;

    /** Webhooks बंद + provider तरफ़ access हटाना (best effort — हमारी तरफ़ data फिर भी मिटेगा) */
    public function disconnect(WhatsappAccount $account): void;

    // ── Messaging ──

    public function send(WhatsappNumber $from, OutboundMessage $message): SendResult;

    public function markRead(WhatsappNumber $number, string $providerMessageId): void;

    public function uploadMedia(WhatsappNumber $number, MediaFile $file): string;

    public function downloadMedia(WhatsappNumber $number, string $mediaId): MediaFile;

    // ── Templates ──

    /** @return list<TemplateSnapshot> */
    public function listTemplates(WhatsappAccount $account): array;

    public function createTemplate(WhatsappAccount $account, TemplateDraft $draft): TemplateSnapshot;

    /** $providerTemplateId दिया हो तो सिर्फ़ वही language; नहीं तो उस नाम की सारी languages */
    public function deleteTemplate(WhatsappAccount $account, string $name, ?string $providerTemplateId = null): void;

    // ── Webhooks ──

    /** Raw body + headers से authenticity (signature) */
    public function verifyWebhook(string $rawBody, array $headers): bool;

    /**
     * @param  array<string, mixed>  $payload
     * @return list<WebhookEvent>
     */
    public function parseWebhook(array $payload): array;
}
