<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\InstagramReconnectRequired;
use App\Services\Meta\MetaGraphException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Instagram Professional account connection — हर tenant का अपना (instagram_accounts.tenant_id)।
 *
 * Eligibility (connect के समय):
 *  1. दोनों scopes मिले (instagram_business_basic + instagram_business_manage_messages)
 *  2. account_type = BUSINESS या MEDIA_CREATOR (Personal account API से messaging नहीं कर सकता)
 *  3. Webhook subscribe सफल (वरना DMs आएँगे ही नहीं)
 */
class InstagramConnectionService
{
    /** इतने दिन बचे हों तो token refresh */
    public const REFRESH_WITHIN_DAYS = 15;

    public function __construct(private readonly InstagramGraph $graph) {}

    public function redirectUri(): string
    {
        return rtrim((string) config('saas.frontend_url'), '/').'/integrations/instagram/callback';
    }

    public function startConnect(Tenant $tenant, User $user): string
    {
        $this->assertConfigured();

        $state = Str::random(48);
        Cache::put("ig_oauth:{$state}", ['tenant_id' => $tenant->getKey(), 'user_id' => $user->getKey()], now()->addMinutes(10));

        return $this->graph->authorizeUrl($this->redirectUri(), $state);
    }

    public function completeConnect(Tenant $tenant, User $user, string $code, string $state): InstagramAccount
    {
        $this->assertConfigured();

        $saved = Cache::pull("ig_oauth:{$state}");
        if (! is_array($saved) || $saved['tenant_id'] !== $tenant->getKey() || $saved['user_id'] !== $user->getKey()) {
            throw ValidationException::withMessages(['state' => 'This Instagram login link has expired. Please click "Connect" again.']);
        }

        $short = $this->call(fn () => $this->graph->exchangeCode($code, $this->redirectUri()));
        $granted = array_map('trim', (array) ($short['permissions'] ?? []));
        $missing = array_values(array_diff(config('services.instagram.scopes'), $granted));
        if ($granted !== [] && $missing !== []) {
            throw ValidationException::withMessages(['scopes' => 'Please allow all requested permissions. Missing: '.implode(', ', $missing).'.']);
        }

        $long = $this->call(fn () => $this->graph->longLivedToken((string) $short['access_token']));
        $token = (string) $long['access_token'];

        $me = $this->call(fn () => $this->graph->get('me', ['fields' => 'id,user_id,username,name,account_type,profile_picture_url'], $token));
        $type = strtoupper((string) ($me['account_type'] ?? ''));
        if (! in_array($type, InstagramAccount::ELIGIBLE_TYPES, true)) {
            throw ValidationException::withMessages([
                'account' => 'Only Instagram Business or Creator accounts can be connected. In the Instagram app, go to Settings → Account type and tools → Switch to professional account, then try again.',
            ]);
        }

        $igUserId = (string) ($me['user_id'] ?? $short['user_id'] ?? $me['id']);

        $account = DB::transaction(function () use ($tenant, $user, $me, $type, $token, $long, $granted, $igUserId): InstagramAccount {
            $account = InstagramAccount::query()->firstOrNew(['ig_user_id' => $igUserId]);
            $account->tenant_id = $tenant->getKey();
            $account->fill([
                'app_scoped_id' => isset($me['id']) ? (string) $me['id'] : null,
                'username' => mb_substr((string) ($me['username'] ?? 'instagram'), 0, 100),
                'name' => isset($me['name']) ? mb_substr((string) $me['name'], 0, 191) : null,
                'account_type' => $type,
                'profile_picture_url' => isset($me['profile_picture_url']) ? mb_substr((string) $me['profile_picture_url'], 0, 1000) : null,
                'access_token' => $token,
                'token_expires_at' => isset($long['expires_in']) ? now()->addSeconds((int) $long['expires_in']) : now()->addDays(60),
                'token_refreshed_at' => now(),
                'scopes' => $granted ?: config('services.instagram.scopes'),
                'status' => InstagramAccount::STATUS_ACTIVE,
                'last_error' => null,
                'reconnect_notified_at' => null,
                'connected_by' => $user->getKey(),
            ]);
            if (! $account->exists) {
                $account->assigned_user_id = null;
            }
            $account->save();

            return $account;
        });

        $this->subscribe($account);

        return $account->refresh();
    }

