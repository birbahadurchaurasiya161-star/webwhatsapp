<?php

namespace App\Services\WhatsApp\Meta;

use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\WhatsAppProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Cloud API (Graph API) HTTP client।
 *  - Version एक जगह: services.meta.graph_version
 *  - Token सिर्फ़ Authorization header में + appsecret_proof (token चोरी हो तो भी app secret बिना बेकार)
 *  - JSON body (messages / templates), multipart (media), form (register / subscribe)
 *  - हर error → MetaErrorClassifier → WhatsAppProviderException
 */
class CloudApiClient
{
    public function baseUrl(): string
    {
        return rtrim((string) config('services.meta.graph_url'), '/').'/'.config('services.meta.graph_version');
    }

    /** @param  array<string, mixed>  $query */
    public function get(string $path, string $token, array $query = []): array
    {
        return $this->decode($this->attempt(fn () => $this->request($token)->get($this->url($path), $query)));
    }

    /** @param  array<string, mixed>  $body */
    public function postJson(string $path, string $token, array $body = []): array
    {
        return $this->decode($this->attempt(fn () => $this->request($token)->asJson()->post($this->url($path), $body)));
    }

    /** @param  array<string, mixed>  $query */
    public function delete(string $path, string $token, array $query = []): array
    {
        return $this->decode($this->attempt(fn () => $this->request($token)->delete($this->url($path).($query ? '?'.http_build_query($query) : ''))));
    }

    /** @param  array<string, string>  $fields */
    public function upload(string $path, string $token, MediaFile $file, array $fields): array
    {
        return $this->decode($this->attempt(fn () => $this->request($token, (int) config('whatsapp.meta.media_timeout'))
            ->attach('file', $file->contents, $file->filename ?? 'upload', ['Content-Type' => $file->mimeType])
            ->post($this->url($path), $fields)));
    }

    /** Media URL (lookaside.fbsbx.com) — इसी token से, सिर्फ़ ~5 मिनट valid */
    public function download(string $url, string $token): Response
    {
        $response = $this->attempt(fn () => Http::withToken($token)->timeout((int) config('whatsapp.meta.media_timeout'))->connectTimeout(10)->get($url));
        if ($response->failed()) {
            $this->decode($response);
        }

        return $response;
    }

    /** OAuth endpoints (token नहीं, app credentials) */
    public function oauth(string $path, array $query): array
    {
        return $this->decode($this->attempt(fn () => Http::acceptJson()->timeout(20)->connectTimeout(10)->get($this->url($path), [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            ...$query,
        ])));
    }

    /** debug_token — token किसका है, कौन-सी permissions, किन WABA पर */
    public function debugToken(string $token): array
    {
        $app = config('services.meta.app_id').'|'.config('services.meta.app_secret');

        return $this->decode($this->attempt(fn () => Http::acceptJson()->timeout(20)->withToken($app)->get($this->url('debug_token'), ['input_token' => $token])))['data'] ?? [];
    }

    // ───────────────────────── internals ─────────────────────────

    private function request(string $token, ?int $timeout = null): PendingRequest
    {
        return Http::acceptJson()
            ->withToken($token)
            ->withQueryParameters(['appsecret_proof' => hash_hmac('sha256', $token, (string) config('services.meta.app_secret'))])
            ->timeout($timeout ?? (int) config('whatsapp.meta.timeout'))
            ->connectTimeout(10);
    }

    private function url(string $path): string
    {
        return $this->baseUrl().'/'.ltrim($path, '/');
    }

    private function attempt(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new WhatsAppProviderException('Could not reach WhatsApp. Please try again.', WhatsAppProviderException::TRANSIENT);
        }
    }

    private function decode(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->successful() && ! isset($json['error'])) {
            return $json;
        }

        $retryAfter = $response->header('Retry-After');

        throw MetaErrorClassifier::fromGraph(
            is_array($json['error'] ?? null) ? $json['error'] : ['message' => 'WhatsApp request failed (HTTP '.$response->status().').'],
            $response->status(),
            is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
