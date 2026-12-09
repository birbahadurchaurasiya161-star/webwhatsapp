<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\WebhookEvent;
use App\Services\WhatsApp\ProviderRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Cloud API webhooks (Meta → हमारा server; public, बिना login)।
 *
 *  GET  /api/v1/webhooks/meta/whatsapp   App Dashboard → WhatsApp → Configuration → "Verify and save"
 *                                        (hub.mode=subscribe + hub.verify_token मिले तो hub.challenge लौटाओ)
 *  POST /api/v1/webhooks/meta/whatsapp   X-Hub-Signature-256 (HMAC-SHA256, app secret) ज़रूरी → हर change
 *                                        webhook_events में (dedupe) → queue job → 200 तुरंत
 *
 * Meta 200 न मिलने पर retry करता है (exponential backoff, ~7 दिन तक), इसलिए यहाँ सिर्फ़ store + queue —
 * कोई भारी काम नहीं। Duplicate delivery: (source, external_id) unique; external_id = change का hash।
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly ProviderRegistry $providers) {}

    public function verify(Request $request): Response
    {
        $expected = (string) config('services.meta.webhook_verify_token');
        // PHP query string के "hub.mode" को "hub_mode" बना देता है
        $given = (string) $request->query('hub_verify_token', '');

        if ($request->query('hub_mode') === 'subscribe' && $expected !== '' && hash_equals($expected, $given)) {
            return response((string) $request->query('hub_challenge', ''), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        $raw = $request->getContent();
        $provider = $this->providers->make('meta_cloud');

        // Meta हर POST को app secret से sign करता है — बिना / गलत signature कुछ भी save नहीं
        if (! $provider->verifyWebhook($raw, $request->headers->all())) {
            Log::warning('WhatsApp webhook rejected: invalid or missing X-Hub-Signature-256', ['ip' => $request->ip()]);

            return response('Invalid signature', 403);
        }

        $body = json_decode($raw, true);
        if (! is_array($body) || ($body['object'] ?? null) !== 'whatsapp_business_account') {
            return response('EVENT_RECEIVED', 200);
        }

        foreach ((array) ($body['entry'] ?? []) as $entry) {
            $wabaId = isset($entry['id']) ? (string) $entry['id'] : '';
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                if ($wabaId === '' || $field === '' || ! is_array($change['value'] ?? null)) {
                    continue;
                }

                $item = ['waba_id' => $wabaId, 'time' => $entry['time'] ?? null, 'field' => $field, 'value' => $change['value']];
                $externalId = 'wa:'.hash('sha256', $wabaId.'|'.$field.'|'.json_encode($change['value']));

                $inserted = DB::table('webhook_events')->insertOrIgnore([
                    'source' => WebhookSource::Meta->value,
                    'event_type' => mb_substr('whatsapp.'.$field, 0, 50),
                    'external_id' => $externalId,
                    'payload' => json_encode($item),
                    'signature_valid' => true,
                    'status' => WebhookEventStatus::Received->value,
                    'received_at' => now(),
                ]);

                if ($inserted) {
                    $id = WebhookEvent::query()->where('source', WebhookSource::Meta->value)->where('external_id', $externalId)->value('id');
                    // Queue (redis) में तुरंत लौटता है; sync driver में error हो तो भी Meta को 200 — event "failed" रहकर retry होगा
                    rescue(function () use ($id): void {
                        ProcessWhatsAppWebhook::dispatch((int) $id);   // PendingDispatch statement के अंत में dispatch होता है — closure के अंदर ही
                    }, report: true);
                }
            }
        }

        return response('EVENT_RECEIVED', 200);
    }
}
