<?php

namespace App\Console\Commands;

use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\Data\OutboundMessage;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppProviderException;
use Illuminate\Console\Command;

/**
 * Meta Developer Test Setup के साथ असली Cloud API integration test — database में कुछ save नहीं।
 *
 * .env (कभी git में नहीं):
 *   WHATSAPP_TEST_WABA_ID, WHATSAPP_TEST_PHONE_NUMBER_ID, WHATSAPP_TEST_ACCESS_TOKEN,
 *   WHATSAPP_TEST_RECIPIENT (Meta dashboard में verified recipient — test number सिर्फ़ इन्हें भेज सकता है)
 *
 *   php artisan whatsapp:smoke-test            → token, permissions, WABA, numbers की जाँच
 *   php artisan whatsapp:smoke-test --send     → recipient को "hello_world" template भी भेजो
 */
class WhatsAppSmokeTest extends Command
{
    protected $signature = 'whatsapp:smoke-test {--send : Send the hello_world template to WHATSAPP_TEST_RECIPIENT}';

    protected $description = 'Live check of the Meta WhatsApp Cloud API test setup (no data is saved)';

    public function handle(ProviderRegistry $registry): int
    {
        $provider = $registry->make('meta_cloud');
        [$waba, $phoneId, $token, $to] = [env('WHATSAPP_TEST_WABA_ID'), env('WHATSAPP_TEST_PHONE_NUMBER_ID'), env('WHATSAPP_TEST_ACCESS_TOKEN'), env('WHATSAPP_TEST_RECIPIENT')];

        $this->line('Meta app configured (META_APP_ID / META_APP_SECRET): '.($provider->isConfigured() ? '<info>yes</info>' : '<error>no</error>'));
        $this->line('Graph API version: '.config('services.meta.graph_version'));
        if (! $provider->isConfigured() || ! $waba || ! $token) {
            $this->error('Set META_APP_ID, META_APP_SECRET, WHATSAPP_TEST_WABA_ID and WHATSAPP_TEST_ACCESS_TOKEN in .env first.');

            return self::FAILURE;
        }

        try {
            $result = $provider->connectWithToken((string) $token, (string) $waba, array_filter([(string) $phoneId]));
        } catch (WhatsAppProviderException $e) {
            $this->error("Connection check failed [{$e->kind}".($e->providerCode ? " #{$e->providerCode}" : '')."]: {$e->getMessage()}");
            $e->details && $this->line("Details: {$e->details}");

            return self::FAILURE;
        }

        $this->info('✔ Token is valid for this app');
        $this->line('  Type: '.$result->tokenType.' · Expires: '.($result->expiresAt?->toDayDateTimeString() ?? 'never').' · Permissions: '.implode(', ', $result->scopes));
        if ($result->expiresAt) {
            $this->warn('  This is a temporary token. Use a System User token for anything beyond a quick test.');
        }
        $a = $result->account;
        $this->info("✔ WABA {$a->wabaId}: ".($a->name ?? '—').' · review: '.($a->reviewStatus ?? 'unknown').' · business verification: '.($a->businessVerificationStatus ?? 'unknown'));

        $rows = array_map(fn ($n) => [$n->phoneNumberId, $n->displayPhoneNumber, $n->verifiedName, $n->nameStatus ?? '—', $n->qualityRating, $n->messagingLimitTier ?? '—', $n->providerStatus ?? '—', $n->isTestNumber ? 'yes' : 'no'], $result->numbers);
        $this->table(['Phone number ID', 'Number', 'Name', 'Name status', 'Quality', 'Limit', 'Status', 'Test number'], $rows);

        if (! $this->option('send')) {
            $this->line('Add --send to send the hello_world template to WHATSAPP_TEST_RECIPIENT.');

            return self::SUCCESS;
        }
        if (! $phoneId || ! $to) {
            $this->error('Set WHATSAPP_TEST_PHONE_NUMBER_ID and WHATSAPP_TEST_RECIPIENT to send a test message.');

            return self::FAILURE;
        }

        // In-memory models (कुछ save नहीं)
        $account = (new WhatsappAccount)->forceFill(['waba_id' => $a->wabaId, 'access_token' => (string) $token, 'provider' => 'meta_cloud']);
        $number = (new WhatsappNumber)->forceFill(['phone_number_id' => (string) $phoneId])->setRelation('account', $account);

        try {
            $sent = $provider->send($number, OutboundMessage::template((string) $to, 'hello_world', 'en_US'));
            $this->info("✔ hello_world accepted by WhatsApp: {$sent->providerMessageId}".($sent->status ? " ({$sent->status})" : ''));
            $this->line('  Delivery / read status arrives by webhook (POST /api/v1/webhooks/meta/whatsapp) — check the recipient phone.');
        } catch (WhatsAppProviderException $e) {
            $this->error("Send failed [{$e->kind}".($e->providerCode ? " #{$e->providerCode}" : '')."]: {$e->getMessage()}");
            $e->details && $this->line("Details: {$e->details}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
