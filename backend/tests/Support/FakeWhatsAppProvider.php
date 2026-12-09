<?php

namespace Tests\Support;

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
use App\Services\WhatsApp\Data\TokenStatus;
use App\Services\WhatsApp\WhatsAppProviderException;

/**
 * Domain tests के लिए in-memory provider (कोई HTTP नहीं)।
 * config(['whatsapp.providers.fake' => FakeWhatsAppProvider::class]) + account->provider = 'fake'।
 * $failNextWith से अगली call में error।
 */
class FakeWhatsAppProvider implements WhatsAppProvider
{
    /** @var list<array{from: string, message: OutboundMessage}> */
    public array $sent = [];

    /** @var list<string> */
    public array $calls = [];

    public ?WhatsAppProviderException $failNextWith = null;

    /** @var list<TemplateSnapshot> */
    public array $templates = [];

    private int $seq = 0;

    public function key(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function completeSignup(OnboardingPayload $payload): ConnectedAccount
    {
        $this->record('completeSignup');
        $waba = $payload->wabaId ?? 'WABA_FAKE';

        return new ConnectedAccount('FAKE_TOKEN', 'business_integration', null, ['whatsapp_business_management', 'whatsapp_business_messaging'],
            new AccountSnapshot($waba, 'Fake Business'), [new NumberSnapshot($payload->phoneNumberIds[0] ?? 'PN_FAKE', '+91 90000 00000', 'Fake Business', 'APPROVED', 'VERIFIED', 'green', 'TIER_1K')]);
    }

    public function connectWithToken(string $accessToken, string $wabaId, array $phoneNumberIds = []): ConnectedAccount
    {
        $this->record('connectWithToken');

        return new ConnectedAccount($accessToken, 'system_user', null, ['whatsapp_business_management', 'whatsapp_business_messaging'],
            new AccountSnapshot($wabaId, 'Fake Business'), [new NumberSnapshot($phoneNumberIds[0] ?? 'PN_FAKE', '+91 90000 00000', 'Fake Business')]);
    }

    public function checkToken(WhatsappAccount $account): TokenStatus
    {
        $this->record('checkToken');

        return new TokenStatus(true, 'system_user', null, ['whatsapp_business_management', 'whatsapp_business_messaging']);
    }

    public function syncAccount(WhatsappAccount $account): AccountSnapshot
    {
        $this->record('syncAccount');

        return new AccountSnapshot($account->waba_id, $account->name);
    }

    public function syncNumbers(WhatsappAccount $account): array
    {
        $this->record('syncNumbers');

        return $account->numbers->map(fn (WhatsappNumber $n) => new NumberSnapshot($n->phone_number_id, $n->display_phone_number))->all();
    }

    public function registerNumber(WhatsappNumber $number, string $pin): void
    {
        $this->record('registerNumber');
    }

    public function subscribeWebhooks(WhatsappAccount $account): void
    {
        $this->record('subscribeWebhooks');
    }

    public function disconnect(WhatsappAccount $account): void
    {
        $this->record('disconnect');
    }

    public function send(WhatsappNumber $from, OutboundMessage $message): SendResult
    {
        $this->record('send');
        $this->sent[] = ['from' => $from->phone_number_id, 'message' => $message];

        return new SendResult('wamid.FAKE'.(++$this->seq), ltrim($message->to, '+'), 'accepted');
    }

    public function markRead(WhatsappNumber $number, string $providerMessageId): void
    {
        $this->record('markRead');
    }

    public function uploadMedia(WhatsappNumber $number, MediaFile $file): string
    {
        $this->record('uploadMedia');

        return 'MEDIA_FAKE'.(++$this->seq);
    }

    public function downloadMedia(WhatsappNumber $number, string $mediaId): MediaFile
    {
        $this->record('downloadMedia');

        return new MediaFile('fake-bytes', 'image/jpeg');
    }

    public function listTemplates(WhatsappAccount $account): array
    {
        $this->record('listTemplates');

        return $this->templates;
    }

    public function createTemplate(WhatsappAccount $account, TemplateDraft $draft): TemplateSnapshot
    {
        $this->record('createTemplate');

        return $this->templates[] = new TemplateSnapshot('TPL'.(++$this->seq), $draft->name, $draft->language, $draft->category, 'PENDING', null, $draft->components);
    }

    public function deleteTemplate(WhatsappAccount $account, string $name, ?string $providerTemplateId = null): void
    {
        $this->record('deleteTemplate');
        $this->templates = array_values(array_filter($this->templates, fn ($t) => $t->name !== $name));
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return true;
    }

    public function parseWebhook(array $payload): array
    {
        return [];
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;
        if ($this->failNextWith) {
            $e = $this->failNextWith;
            $this->failNextWith = null;

            throw $e;
        }
    }
}
