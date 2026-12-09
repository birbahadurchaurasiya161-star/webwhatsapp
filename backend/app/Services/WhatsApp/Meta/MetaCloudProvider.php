<?php

namespace App\Services\WhatsApp\Meta;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\Data\AccountSnapshot;
use App\Services\WhatsApp\Data\ConnectedAccount;
use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\Data\NumberSnapshot;
use App\Services\WhatsApp\Data\OnboardingPayload;
use App\Services\WhatsApp\Data\OutboundMessage;
use App\Services\WhatsApp\Data\SendResult;
use App\Services\WhatsApp\Data\TemplateDraft;
use App\Services\WhatsApp\Data\TemplateSnapshot;
use App\Services\WhatsApp\WhatsAppProviderException as E;
use Carbon\CarbonImmutable;

/**
 * Meta WhatsApp Cloud API provider (official, Graph API)।
 * Docs: developers.facebook.com/docs/whatsapp/cloud-api , /embedded-signup , /business-management-api
 */
class MetaCloudProvider implements WhatsAppProvider
{
    public const KEY = 'meta_cloud';

    public function __construct(
        private readonly CloudApiClient $api,
        private readonly MetaWebhookParser $parser,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'));
    }

    // ───────────────────────── Onboarding / account ─────────────────────────

    /**
     * Embedded Signup: code → business integration system user token → debug_token से जाँच → WABA + numbers।
     * Frontend (postMessage) के WABA / number ids सिर्फ़ तभी माने जाते हैं जब token उन्हीं पर granted हो।
     */
    public function completeSignup(OnboardingPayload $payload): ConnectedAccount
    {
        $this->assertConfigured();

        $token = $this->api->oauth('oauth/access_token', array_filter(['code' => $payload->code, 'redirect_uri' => $payload->redirectUri]));
        $accessToken = (string) ($token['access_token'] ?? '');
        if ($accessToken === '') {
            throw new E('Meta did not return an access token. Please try connecting again.', E::AUTH);
        }

        $debug = $this->api->debugToken($accessToken);
        if (! ($debug['is_valid'] ?? false) || (string) ($debug['app_id'] ?? '') !== (string) config('services.meta.app_id')) {
            throw new E('The WhatsApp sign-in could not be verified. Please try connecting again.', E::AUTH);
        }

        $scopes = array_values(array_map('strval', (array) ($debug['scopes'] ?? [])));
        $missing = array_diff((array) config('whatsapp.meta.required_scopes'), $scopes);
        if ($missing !== []) {
            throw new E('Please allow all requested WhatsApp permissions ('.implode(', ', $missing).') and try again.', E::AUTH);
        }

        $wabaId = $this->resolveWaba($payload->wabaId, $debug);
        $account = $this->fetchAccount($wabaId, $accessToken);
        $numbers = $this->fetchNumbers($wabaId, $accessToken);

        $known = array_map(fn (NumberSnapshot $n) => $n->phoneNumberId, $numbers);
        foreach ($payload->phoneNumberIds as $id) {
            if (! in_array($id, $known, true)) {
                throw new E('The selected phone number does not belong to this WhatsApp Business Account.', E::INVALID);
            }
        }

        $expires = (int) ($debug['expires_at'] ?? 0);

        return new ConnectedAccount(
            accessToken: $accessToken,
            tokenType: 'business_integration',
            expiresAt: $expires > 0 ? CarbonImmutable::createFromTimestampUTC($expires) : null,
            scopes: $scopes,
            account: $account,
            numbers: $numbers,
        );
    }

    public function syncAccount(WhatsappAccount $account): AccountSnapshot
    {
        return $this->fetchAccount($account->waba_id, $this->token($account));
    }

    public function syncNumbers(WhatsappAccount $account): array
    {
        return $this->fetchNumbers($account->waba_id, $this->token($account));
    }

    /** Cloud API पर number चालू करना (6-digit two-step verification PIN) */
    public function registerNumber(WhatsappNumber $number, string $pin): void
    {
        if (! preg_match('/^\d{6}$/', $pin)) {
            throw new E('The two-step verification PIN must be 6 digits.', E::INVALID);
        }

        $this->api->postJson("{$number->phone_number_id}/register", $this->token($number), ['messaging_product' => 'whatsapp', 'pin' => $pin]);
    }

    /** इस WABA के webhooks हमारे app पर (App Dashboard में subscribed fields) */
    public function subscribeWebhooks(WhatsappAccount $account): void
    {
        $this->api->postJson("{$account->waba_id}/subscribed_apps", $this->token($account));
    }

    public function disconnect(WhatsappAccount $account): void
    {
        if (! $account->access_token) {
            return;
        }
        try {
            $this->api->delete("{$account->waba_id}/subscribed_apps", (string) $account->access_token);
        } catch (E) {
            // best effort: token पहले से रद्द हो सकता है — हमारी तरफ़ data फिर भी मिटेगा
        }
    }

