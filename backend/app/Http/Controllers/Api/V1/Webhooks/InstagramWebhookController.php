<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessInstagramWebhook;
use App\Models\InstagramAccount;
use App\Models\WebhookEvent;
use App\Services\Instagram\InstagramGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Instagram (Meta) → हमारा server (public, बिना login; सच्चाई signature / signed_request से)।
 *
 *  GET  /webhooks/meta/instagram          → App Dashboard "Verify and save"
 *  POST /webhooks/meta/instagram          → messaging events → webhook_events → queue (200 तुरंत)
 *  POST /webhooks/instagram/deauthorize   → user ने app हटाया → token मिटाओ
 *  POST /webhooks/instagram/data-deletion → data मिटाओ + status URL (Meta policy)
 */
class InstagramWebhookController extends Controller
{
    public function __construct(private readonly InstagramGraph $graph) {}

    public function verify(Request $request): Response
    {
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
        if (! is_array($body) || ($body['object'] ?? null) !== 'instagram') {
            return response('EVENT_RECEIVED', 200);
        }

        foreach ($body['entry'] ?? [] as $entry) {
            if (empty($entry['id']) || empty($entry['messaging'])) {
                continue;   // comments / mentions आदि — हम subscribe नहीं करते
            }

            $entry = ['id' => (string) $entry['id'], 'time' => $entry['time'] ?? null, 'messaging' => array_values($entry['messaging'])];
            $externalId = 'ig:'.hash('sha256', json_encode($entry));

            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'source' => WebhookSource::Meta->value,
                'event_type' => 'instagram_messaging',
                'external_id' => $externalId,
                'payload' => json_encode($entry),
                'signature_valid' => true,
                'status' => WebhookEventStatus::Received->value,
                'received_at' => now(),
            ]);

            if ($inserted) {
                $id = WebhookEvent::query()->where('source', WebhookSource::Meta->value)->where('external_id', $externalId)->value('id');
                ProcessInstagramWebhook::dispatch((int) $id);
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    public function deauthorize(Request $request): Response
    {
        $data = $this->graph->parseSignedRequest((string) $request->input('signed_request', ''));
        if (! $data || empty($data['user_id'])) {
            return response('Invalid request', 400);
        }

        $this->accountsFor((string) $data['user_id'])->each(fn (InstagramAccount $a) => $a->forceFill([
            'access_token' => null,
            'is_subscribed' => false,
            'status' => InstagramAccount::STATUS_DISCONNECTED,
            'last_error' => 'You removed this app from Instagram. Reconnect to receive messages again.',
        ])->save());

        return response('OK', 200);
    }

    public function dataDeletion(Request $request): JsonResponse
    {
        $data = $this->graph->parseSignedRequest((string) $request->input('signed_request', ''));
        if (! $data || empty($data['user_id'])) {
            return response()->json(['error' => 'Invalid request'], 400);
        }

        // account + उसकी conversations / messages (cascade)। CRM में बनी Leads workspace का business record हैं।
        $this->accountsFor((string) $data['user_id'])->each(fn (InstagramAccount $a) => $a->delete());

        $code = Str::lower(Str::random(20));
        WebhookEvent::query()->create([
            'source' => WebhookSource::Meta,
            'event_type' => 'data_deletion',
            'external_id' => 'deletion:'.$code,
            'payload' => ['completed' => true, 'product' => 'instagram'],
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

    /** @return Collection<int, InstagramAccount> */
    private function accountsFor(string $userId)
    {
        return InstagramAccount::withoutTenantScope()
            ->where(fn ($q) => $q->where('ig_user_id', $userId)->orWhere('app_scoped_id', $userId))
            ->get();
    }
}
