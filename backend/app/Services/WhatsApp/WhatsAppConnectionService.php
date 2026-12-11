<?php

namespace App\Services\WhatsApp;

use App\Enums\QualityRating;
use App\Enums\WhatsappAccountStatus;
use App\Enums\WhatsappNumberStatus;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Notifications\WhatsAppReconnectRequired;
use App\Services\Billing\Entitlements;
use App\Services\WhatsApp\Data\ConnectedAccount;
use App\Services\WhatsApp\Data\NumberSnapshot;
use App\Services\WhatsApp\Data\OnboardingPayload;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp Cloud API connection — हर tenant के अपने WABA + numbers।
 *
 *  connect      token (Meta developer test setup / system user) → provider पर जाँच → save (token encrypted)
 *  connectViaSignup  Embedded Signup popup का code → business integration token → वही जाँच → save
 *  reconnect    वही WABA, नया token
 *  healthCheck  token valid? permissions? account review? numbers की quality / limit / status
 *  disconnect   webhooks बंद + token DB से मिटाना + numbers disconnected (पुरानी chats रहती हैं)
 *
 * Tenant mapping: waba_id और phone_number_id पूरे platform पर unique — एक WABA / number दो workspaces में नहीं।
 * कोई approval (business verification, display name, App Review) अपने-आप मिला नहीं माना जाता —
 * provider जो status लौटाए वही save / दिखाया जाता है।
 */