    // ───────────────────────── Messaging ─────────────────────────

    public function send(WhatsappNumber $from, OutboundMessage $message): SendResult
    {
        $body = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->recipient($message->to),
            'type' => $message->type,
            $message->type => $message->content,
        ];
        if ($message->replyToProviderId) {
            $body['context'] = ['message_id' => $message->replyToProviderId];
        }

        $res = $this->api->postJson("{$from->phone_number_id}/messages", $this->token($from), $body);
        $id = $res['messages'][0]['id'] ?? null;
        if (! $id) {
            throw new E('WhatsApp did not confirm the message. Please try again.', E::TRANSIENT);
        }

        return new SendResult((string) $id, $res['contacts'][0]['wa_id'] ?? null, $res['messages'][0]['message_status'] ?? null);
    }

    public function markRead(WhatsappNumber $number, string $providerMessageId): void
    {
        $this->api->postJson("{$number->phone_number_id}/messages", $this->token($number), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $providerMessageId,
        ]);
    }

    public function uploadMedia(WhatsappNumber $number, MediaFile $file): string
    {
        $res = $this->api->upload("{$number->phone_number_id}/media", $this->token($number), $file, [
            'messaging_product' => 'whatsapp',
            'type' => $file->mimeType,
        ]);

        return (string) ($res['id'] ?? throw new E('WhatsApp did not accept the file.', E::TRANSIENT));
    }

    /** Media id → short-lived URL → bytes (sha256 जाँच के साथ) */
    public function downloadMedia(WhatsappNumber $number, string $mediaId): MediaFile
    {
        $token = $this->token($number);
        $meta = $this->api->get($mediaId, $token, ['phone_number_id' => $number->phone_number_id]);
        if (empty($meta['url'])) {
            throw new E('This media is no longer available on WhatsApp.', E::INVALID);
        }

        $contents = $this->api->download((string) $meta['url'], $token)->body();
        $sha = $meta['sha256'] ?? null;
        if (is_string($sha) && $sha !== '' && ! hash_equals(strtolower($sha), hash('sha256', $contents))) {
            throw new E('The downloaded media was incomplete. Retrying.', E::TRANSIENT);
        }

        return new MediaFile($contents, (string) ($meta['mime_type'] ?? 'application/octet-stream'), null, is_string($sha) ? $sha : null);
    }

    // ───────────────────────── Templates ─────────────────────────

    public function listTemplates(WhatsappAccount $account): array
    {
        $token = $this->token($account);
        $templates = [];
        $after = null;

        for ($page = 0; $page < 20; $page++) {   // सीमा: अनगिनत calls नहीं (2,000 templates तक)
            $res = $this->api->get("{$account->waba_id}/message_templates", $token, array_filter([
                'fields' => config('whatsapp.meta.template_fields'),
                'limit' => 100,
                'after' => $after,
            ]));
            foreach ((array) ($res['data'] ?? []) as $t) {
                $templates[] = $this->templateSnapshot($t);
            }
            $after = $res['paging']['cursors']['after'] ?? null;
            if (! $after || empty($res['paging']['next'])) {
                break;
            }
        }

        return $templates;
    }

    public function createTemplate(WhatsappAccount $account, TemplateDraft $draft): TemplateSnapshot
    {
        if (! in_array($draft->category, ['MARKETING', 'UTILITY', 'AUTHENTICATION'], true)) {
            throw new E('Template category must be Marketing, Utility or Authentication.', E::INVALID);
        }
        if (! preg_match('/^[a-z0-9_]{1,512}$/', $draft->name)) {
            throw new E('Template names may only contain lowercase letters, numbers and underscores.', E::INVALID);
        }

        $res = $this->api->postJson("{$account->waba_id}/message_templates", $this->token($account), [
            'name' => $draft->name,
            'language' => $draft->language,
            'category' => $draft->category,
            'allow_category_change' => $draft->allowCategoryChange,
            'components' => $draft->components,
        ]);

        return new TemplateSnapshot(
            providerTemplateId: isset($res['id']) ? (string) $res['id'] : null,
            name: $draft->name,
            language: $draft->language,
            category: (string) ($res['category'] ?? $draft->category),
            status: strtoupper((string) ($res['status'] ?? 'PENDING')),
            components: $draft->components,
        );
    }

    public function deleteTemplate(WhatsappAccount $account, string $name): void
    {
        $this->api->delete("{$account->waba_id}/message_templates", $this->token($account), ['name' => $name]);
    }

    // ───────────────────────── Webhooks ─────────────────────────

    /** X-Hub-Signature-256 = "sha256=" + HMAC-SHA256(raw body, app secret) */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $secret = (string) config('services.meta.app_secret');
        $header = $this->header($headers, 'x-hub-signature-256');
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), $header);
    }

    public function parseWebhook(array $payload): array
    {
        return $this->parser->parse($payload);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function fetchAccount(string $wabaId, string $token): AccountSnapshot
    {
        $w = $this->api->get($wabaId, $token, ['fields' => config('whatsapp.meta.account_fields')]);

        return new AccountSnapshot(
            wabaId: (string) ($w['id'] ?? $wabaId),
            name: isset($w['name']) ? mb_substr((string) $w['name'], 0, 150) : null,
            currency: $w['currency'] ?? null,
            timezoneId: isset($w['timezone_id']) ? (string) $w['timezone_id'] : null,
            templateNamespace: $w['message_template_namespace'] ?? null,
            reviewStatus: $w['account_review_status'] ?? null,
            businessVerificationStatus: $w['business_verification_status'] ?? null,
            businessId: isset($w['owner_business_info']['id']) ? (string) $w['owner_business_info']['id'] : null,
        );
    }

    /** @return list<NumberSnapshot> */
    private function fetchNumbers(string $wabaId, string $token): array
    {
        $res = $this->api->get("{$wabaId}/phone_numbers", $token, ['fields' => config('whatsapp.meta.number_fields'), 'limit' => 100]);

        return array_values(array_map(fn (array $n) => new NumberSnapshot(
            phoneNumberId: (string) $n['id'],
            displayPhoneNumber: mb_substr((string) ($n['display_phone_number'] ?? ''), 0, 20),
            verifiedName: isset($n['verified_name']) ? mb_substr((string) $n['verified_name'], 0, 150) : null,
            nameStatus: $n['name_status'] ?? null,
            codeVerificationStatus: $n['code_verification_status'] ?? null,
            qualityRating: match (strtoupper((string) ($n['quality_rating'] ?? ''))) {
                'GREEN' => 'green', 'YELLOW' => 'yellow', 'RED' => 'red', default => 'unknown',
            },
            messagingLimitTier: $n['messaging_limit_tier'] ?? null,
            throughputLevel: $n['throughput']['level'] ?? null,
            platformType: $n['platform_type'] ?? null,
            providerStatus: $n['status'] ?? null,
        ), array_filter((array) ($res['data'] ?? []), fn ($n) => isset($n['id']))));
    }

    /** Token के granular scopes में WABA होना चाहिए */
    private function resolveWaba(?string $requested, array $debug): string
    {
        $granted = [];
        foreach ((array) ($debug['granular_scopes'] ?? []) as $g) {
            if (($g['scope'] ?? null) === 'whatsapp_business_management') {
                $granted = array_map('strval', (array) ($g['target_ids'] ?? []));
            }
        }

        if ($requested !== null && $requested !== '') {
            if ($granted !== [] && ! in_array($requested, $granted, true)) {
                throw new E('This WhatsApp Business Account was not shared with the app. Please try connecting again.', E::AUTH);
            }

            return $requested;
        }

        if (count($granted) === 1) {
            return $granted[0];
        }

        throw new E($granted === [] ? 'No WhatsApp Business Account was shared. Please finish the WhatsApp sign-up steps.' : 'Several WhatsApp Business Accounts were shared. Please connect one at a time.', E::INVALID);
    }

    private function templateSnapshot(array $t): TemplateSnapshot
    {
        return new TemplateSnapshot(
            providerTemplateId: isset($t['id']) ? (string) $t['id'] : null,
            name: (string) ($t['name'] ?? ''),
            language: (string) ($t['language'] ?? ''),
            category: strtoupper((string) ($t['category'] ?? '')),
            status: strtoupper((string) ($t['status'] ?? 'PENDING')),
            qualityScore: isset($t['quality_score']['score']) ? (string) $t['quality_score']['score'] : null,
            components: array_values((array) ($t['components'] ?? [])),
            rejectedReason: isset($t['rejected_reason']) && $t['rejected_reason'] !== 'NONE' ? mb_substr((string) $t['rejected_reason'], 0, 191) : null,
        );
    }

    /** Phone (E.164 / digits) → सिर्फ़ digits; बाकी (business-scoped user id) जैसा है */
    private function recipient(string $to): string
    {
        return preg_match('/^\+?[\d\s\-()]{6,20}$/', $to) ? preg_replace('/\D/', '', $to) : $to;
    }

    private function token(WhatsappAccount|WhatsappNumber $model): string
    {
        $account = $model instanceof WhatsappNumber ? $model->account : $model;
        $token = $account?->access_token;
        if (! $token) {
            throw new E('WhatsApp access was removed. Please reconnect WhatsApp.', E::AUTH);
        }

        return (string) $token;
    }

    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            }
        }

        return null;
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new E('WhatsApp is not configured on this platform yet. Please contact support.', E::CONFIG);
        }
    }
}
