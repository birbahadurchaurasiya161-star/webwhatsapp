<?php

namespace App\Services\WhatsApp\Meta;

use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\WhatsAppApiLogger;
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
 *  - हर call → WhatsAppApiLogger (सिर्फ़ path, status, error; कोई secret नहीं)
 */
class CloudApiClient
{
    public function __construct(private readonly WhatsAppApiLogger $logger) {}

    public function baseUrl(): string
    {
        return rtrim((string) config('services.meta.graph_url'), '/').'/'.config('services.meta.graph_version');
    }

    /** @param  array<string, mixed>  $query */
    public function get(string $path, string $token, array $query = []): array
    {
        return $this->run('GET', $this->url($path), fn () => $this->request($token)->get($this->url($path), $query));
    }

    /** @param  array<string, mixed>  $body */
    public function postJson(string $path, string $token, array $body = []): array
    {
        return $this->run('POST', $this->url($path), fn () => $this->request($token)->asJson()->post($this->url($path), $body));
    }

    /** @param  array<string, mixed>  $query */
    public function delete(string $path, string $token, array $query = []): array
    {
        return $this->run('DELETE', $this->url($path), fn () => $this->request($token)->withQueryParameters($query)->delete($this->url($path)));   // URL में ?query नहीं — Guzzle का query option उसे हटा देता है
    }

    /** @param  array<string, string>  $fields */
    public function upload(string $path, string $token, MediaFile $file, array $fields): array
    {
        return $this->run('POST', $this->url($path), fn () => $this->request($token, (int) config('whatsapp.meta.media_timeout'))
            ->attach('file', $file->contents, $file->filename ?? 'upload', ['Content-Type' => $file->mimeType])
            ->post($this->url($path), $fields));
    }

    /** Media URL (lookaside.fbsbx.com) — इसी token से, सिर्फ़ ~5 मिनट valid */
    public function download(string $url, string $token): Response
    {
        $response = null;
        $this->run('GET', $url, function () use ($url, $token, &$response) {
            return $response = Http::withToken($token)->timeout((int) config('whatsapp.meta.media_timeout'))->connectTimeout(10)->get($url);
        }, raw: true);

        return $response;
    }

    /** OAuth endpoints (token नहीं, app credentials — log में सिर्फ़ path) */
    public function oauth(string $path, array $query): array
    {
        return $this->run('GET', $this->url($path), fn () => Http::acceptJson()->timeout(20)->connectTimeout(10)->get($this->url($path), [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            ...$query,
        ]));
    }

    /** debug_token — token किसका है, कौन-सी permissions, किन WABA पर, कब expire */
    public function debugToken(string $token): array
    {
        $app = config('services.meta.app_id').'|'.config('services.meta.app_secret');

        return $this->run('GET', $this->url('debug_token'), fn () => Http::acceptJson()->timeout(20)->connectTimeout(10)->withToken($app)->get($this->url('debug_token'), ['input_token' => $token]))['data'] ?? [];
    }

    // ───────────────────────── internals ─────────────────────────

    /** Call + timing + error mapping + log */
    private function run(string $method, string $url, callable $call, bool $raw = false): array
    {
        $start = hrtime(true);
        $ms = fn () => (int) ((hrtime(true) - $start) / 1_000_000);

        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException) {
            $e = new WhatsAppProviderException('Could not reach WhatsApp. Please try again.', WhatsAppProviderException::TRANSIENT);
            $this->logger->record($method, $url, null, $ms(), $e);

            throw $e;
        }

        $json = $raw && $response->successful() ? [] : $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->successful() && ! isset($json['error'])) {
            $this->logger->record($method, $url, $response->status(), $ms());

            return $json;
        }

        $error = is_array($json['error'] ?? null) ? $json['error'] : ['message' => 'WhatsApp request failed (HTTP '.$response->status().').'];
        $retryAfter = $response->header('Retry-After');
        $e = MetaErrorClassifier::fromGraph($error, $response->status(), is_numeric($retryAfter) ? (int) $retryAfter : null);
        $this->logger->record($method, $url, $response->status(), $ms(), $e, isset($error['fbtrace_id']) ? (string) $error['fbtrace_id'] : null);

        throw $e;
    }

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
}
