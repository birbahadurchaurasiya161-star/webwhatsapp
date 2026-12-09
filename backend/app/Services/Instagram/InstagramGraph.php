<?php

namespace App\Services\Instagram;

use App\Services\Meta\MetaGraphException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Instagram API with Instagram Login — सिर्फ़ official graph.instagram.com (कोई scraping / unofficial endpoint नहीं)।
 *
 * Rate limits: Meta हर response में X-Business-Use-Case-Usage / X-App-Usage देता है।
 * 90%+ पहुँचते ही (या estimated_time_to_regain_access > 0) उस account की calls कुछ मिनट रोक दी जाती हैं —
 * queue jobs transient error पाकर बाद में फिर कोशिश करते हैं; Meta का block नहीं लगता।
 * Token Authorization header में (URL / logs में नहीं)।
 */
class InstagramGraph
{
    /** इतने % के बाद रुक जाओ */
    private const USAGE_THRESHOLD = 90;

    public function isConfigured(): bool
    {
        return filled(config('services.instagram.app_id')) && filled(config('services.instagram.app_secret'));
    }

    public function appId(): string
    {
        return (string) config('services.instagram.app_id');
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return config('services.instagram.oauth_url').'?'.http_build_query([
            'client_id' => $this->appId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(',', config('services.instagram.scopes')),
            'state' => $state,
            'enable_fb_login' => 0,
            'force_reauth' => 'true',
        ]);
    }

    /** code → short-lived token (+ user_id, permissions) */
    public function exchangeCode(string $code, string $redirectUri): array
    {
        $response = $this->http()->asForm()->post((string) config('services.instagram.token_url'), [
            'client_id' => $this->appId(),
            'client_secret' => config('services.instagram.app_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
            'code' => preg_replace('/#_$/', '', $code),   // Instagram कभी-कभी code के अंत में "#_" जोड़ता है
        ]);
        $json = $this->decode($response);

        // कुछ versions {data: [{…}]} लौटाते हैं
        $data = $json['data'][0] ?? $json;
        if (is_string($data['permissions'] ?? null)) {
            $data['permissions'] = explode(',', $data['permissions']);
        }

        return $data;
    }

    /** short → long-lived (60 दिन) */
    public function longLivedToken(string $shortToken): array
    {
        return $this->decode($this->http()->get($this->root().'access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('services.instagram.app_secret'),
            'access_token' => $shortToken,
        ]));
    }

