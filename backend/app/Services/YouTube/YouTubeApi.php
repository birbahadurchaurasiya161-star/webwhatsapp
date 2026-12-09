<?php

namespace App\Services\YouTube;

use App\Models\YoutubeChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Google OAuth 2.0 + YouTube Data API v3 + YouTube Analytics API v2 — सिर्फ़ official HTTPS endpoints।
 *
 *  - OAuth: Authorization Code + PKCE (S256) + state; access_type=offline (refresh token)
 *  - Access token (~1 घंटा) ज़रूरत पड़ने पर refresh_token से अपने-आप नया
 *  - हर Data API call पहले YouTubeQuota से units reserve करता है
 *  - Tokens Authorization header में (URL / logs में नहीं)
 */
class YouTubeApi
{
    public function __construct(private readonly YouTubeQuota $quota) {}

    public function isConfigured(): bool
    {
        return filled(config('services.youtube.client_id')) && filled(config('services.youtube.client_secret'));
    }

    public function authUrl(string $redirectUri, string $state, string $codeChallenge): string
    {
        return config('services.youtube.auth_url').'?'.http_build_query([
            'client_id' => config('services.youtube.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', config('services.youtube.scopes')),
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'include_granted_scopes' => 'false',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{access_token: string, refresh_token?: string, expires_in: int, scope: string} */
    public function exchangeCode(string $code, string $redirectUri, string $codeVerifier): array
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
    }

    /** Google को token revoke (disconnect) — fail हो तो भी हमारी तरफ़ मिटाना है */
    public function revoke(?string $token): void
    {
        if (! $token) {
            return;
        }
        try {
            $this->http()->asForm()->post((string) config('services.youtube.revoke_url'), ['token' => $token]);
        } catch (ConnectionException) {
        }
    }

    /** OAuth के तुरंत बाद (channel अभी save नहीं) — "mine" channel */
    public function myChannel(string $accessToken, int $tenantId): array
    {
        $this->quota->reserve($tenantId, 1);

        return $this->decode($this->attempt(fn () => $this->http()->withToken($accessToken)->get(config('services.youtube.data_url').'/channels', [
            'part' => 'snippet,statistics,contentDetails',
            'mine' => 'true',
        ])));
    }

    /** Data API GET (units = Google docs के हिसाब से) */
    public function data(YoutubeChannel $channel, string $resource, array $params, int $units = 1): array
    {
        $this->quota->reserve($channel->tenant_id, $units);

        return $this->authorized($channel, fn (string $token) => $this->http()->withToken($token)->get(config('services.youtube.data_url').'/'.$resource, $params));
    }

    /** Analytics API reports.query (Data API quota में नहीं गिना जाता; Google की अलग QPS सीमा) */
    public function analytics(YoutubeChannel $channel, array $params): array
    {
        return $this->authorized($channel, fn (string $token) => $this->http()->withToken($token)->get(config('services.youtube.analytics_url').'/reports', [
            'ids' => 'channel==MINE',
            ...$params,
        ]));
    }

    // ───────────────────────── internals ─────────────────────────

    /** Access token expire हो तो refresh, फिर call; 401 पर एक बार refresh करके दोबारा */
    private function authorized(YoutubeChannel $channel, callable $call): array
    {
        if (! $channel->refresh_token) {
            throw new YouTubeException('YouTube access was removed. Please reconnect the channel.', 'auth', 401);
        }
        if (! $channel->access_token || ! $channel->token_expires_at || $channel->token_expires_at->lt(now()->addMinute())) {
            $this->refresh($channel);
        }

        $response = $this->attempt(fn () => $call((string) $channel->access_token));
        if ($response->status() === 401) {
            $this->refresh($channel);
            $response = $this->attempt(fn () => $call((string) $channel->access_token));
        }

        return $this->decode($response);
    }

    private function attempt(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new YouTubeException('Could not reach YouTube. Please try again.', 'transient');
        }
    }

    private function refresh(YoutubeChannel $channel): void
    {
        $data = $this->token([
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $channel->refresh_token,
        ]);

        $channel->forceFill([
            'access_token' => $data['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($data['expires_in'] ?? 3600)),
            // Google कभी-कभी नया refresh token देता है
            'refresh_token' => $data['refresh_token'] ?? $channel->refresh_token,
        ])->save();
    }

    private function token(array $params): array
    {
        try {
            $response = $this->http()->asForm()->post((string) config('services.youtube.token_url'), [
                'client_id' => config('services.youtube.client_id'),
                'client_secret' => config('services.youtube.client_secret'),
                ...$params,
            ]);
        } catch (ConnectionException) {
            throw new YouTubeException('Could not reach Google. Please try again.', 'transient');
        }

        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error'])) {
            $error = is_string($json['error'] ?? null) ? $json['error'] : ($json['error']['status'] ?? 'error');
            // invalid_grant = refresh token रद्द / expire (user ने access हटाया, password reset, 6 महीने unused, Testing mode 7 दिन)
            throw new YouTubeException(
                $error === 'invalid_grant'
                    ? 'Google access for this channel has expired or was removed. Please reconnect the channel.'
                    : 'Google sign-in failed: '.($json['error_description'] ?? $error),
                in_array($error, ['invalid_grant', 'unauthorized_client'], true) ? 'auth' : ($response->serverError() ? 'transient' : 'other'),
                $response->status(),
            );
        }

        return $json;
    }

    private function decode(Response $response): array
    {
        $json = $response->json() ?? [];
        if ($response->successful()) {
            return is_array($json) ? $json : [];
        }

        $reason = (string) ($json['error']['errors'][0]['reason'] ?? $json['error']['status'] ?? '');
        $message = (string) ($json['error']['message'] ?? 'YouTube request failed.');

        if (in_array($reason, ['quotaExceeded', 'dailyLimitExceeded'], true)) {
            $this->quota->markExhausted();
            throw YouTubeException::quota('YouTube’s daily API limit has been reached. Fresh data will be available tomorrow.');
        }

        $kind = match (true) {
            $response->status() === 401, in_array($reason, ['authError', 'insufficientPermissions', 'forbidden', 'PERMISSION_DENIED', 'UNAUTHENTICATED'], true) => 'auth',
            $response->status() === 429, $response->serverError(), in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'backendError'], true) => 'transient',
            default => 'other',
        };

        throw new YouTubeException(
            $kind === 'auth' ? 'YouTube access for this channel was removed or is missing permissions. Please reconnect.' : $message,
            $kind,
            $response->status(),
        );
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(20)->connectTimeout(10);
    }
}