    /** DMs के webhooks चालू */
    public function subscribe(InstagramAccount $account): void
    {
        try {
            $this->graph->post('me/subscribed_apps', ['subscribed_fields' => implode(',', config('services.instagram.webhook_fields'))], (string) $account->access_token, $this->key($account));
            $account->forceFill(['is_subscribed' => true, 'last_error' => null])->save();
        } catch (MetaGraphException $e) {
            $account->forceFill(['is_subscribed' => false, 'last_error' => 'Could not turn on message notifications: '.$e->getMessage()])->save();
            if ($e->isAuthError()) {
                $account->markNeedsReconnect($e->getMessage());
            }
            throw ValidationException::withMessages(['instagram' => 'Connected, but Instagram did not allow message notifications: '.$e->getMessage()]);
        }
    }

    /**
     * Disconnect: webhook हटाओ (अगर कोई और workspace यही account इस्तेमाल नहीं कर रहा), token मिटाओ, account हटाओ।
     * Conversations / messages इस workspace से हटते हैं; बनी हुई Leads CRM में रहती हैं।
     */
    public function disconnect(InstagramAccount $account): void
    {
        $sharedElsewhere = InstagramAccount::withoutTenantScope()
            ->where('ig_user_id', $account->ig_user_id)
            ->where('tenant_id', '!=', $account->tenant_id)
            ->where('is_subscribed', true)
            ->exists();

        if (! $sharedElsewhere && $account->access_token) {
            try {
                $this->graph->delete('me/subscribed_apps', [], $account->access_token);
            } catch (MetaGraphException) {
                // token पहले ही बेकार — हमारी तरफ़ फिर भी हटाना है
            }
        }

        $account->delete();   // conversations + messages cascade
    }

    /**
     * Token refresh + health (रोज़ scheduler / "Check now")।
     *
     * @return 'ok'|'refreshed'|'error'
     */
    public function checkHealth(InstagramAccount $account, bool $forceRefresh = false): string
    {
        if (! $account->access_token) {
            return 'error';
        }

        if ($account->token_expires_at?->isPast()) {
            return $this->fail($account, 'Your Instagram login has expired. Please reconnect the account.');
        }

        try {
            $due = $forceRefresh || ! $account->token_expires_at || $account->token_expires_at->lt(now()->addDays(self::REFRESH_WITHIN_DAYS));
            $oldEnough = ! $account->token_refreshed_at || $account->token_refreshed_at->lt(now()->subDay());
            $result = 'ok';

            if ($due && $oldEnough) {
                $new = $this->graph->refreshToken($account->access_token);
                $account->forceFill([
                    'access_token' => (string) $new['access_token'],
                    'token_expires_at' => now()->addSeconds((int) ($new['expires_in'] ?? 5184000)),
                    'token_refreshed_at' => now(),
                ])->save();
                $result = 'refreshed';
            }

            $me = $this->graph->get('me', ['fields' => 'user_id,username,account_type'], $account->access_token, $this->key($account));
            $type = strtoupper((string) ($me['account_type'] ?? $account->account_type));
            if (! in_array($type, InstagramAccount::ELIGIBLE_TYPES, true)) {
                return $this->fail($account, 'This Instagram account is no longer a professional account. Switch it back to Business or Creator and reconnect.');
            }

            $account->forceFill([
                'username' => mb_substr((string) ($me['username'] ?? $account->username), 0, 100),
                'account_type' => $type,
                'status' => InstagramAccount::STATUS_ACTIVE,
                'last_error' => $account->is_subscribed ? null : $account->last_error,
                'reconnect_notified_at' => null,
            ])->save();

            return $result;
        } catch (MetaGraphException $e) {
            if ($e->isTransient()) {
                return 'ok';   // अगली बार
            }

            return $this->fail($account, $e->getMessage());
        }
    }

    /** Graph auth error (कहीं भी) → account "Reconnect" + email */
    public function handleAuthError(InstagramAccount $account, MetaGraphException $e): void
    {
        if ($e->isAuthError()) {
            $this->fail($account, $e->getMessage());
        }
    }

    public function key(InstagramAccount $account): string
    {
        return 'acct:'.$account->ig_user_id;
    }

    private function fail(InstagramAccount $account, string $reason): string
    {
        $account->markNeedsReconnect($reason);

        if ($account->reconnect_notified_at === null) {
            $account->connectedBy?->notify(new InstagramReconnectRequired('@'.$account->username, $reason));
            $account->forceFill(['reconnect_notified_at' => now()])->save();
        }

        return 'error';
    }

    /** OAuth calls — Instagram error → 422 (UI में साफ़ message) */
    private function call(callable $fn): array
    {
        try {
            return $fn();
        } catch (MetaGraphException $e) {
            throw ValidationException::withMessages(['instagram' => $e->getMessage()]);
        }
    }

    private function assertConfigured(): void
    {
        if (! $this->graph->isConfigured()) {
            throw ValidationException::withMessages(['instagram' => 'Instagram integration is not configured on this platform yet. Please contact support.']);
        }
    }
}
