<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\InstagramAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\ActiveTenantMember;
use App\Services\Instagram\InstagramConnectionService;
use App\Services\Instagram\InstagramGraph;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Instagram accounts (tenant settings) — integrations.manage, सिर्फ़ current workspace।
 *
 *  GET    /integrations/instagram                        → accounts (tokens कभी नहीं)
 *  POST   /integrations/instagram/connect                → Instagram Login URL
 *  POST   /integrations/instagram/callback  {code,state} → eligibility जाँच + token + webhook
 *  POST   /integrations/instagram/accounts/{account}/check      → token refresh / health
 *  POST   /integrations/instagram/accounts/{account}/subscribe  → webhook फिर चालू करो
 *  PATCH  /integrations/instagram/accounts/{account}     → {auto_create_leads?, assigned_user_id?}
 *  DELETE /integrations/instagram/accounts/{account}     → disconnect
 */
class InstagramController extends Controller
{
    public function __construct(private readonly InstagramConnectionService $instagram) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(['data' => $this->overview()]);
    }

    public function connect(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(['url' => $this->instagram->startConnect($this->tenant(), $request->user())]);
    }

    public function callback(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2000'],
            'state' => ['required', 'string', 'max:100'],
        ]);

        $account = $this->instagram->completeConnect($this->tenant(), $request->user(), $data['code'], $data['state']);
        Audit::record($request, 'integration.instagram.connected', $account, $this->tenant()->getKey(), null, ['username' => $account->username]);

        return response()->json(['message' => "@{$account->username} connected. New Instagram messages will appear in Instagram DMs.", 'data' => $this->overview()]);
    }

    public function check(Request $request, InstagramAccount $account): JsonResponse
    {
        $this->authorizeManage($request->user());
        $result = $this->instagram->checkHealth($account, forceRefresh: false);

        return response()->json([
            'message' => $result === 'error' ? 'This account needs to be reconnected.' : "@{$account->username} is connected and healthy.",
            'data' => $this->overview(),
        ]);
    }

    public function subscribe(Request $request, InstagramAccount $account): JsonResponse
    {
        $this->authorizeManage($request->user());
        abort_unless($account->isUsable(), 422, 'This account needs to be reconnected first.');
        $this->instagram->subscribe($account);

        return response()->json(['message' => 'Message notifications are on.', 'data' => $this->overview()]);
    }

    public function update(Request $request, InstagramAccount $account): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'auto_create_leads' => ['sometimes', 'boolean'],
            'assigned_user_id' => ['sometimes', 'nullable', 'string', new ActiveTenantMember],
        ]);
        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id'] ? User::query()->where('ulid', $data['assigned_user_id'])->value('id') : null;
        }
        $account->fill($data)->save();

        return response()->json(['message' => 'Instagram settings saved.', 'data' => $this->overview()]);
    }

    public function destroy(Request $request, InstagramAccount $account): JsonResponse
    {
        $this->authorizeManage($request->user());
        $this->instagram->disconnect($account);
        Audit::record($request, 'integration.instagram.disconnected', $account, $this->tenant()->getKey(), null, ['username' => $account->username]);

        return response()->json(['message' => "@{$account->username} disconnected. Leads created from Instagram are kept.", 'data' => $this->overview()]);
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        return [
            'configured' => app(InstagramGraph::class)->isConfigured(),
            'required_permissions' => config('services.instagram.scopes'),
            'accounts' => InstagramAccount::query()->with(['assignee:id,ulid,name', 'connectedBy:id,name'])->withCount('conversations')->orderBy('username')->get()
                ->map(fn (InstagramAccount $a) => [
                    'id' => $a->id,
                    'username' => $a->username,
                    'name' => $a->name,
                    'account_type' => $a->account_type,
                    'profile_picture_url' => $a->profile_picture_url,
                    'status' => $a->status,
                    'is_subscribed' => $a->is_subscribed,
                    'last_error' => $a->last_error,
                    'token_expires_at' => $a->token_expires_at?->toIso8601String(),
                    'last_webhook_at' => $a->last_webhook_at?->toIso8601String(),
                    'auto_create_leads' => $a->auto_create_leads,
                    'assigned_user' => $a->assignee ? ['id' => $a->assignee->ulid, 'name' => $a->assignee->name] : null,
                    'connected_by' => $a->connectedBy?->name,
                    'connected_at' => $a->created_at?->toIso8601String(),
                    'conversations_count' => $a->conversations_count,
                ])->values(),
        ];
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return app(CurrentTenant::class)->get();
    }

    private function authorizeManage(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->has($user, 'integrations.manage'), 403, 'You do not have permission to manage integrations.');
    }
}
