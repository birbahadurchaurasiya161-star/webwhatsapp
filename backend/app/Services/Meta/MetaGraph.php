<?php

namespace App\Services\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Meta Graph API client — सिर्फ़ official HTTPS API (कोई scraping / unofficial endpoint नहीं)।
 *
 * हर token वाली call में appsecret_proof (HMAC-SHA256(token, app_secret)) — चोरी हुआ token
 * बिना हमारे App Secret के किसी काम का नहीं (App Dashboard में "Require App Secret" चालू रखें)।
 * Tokens कभी log नहीं होते; errors में सिर्फ़ Meta का message।
 */
class MetaGraph
{
    public function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'));
    }

    public function appId(): string
    {
        return (string) config('services.meta.app_id');
    }

    public function version(): string
    {
        return (string) config('services.meta.graph_version');
    }

    /** Facebook Login dialog URL (OAuth) */
    public function loginUrl(string $redirectUri, string $state, array $scopes, bool $rerequest = false): string
    {
        return rtrim((string) config('services.meta.dialog_url'), '/').'/'.$this->version().'/dialog/oauth?'.http_build_query(array_filter([
            'client_id' => $this->appId(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
            'scope' => implode(',', $scopes),
            'auth_type' => $rerequest ? 'rerequest' : null,
        ]));
    }

    /** code → short-lived user token */
    public function exchangeCode(string $code, string $redirectUri): array
    {
        return $this->get('oauth/access_token', [
            'client_id' => $this->appId(),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
    }

    /** short-lived → long-lived user token (~60 दिन) */
    public function longLivedToken(string $shortToken): array
    {
        return $this->get('oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->appId(),
            'client_secret' => config('services.meta.app_secret'),
            'fb_exchange_token' => $shortToken,
        ]);
    }

    /** Token की हालत: is_valid, expires_at, data_access_expires_at, scopes (app token से) */
    public function debugToken(string $token): array
    {
        $data = $this->get('debug_token', [
            'input_token' => $token,
            'access_token' => $this->appId().'|'.config('services.meta.app_secret'),
        ]);

        return $data['data'] ?? [];
    }

    /** @param  array<string, mixed>  $params */
    public function get(string $path, array $params = [], ?string $token = null): array
    {
        return $this->send('get', $path, $params, $token);
    }

    /** @param  array<string, mixed>  $params */
    public function post(string $path, array $params = [], ?string $token = null): array
    {
        return $this->send('post', $path, $params, $token);
    }

    /** @param  array<string, mixed>  $params */
    public function delete(string $path, array $params = [], ?string $token = null): array
    {
        return $this->send('delete', $path, $params, $token);
    }

    /** @param  array<string, mixed>  $params */
    private function send(string $method, string $path, array $params, ?string $token): array
    {
        $url = rtrim((string) config('services.meta.graph_url'), '/').'/'.$this->version().'/'.ltrim($path, '/');

        try {
            $request = Http::acceptJson()->timeout(20)->connectTimeout(10);
            if ($token !== null) {
                // Token URL में नहीं (server / proxy logs में न दिखे) — Authorization header में
                $request = $request->withToken($token);
                $params['appsecret_proof'] = hash_hmac('sha256', $token, (string) config('services.meta.app_secret'));
            }
            /** @var Response $response */
            $response = $method === 'get' ? $request->get($url, $params) : $request->asForm()->{$method}($url, $params);
        } catch (ConnectionException $e) {
            throw new MetaGraphException('Could not reach Facebook. Please try again.', null, null, 0);
        }

        $json = $response->json() ?? [];
        if ($response->failed() || isset($json['error'])) {
            $error = $json['error'] ?? [];
            throw new MetaGraphException(
                (string) ($error['error_user_msg'] ?? $error['message'] ?? 'Facebook request failed.'),
                isset($error['code']) ? (int) $error['code'] : null,
                isset($error['error_subcode']) ? (int) $error['error_subcode'] : null,
                $response->status(),
            );
        }

        return is_array($json) ? $json : [];
    }

    /** Cursor pagination — सारे पन्ने (सीमा के साथ, ताकि गलती से अनगिनत calls न हों) */
    public function paginate(string $path, array $params, string $token, int $maxPages = 10): array
    {
        $items = [];
        $after = null;
        for ($i = 0; $i < $maxPages; $i++) {
            $page = $this->get($path, array_filter([...$params, 'after' => $after]), $token);
            array_push($items, ...($page['data'] ?? []));
            $after = $page['paging']['cursors']['after'] ?? null;
            if (! isset($page['paging']['next']) || ! $after) {
                break;
            }
        }

        return $items;
    }

    /** Meta signed_request (deauthorize / data deletion callbacks) — App Secret से जाँच */
    public function parseSignedRequest(string $signedRequest): ?array
    {
        $parts = explode('.', $signedRequest, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$sig, $payload] = $parts;
        $decode = fn (string $v) => base64_decode(strtr($v, '-_', '+/'), true);

        $expected = hash_hmac('sha256', $payload, (string) config('services.meta.app_secret'), true);
        $given = $decode($sig);
        if ($given === false || ! hash_equals($expected, $given)) {
            return null;
        }

        $data = json_decode((string) $decode($payload), true);

        return is_array($data) && ($data['algorithm'] ?? '') === 'HMAC-SHA256' ? $data : null;
    }

    /** Webhook X-Hub-Signature-256 = "sha256=" + HMAC(raw body, app secret) */
    public function validSignature(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('services.meta.app_secret');
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), $header);
    }
}