class WhatsAppConnectionService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly WhatsAppApiLogger $logger,
        private readonly CurrentTenant $current,
    ) {}

    /** @param  string|null  $phoneNumberId  सिर्फ़ जाँच के लिए (उसी WABA का है?) */
    public function connect(Tenant $tenant, User $user, string $wabaId, string $accessToken, ?string $phoneNumberId = null): WhatsappAccount
    {
        $provider = $this->providers->make();
        if (! $provider->isConfigured()) {
            throw ValidationException::withMessages(['whatsapp' => 'WhatsApp is not configured on this platform yet (Meta app ID / secret missing). Please contact support.']);
        }

        $existing = WhatsappAccount::withoutTenantScope()->withTrashed()->where('waba_id', $wabaId)->first();
        if ($existing && $existing->tenant_id !== $tenant->getKey()) {
            throw ValidationException::withMessages(['waba_id' => 'This WhatsApp Business Account is already connected to another workspace.']);
        }

        $connected = $this->guard(fn () => $this->logger->during('connect', $existing?->id, fn () => $provider->connectWithToken($accessToken, $wabaId, array_filter([$phoneNumberId]))));

        return $this->persist($tenant, $user, $connected, $existing, 'manual');
    }

    /**
     * Embedded Signup: popup ने जो WABA / number ids भेजे, वे token के granted ids से मिलाए जाते हैं
     * (provider में) — browser से आए ids पर अंधा भरोसा नहीं।
     */
    public function connectViaSignup(Tenant $tenant, User $user, OnboardingPayload $payload): WhatsappAccount
    {
        $provider = $this->providers->make();
        if (! $provider->isConfigured() || blank(config('whatsapp.meta.embedded_signup_config_id'))) {
            throw ValidationException::withMessages(['whatsapp' => 'WhatsApp self-service signup is not set up on this platform yet. Please contact support.']);
        }

        // Code एक बार चलता है (~30 सेकंड) — पहले exchange, फिर असली WABA id से workspace जाँच
        $connected = $this->guard(fn () => $this->logger->during('embedded_signup', null, fn () => $provider->completeSignup($payload)));

        $existing = WhatsappAccount::withoutTenantScope()->withTrashed()->where('waba_id', $connected->account->wabaId)->first();
        if ($existing && $existing->tenant_id !== $tenant->getKey()) {
            throw ValidationException::withMessages(['whatsapp' => 'This WhatsApp Business Account is already connected to another workspace.']);
        }

        return $this->persist($tenant, $user, $connected, $existing, 'embedded_signup');
    }

    private function persist(Tenant $tenant, User $user, ConnectedAccount $connected, ?WhatsappAccount $existing, string $method): WhatsappAccount
    {
        $provider = $this->providers->make();

        // Plan की WhatsApp number limit — सिर्फ़ वे numbers गिनें जो इस workspace में अभी चालू नहीं हैं (docs/BILLING.md)
        $alreadyCounted = WhatsappNumber::query()->where('status', '!=', WhatsappNumberStatus::Disconnected->value)->pluck('phone_number_id')->all();
        $adding = count(array_filter($connected->numbers, fn ($snap) => ! in_array($snap->phoneNumberId, $alreadyCounted, true)));
        if ($adding > 0) {
            app(Entitlements::class)->assertCanAdd($tenant, 'max_whatsapp_numbers', $adding, 'whatsapp');
        }

        $account = DB::transaction(function () use ($connected, $existing, $tenant, $user, $provider, $method) {
            $account = $existing ?? new WhatsappAccount;
            if ($account->trashed()) {
                $account->restore();
            }
            $account->tenant_id = $tenant->getKey();
            $account->fill([
                ...$connected->account->toAttributes(),
                'provider' => $provider->key(),
                'connection_method' => $method,
                'access_token' => $connected->accessToken,
                'token_type' => $connected->tokenType,
                'token_expires_at' => $connected->expiresAt,
                'granted_scopes' => $connected->scopes,
                'status' => $this->accountStatus($connected->account->reviewStatus),
                'last_synced_at' => now(),
                'last_health_check_at' => now(),
                'last_error' => null,
                'reconnect_notified_at' => null,
                'connected_by' => $user->getKey(),
            ])->save();

            $this->syncNumbers($account, $connected->numbers);

            return $account;
        });

        // Webhooks (आने वाले messages / status) — fail हो तो connection रहता है, health check में दिखेगा
        try {
            $this->logger->during('subscribe_webhooks', $account->id, fn () => $provider->subscribeWebhooks($account));
            $account->forceFill(['webhook_subscribed_at' => now()])->save();
        } catch (WhatsAppProviderException $e) {
            $account->forceFill(['last_error' => 'Connected, but webhook subscription failed: '.$e->getMessage()])->save();
        }

        return $account->fresh(['numbers']);
    }

    public function reconnect(WhatsappAccount $account, User $user, string $accessToken): WhatsappAccount
    {
        /** @var Tenant $tenant */
        $tenant = $this->current->get();

        return $this->connect($tenant, $user, $account->waba_id, $accessToken);
    }

    /**
     * @return 'ok'|'warning'|'error'
     */
    public function healthCheck(WhatsappAccount $account): string
    {
        $provider = $this->providers->for($account);
        $account->forceFill(['last_health_check_at' => now()]);

        try {
            return $this->logger->during('health_check', $account->id, function () use ($account, $provider) {
                $token = $provider->checkToken($account);
                if (! $token->valid) {
                    $this->markNeedsReconnect($account, (string) $token->reason);

                    return 'error';
                }

                $snapshot = $provider->syncAccount($account);
                $numbers = $provider->syncNumbers($account);

                DB::transaction(function () use ($account, $snapshot, $numbers, $token) {
                    $account->fill([
                        ...$snapshot->toAttributes(),
                        'token_type' => $token->type ?? $account->token_type,
                        'token_expires_at' => $token->expiresAt,
                        'granted_scopes' => $token->scopes,
                        'status' => $this->accountStatus($snapshot->reviewStatus),
                        'last_synced_at' => now(),
                        'last_error' => $token->expiresWithin(3) ? 'The access token expires on '.$token->expiresAt?->setTimezone(config('app.timezone'))->format('d M Y, h:i A').'. Reconnect with a permanent system user token.' : null,
                        'reconnect_notified_at' => null,
                    ])->save();
                    $this->syncNumbers($account, $numbers, removeMissing: true);
                });

                return $account->last_error ? 'warning' : 'ok';
            });
        } catch (WhatsAppProviderException $e) {
            if ($e->needsReconnect()) {
                $this->markNeedsReconnect($account, $e->getMessage());

                return 'error';
            }
            $account->forceFill(['last_error' => 'Health check could not finish: '.$e->getMessage()])->save();

            return 'warning';
        }
    }

    /** Disconnect: provider पर webhooks बंद → token DB से मिटाओ → numbers बंद (chats / leads रहते हैं) */
    public function disconnect(WhatsappAccount $account): void
    {
        $provider = $this->providers->for($account);
        $this->logger->during('disconnect', $account->id, fn () => $provider->disconnect($account));

        DB::transaction(function () use ($account) {
            foreach ($account->numbers as $number) {
                $number->forceFill(['status' => WhatsappNumberStatus::Disconnected, 'is_default' => false, 'two_step_pin' => null])->save();
                $number->delete();
            }
            $account->forceFill([
                'access_token' => null,
                'token_expires_at' => null,
                'granted_scopes' => null,
                'status' => WhatsappAccountStatus::Disconnected,
                'webhook_subscribed_at' => null,
            ])->save();
            $account->delete();
        });
    }

    /** Cloud API पर number चालू (production numbers; test numbers पहले से registered) */
    public function registerNumber(WhatsappNumber $number, string $pin): void
    {
        $provider = $this->providers->for($number);
        $this->guard(fn () => $this->logger->during('register_number', $number->whatsapp_account_id, fn () => $provider->registerNumber($number, $pin)));
        $number->forceFill(['two_step_pin' => $pin, 'registered_at' => now(), 'status' => WhatsappNumberStatus::Connected])->save();
    }

    public function setDefault(WhatsappNumber $number): void
    {
        DB::transaction(function () use ($number) {
            WhatsappNumber::query()->whereKeyNot($number->id)->update(['is_default' => false]);
            $number->forceFill(['is_default' => true])->save();
        });
    }

    public function markNeedsReconnect(WhatsappAccount $account, string $reason): void
    {
        $account->forceFill(['status' => WhatsappAccountStatus::Error, 'last_error' => mb_strimwidth($reason, 0, 500)])->save();

        if ($account->reconnect_notified_at === null) {
            $account->connectedBy?->notify(new WhatsAppReconnectRequired($account->name ?? $account->waba_id, $reason));
            $account->forceFill(['reconnect_notified_at' => now()])->save();
        }
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @param  list<NumberSnapshot>  $snapshots */
    private function syncNumbers(WhatsappAccount $account, array $snapshots, bool $removeMissing = false): void
    {
        $hasDefault = WhatsappNumber::query()->where('is_default', true)->exists();
        $seen = [];

        foreach ($snapshots as $snap) {
            $number = WhatsappNumber::withoutTenantScope()->withTrashed()->where('phone_number_id', $snap->phoneNumberId)->first();
            if ($number && $number->tenant_id !== $account->tenant_id) {
                continue;   // दूसरे workspace का number — कभी नहीं छुएँगे
            }
            $number ??= new WhatsappNumber;
            if ($number->trashed()) {
                $number->restore();
            }

            $quality = QualityRating::tryFrom($snap->qualityRating) ?? QualityRating::Unknown;
            $number->tenant_id = $account->tenant_id;
            $number->fill([
                ...$snap->toAttributes(),
                'whatsapp_account_id' => $account->id,
                'quality_rating' => $quality,
                'status' => $this->numberStatus($snap->providerStatus),
                'last_synced_at' => now(),
            ]);
            if ($number->isDirty('quality_rating')) {
                $number->quality_updated_at = now();
            }
            if (! $hasDefault) {
                $number->is_default = true;
                $hasDefault = true;
            }
            $number->save();
            $seen[] = $number->id;
        }

        if ($removeMissing) {
            WhatsappNumber::query()->where('whatsapp_account_id', $account->id)->whereNotIn('id', $seen)
                ->update(['status' => WhatsappNumberStatus::Disconnected->value, 'is_default' => false]);
        }
    }

    private function accountStatus(?string $reviewStatus): WhatsappAccountStatus
    {
        return strtoupper((string) $reviewStatus) === 'REJECTED' ? WhatsappAccountStatus::Restricted : WhatsappAccountStatus::Active;
    }

    private function numberStatus(?string $providerStatus): WhatsappNumberStatus
    {
        return match (strtoupper((string) $providerStatus)) {
            'CONNECTED' => WhatsappNumberStatus::Connected,
            'FLAGGED' => WhatsappNumberStatus::Flagged,
            'RESTRICTED', 'RATE_LIMITED', 'BANNED' => WhatsappNumberStatus::Restricted,
            'DISCONNECTED', 'DELETED', 'MIGRATED' => WhatsappNumberStatus::Disconnected,
            default => WhatsappNumberStatus::Pending,   // PENDING, UNVERIFIED, OFFLINE … — approval मानकर नहीं चलते
        };
    }

    /** Provider error → साफ़ validation message (form के ऊपर) */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (WhatsAppProviderException $e) {
            throw ValidationException::withMessages(['whatsapp' => $e->getMessage()]);
        }
    }
}
