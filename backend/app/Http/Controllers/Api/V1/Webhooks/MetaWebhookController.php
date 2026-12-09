<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Enums\IntegrationStatus;
use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessFacebookLeadgen;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\WebhookEvent;
use App\Services\Meta\MetaGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meta → हमारा server (public, बिना login)। हर request की सच्चाई Meta के signature से:
 *
 *  GET  /webhooks/meta/leadgen           → App Dashboard का "Verify and save" (hub.challenge)
 *  POST /webhooks/meta/leadgen           → नया lead: X-Hub-Signature-256 (App Secret HMAC) → event save → queue
 *  POST /webhooks/meta/deauthorize       → user ने हमारा app हटाया (signed_request) → tokens मिटाओ
 *  POST /webhooks/meta/data-deletion     → user ने data मिटाने को कहा (signed_request) → मिटाओ + status URL
 *  GET  /webhooks/meta/data-deletion/{code} → deletion status
 *
 * Response जल्दी (200) — भारी काम queue में; एक leadgen_id एक बार (webhook_events unique)।
 */
class MetaWebhookController extends Controller
{
    public function __construct(private readonly MetaGraph $graph) {}

    public function verify(Request $request): Response
    {
        // PHP query में "hub.mode" को "hub_mode" बना देता है
        $expected = (string) config('services.meta.webhook_verify_token');
        $given = (string) $request->query('hub_verify_token', '');

        if ($request->query('hub_mode') === 'subscribe' && $expected !== '' && hash_equals($expected, $given)) {
            return response((string) $request->query('hub_challenge', ''), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        $raw = $request->getContent();
        if (! $this->graph->validSignature($raw, $request->header('X-Hub-Signature-256'))) {
            return response('Invalid signature', 403);
        }

        $body = json_decode($raw, true);
        if (! is_array($body) || ($body['object'] ?? null) !== 'page') {
            return response('EVENT_RECEIVED', 200);   // दूसरे objects हमें नहीं चाहिए
        }

        foreach ($body['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (($change['field'] ?? null) !== 'leadgen' || empty($value['leadgen_id']) || empty($value['page_id'])) {
                    continue;
                }

                $payload = array_intersect_key($value, array_flip(['leadgen_id', 'page_id', 'form_id', 'ad_id', 'adgroup_id', 'created_time']));
                $inserted = DB::table('webhook_events')->insertOrIgnore([
                    'source' => WebhookSource::Meta->value,
                    'event_type' => 'leadgen',
                    'external_id' => 'leadgen:'.$value['leadgen_id'],
                    'payload' => json_encode($payload),
                    'signature_valid' => true,
                    'status' => WebhookEventStatus::Received->value,
                    'received_at' => now(),
                ]);

                if ($inserted) {
                    $id = WebhookEvent::query()->where('source', WebhookSource::Meta->value)
                        ->where('external_id', 'leadgen:'.$value['leadgen_id'])->value('id');
                    ProcessFacebookLeadgen::dispatch((int) $id);
                }
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    /** User ने Facebook settings से app हटाया → उसके tokens बेकार; हमारी तरफ़ भी मिटाओ */
    public function deauthorize(Request $request): Response
    {
        $data = $this->graph->parseSignedRequest((string) $request->input('signed_request', ''));
        if (! $data || empty($data['user_id'])) {
            return response('Invalid request', 400);
        }

        $this->forgetFacebookUser((string) $data['user_id'], 'You removed this app from Facebook. Reconnect to resume receiving leads.');

        return response('OK', 200);
    }

    /** Meta "Data Deletion Request Callback" — Platform Policy के लिए ज़रूरी */
    public function dataDeletion(Request $request): JsonResponse
    {
        $data = $this->graph->parseSignedRequest((string) $request->input('signed_request', ''));
        if (! $data || empty($data['user_id'])) {
            return response()->json(['error' => 'Invalid request'], 400);
        }

        $this->forgetFacebookUser((string) $data['user_id'], 'Facebook data was deleted at your request.', wipe: true);

        $code = Str::lower(Str::random(20));
        WebhookEvent::query()->create([
            'source' => WebhookSource::Meta,
            'event_type' => 'data_deletion',
            'external_id' => 'deletion:'.$code,
            'payload' => ['completed' => true],     // Facebook user id जान-बूझकर save नहीं
            'signature_valid' => true,
            'status' => WebhookEventStatus::Processed,
            'received_at' => now(),
            'processed_at' => now(),
        ]);

        return response()->json([
            'url' => route('api.v1.webhooks.meta.deletion-status', ['code' => $code]),
            'confirmation_code' => $code,
        ]);
    }

    public function deletionStatus(string $code): JsonResponse
    {
        $event = WebhookEvent::query()->where('source', WebhookSource::Meta->value)->where('external_id', 'deletion:'.$code)->first();
        abort_if($event === null, 404, 'Unknown confirmation code.');

        return response()->json([
            'confirmation_code' => $code,
            'status' => 'completed',
            'completed_at' => $event->processed_at?->toIso8601String(),
            'details' => ($event->payload['product'] ?? null) === 'instagram'
                ? 'The Instagram access token, connected account and its message history linked to this Instagram account have been deleted.'
                : 'Facebook access tokens, connected pages and lead form settings linked to this Facebook account have been deleted.',
        ]);
    }

    /** इस Facebook user से जुड़े हर workspace के connection (tenant scope के बिना — system callback) */
    private function forgetFacebookUser(string $fbUserId, string $reason, bool $wipe = false): void
    {
        $integrations = Integration::withoutTenantScope()
            ->where('provider', Integration::FACEBOOK_LEAD_ADS)
            ->where('settings->fb_user_id', $fbUserId)
            ->get();

        foreach ($integrations as $integration) {
            DB::transaction(function () use ($integration, $reason, $wipe): void {
                if ($wipe) {
                    FacebookPage::withoutTenantScope()->where('integration_id', $integration->id)->delete();
                } else {
                    FacebookPage::withoutTenantScope()->where('integration_id', $integration->id)->update([
                        'access_token' => null,
                        'is_subscribed' => false,
                        'status' => FacebookPage::STATUS_DISCONNECTED,
                        'last_error' => $reason,
                    ]);
                }
                $settings = $integration->settings ?? [];
                unset($settings['fb_user_name']);
                $integration->forceFill([
                    'status' => IntegrationStatus::Disconnected,
                    'credentials' => null,
                    'last_error' => $reason,
                    'settings' => $wipe ? null : $settings,
                ])->save();
            });
        }
    }
}