    /** long-lived token refresh (token कम-से-कम 24 घंटे पुराना और अभी valid होना चाहिए) */
    public function refreshToken(string $token): array
    {
        return $this->decode($this->http()->get($this->root().'refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => $token,
        ]));
    }

    /** @param  array<string, mixed>  $params */
    public function get(string $path, array $params, string $token, ?string $throttleKey = null): array
    {
        return $this->send('get', $path, $params, $token, $throttleKey);
    }

    /** @param  array<string, mixed>  $params */
    public function post(string $path, array $params, string $token, ?string $throttleKey = null): array
    {
        return $this->send('post', $path, $params, $token, $throttleKey);
    }

    /** @param  array<string, mixed>  $params */
    public function delete(string $path, array $params, string $token, ?string $throttleKey = null): array
    {
        return $this->send('delete', $path, $params, $token, $throttleKey);
    }

    /** इस account पर अभी रुकना है? (seconds बाकी) */
    public function throttledFor(string $key): int
    {
        $until = Cache::get("ig_throttle:{$key}");

        return $until ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    /** Webhook X-Hub-Signature-256 — Instagram app secret या Meta app secret (Dashboard setup के हिसाब से) */
    public function validSignature(string $rawBody, ?string $header): bool
    {
        if (! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }
        foreach (array_filter([config('services.instagram.app_secret'), config('services.meta.app_secret')]) as $secret) {
            if (hash_equals('sha256='.hash_hmac('sha256', $rawBody, (string) $secret), $header)) {
                return true;
            }
        }

        return false;
    }

    /** Instagram Login के deauthorize / data deletion callbacks का signed_request */
    public function parseSignedRequest(string $signedRequest): ?array
    {
        $parts = explode('.', $signedRequest, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$sig, $payload] = $parts;
        $decode = fn (string $v) => base64_decode(strtr($v, '-_', '+/'), true);
        $given = $decode($sig);

        foreach (array_filter([config('services.instagram.app_secret'), config('services.meta.app_secret')]) as $secret) {
            if ($given !== false && hash_equals(hash_hmac('sha256', $payload, (string) $secret, true), $given)) {
                $data = json_decode((string) $decode($payload), true);

                return is_array($data) && ($data['algorithm'] ?? '') === 'HMAC-SHA256' ? $data : null;
            }
        }

        return null;
    }

    // ───────────────────────── internals ─────────────────────────

    /** @param  array<string, mixed>  $params */
    private function send(string $method, string $path, array $params, string $token, ?string $throttleKey): array
    {
        if ($throttleKey && ($wait = $this->throttledFor($throttleKey)) > 0) {
            throw new MetaGraphException("Instagram rate limit reached. Retrying in about {$this->minutes($wait)}.", 4, null, 429);
        }

        try {
            $request = $this->http()->withToken($token);
            $url = $this->base().ltrim($path, '/');
            /** @var Response $response */
            $response = match ($method) {
                'get' => $request->get($url, $params),
                'post' => $request->asJson()->post($url, $params),
                default => $request->delete($url, $params),
            };
        } catch (ConnectionException) {
            throw new MetaGraphException('Could not reach Instagram. Please try again.', null, null, 0);
        }

        if ($throttleKey) {
            $this->trackUsage($throttleKey, $response);
        }

        return $this->decode($response, $throttleKey);
    }

    private function decode(Response $response, ?string $throttleKey = null): array
    {
        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error'])) {
            $error = $json['error'] ?? [];
            $code = isset($error['code']) ? (int) $error['code'] : null;
            $e = new MetaGraphException(
                $this->friendly($code, isset($error['error_subcode']) ? (int) $error['error_subcode'] : null)
                    ?? (string) ($error['error_user_msg'] ?? $error['message'] ?? $json['error_message'] ?? 'Instagram request failed.'),
                $code,
                isset($error['error_subcode']) ? (int) $error['error_subcode'] : null,
                $response->status(),
            );
            // Rate limit error → कुछ मिनट रुको
            if ($throttleKey && in_array($code, [4, 17, 32, 613, 80002], true)) {
                Cache::put("ig_throttle:{$throttleKey}", now()->addMinutes(5)->getTimestamp(), now()->addMinutes(5));
            }
            throw $e;
        }

        return is_array($json) ? $json : [];
    }

    /** Usage headers → 90%+ हो तो रुकने का समय cache में */
    private function trackUsage(string $key, Response $response): void
    {
        $max = 0;
        $regain = 0;

        foreach (['X-Business-Use-Case-Usage', 'X-App-Usage'] as $header) {
            $raw = $response->header($header);
            if (! $raw) {
                continue;
            }
            $data = json_decode($raw, true);
            if (! is_array($data)) {
                continue;
            }
            // BUC: {"<id>": [{call_count, total_cputime, total_time, estimated_time_to_regain_access}]}; App: {call_count, …}
            $rows = array_is_list($data) || ! isset($data['call_count']) ? collect($data)->flatten(1)->filter('is_array')->all() : [$data];
            foreach ($rows as $row) {
                $max = max($max, (int) ($row['call_count'] ?? 0), (int) ($row['total_cputime'] ?? 0), (int) ($row['total_time'] ?? 0));
                $regain = max($regain, (int) ($row['estimated_time_to_regain_access'] ?? 0));
            }
        }

        if ($regain > 0 || $max >= self::USAGE_THRESHOLD) {
            $minutes = max(1, $regain ?: 5);
            Cache::put("ig_throttle:{$key}", now()->addMinutes($minutes)->getTimestamp(), now()->addMinutes($minutes));
        }
    }

    /** जाने-पहचाने Instagram messaging errors → साफ़ English message (UI में) */
    private function friendly(?int $code, ?int $subcode): ?string
    {
        return match (true) {
            $code === 10 && $subcode === 2534022 => 'This message was not sent because the 24-hour reply window has closed. The customer needs to message you first.',
            $code === 551 || $subcode === 1545041 => 'This person is not available to receive messages right now.',
            $code === 100 && $subcode === 2018001 => 'This Instagram user could not be found.',
            $code === 190 => 'Instagram access has expired or was removed. Please reconnect the account.',
            default => null,
        };
    }

    private function minutes(int $seconds): string
    {
        $m = (int) ceil($seconds / 60);

        return $m.' minute'.($m === 1 ? '' : 's');
    }

    /** Token endpoints बिना version के */
    private function root(): string
    {
        return rtrim((string) config('services.instagram.graph_url'), '/').'/';
    }

    private function base(): string
    {
        return rtrim((string) config('services.instagram.graph_url'), '/').'/'.config('services.instagram.graph_version').'/';
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(20)->connectTimeout(10);
    }
}
