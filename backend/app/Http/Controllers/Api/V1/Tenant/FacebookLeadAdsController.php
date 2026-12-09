<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Jobs\ImportFacebookFormLeads;
use App\Models\FacebookLeadForm;
use App\Models\FacebookPage;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\ActiveTenantMember;
use App\Services\Meta\FacebookConnectionService;
use App\Services\Meta\MetaGraph;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Facebook Lead Ads (tenant) — सब integrations.manage permission से, सिर्फ़ current workspace का।
 *
 *  GET    /integrations/facebook                         → status, pages, forms (tokens कभी नहीं)
 *  POST   /integrations/facebook/connect                 → Facebook Login URL
 *  POST   /integrations/facebook/callback  {code,state}  → tokens + pages save
 *  POST   /integrations/facebook/check                   → token health अभी
 *  DELETE /integrations/facebook                         → disconnect
 *  POST   /integrations/facebook/pages/{page}/subscribe  · DELETE (बंद)
 *  POST   /integrations/facebook/pages/{page}/forms/sync → forms की list ताज़ा
 *  PATCH  /integrations/facebook/forms/{form}            → {is_enabled?, assigned_user_id?}
 *  POST   /integrations/facebook/forms/{form}/import     → हाल की leads (queue)
 *
 * {page} / {form} = हमारे DB ids — TenantScope से binding; दूसरे workspace का → 404।
 */
class FacebookLeadAdsController extends Controller
{
    public function __construct(private readonly FacebookConnectionService $facebook) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(['data' => $this->overview()]);
    }

    public function connect(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(['url' => $this->facebook->startConnect($this->tenant(), $request->user())]);
    }

    public function callback(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2000'],
            'state' => ['required', 'string', 'max:100'],
        ]);

        $integration = $this->facebook->completeConnect($this->tenant(), $request->user(), $data['code'], $data['state']);
        $this->facebook->resubscribe($integration);
        Audit::record($request, 'integration.facebook.connected', $integration, $this->tenant()->getKey(), null, [
            'pages' => $integration->facebookPages()->count(),
        ]);

        return response()->json(['message' => 'Facebook connected. Choose the pages to receive leads from.', 'data' => $this->overview()]);
    }

    public function check(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $integration = $this->facebook->integration();
        abort_if($integration === null, 404, 'Facebook is not connected.');

        $result = $this->facebook->checkHealth($integration);

        return response()->json([
            'message' => $result['broken'] > 0 ? 'Some pages need to be reconnected.' : 'Facebook connection is healthy.',
            'data' => $this->overview(),
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $integration = $this->facebook->integration();
        abort_if($integration === null, 404, 'Facebook is not connected.');

        $this->facebook->disconnect($integration);
        Audit::record($request, 'integration.facebook.disconnected', $integration, $this->tenant()->getKey());

        return response()->json(['message' => 'Facebook disconnected. Your existing leads are kept.', 'data' => $this->overview()]);
    }

    public function subscribe(Request $request, FacebookPage $page): JsonResponse
    {
        $this->authorizeManage($request->user());
        $this->facebook->subscribe($page);
        Audit::record($request, 'integration.facebook.page_subscribed', $page, $this->tenant()->getKey(), null, ['page' => $page->name]);

        return response()->json(['message' => "New leads from {$page->name} will now arrive in your CRM.", 'data' => $this->overview()]);
    }

    public function unsubscribe(Request $request, FacebookPage $page): JsonResponse
    {
        $this->authorizeManage($request->user());
        $this->facebook->unsubscribe($page);
        Audit::record($request, 'integration.facebook.page_unsubscribed', $page, $this->tenant()->getKey(), null, ['page' => $page->name]);

        return response()->json(['message' => "Stopped receiving leads from {$page->name}.", 'data' => $this->overview()]);
    }

    public function syncForms(Request $request, FacebookPage $page): JsonResponse
    {
        $this->authorizeManage($request->user());
        $count = $this->facebook->syncForms($page);

        return response()->json(['message' => "{$count} lead forms found on {$page->name}.", 'data' => $this->overview()]);
    }

    public function updateForm(Request $request, FacebookLeadForm $form): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'assigned_user_id' => ['sometimes', 'nullable', 'string', new ActiveTenantMember],
        ]);

        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id'] ? User::query()->where('ulid', $data['assigned_user_id'])->value('id') : null;
        }
        $form->fill($data)->save();

        return response()->json(['message' => 'Lead form updated.', 'data' => $this->overview()]);
    }

    public function importForm(Request $request, FacebookLeadForm $form): JsonResponse
    {
        $this->authorizeManage($request->user());
        abort_unless($form->page?->isUsable(), 422, 'This page needs to be reconnected first.');

        ImportFacebookFormLeads::dispatch($this->tenant()->getKey(), $form->getKey());

        return response()->json(['message' => "Importing recent leads from \"{$form->name}\". They will appear in Leads shortly."], 202);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array<string, mixed> */
    private function overview(): array
    {
        $integration = $this->facebook->integration();
        $settings = $integration?->settings ?? [];
        $pages = $integration
            ? $integration->facebookPages()->with(['forms' => fn ($q) => $q->orderByRaw("CASE WHEN fb_status = 'ACTIVE' THEN 0 ELSE 1 END")->orderBy('name'), 'forms.assignee:id,ulid,name'])->orderBy('name')->get()
            : collect();

        return [
            'configured' => app(MetaGraph::class)->isConfigured(),
            'connected' => $integration !== null,
            'required_permissions' => config('services.meta.lead_ads_scopes'),
            'integration' => $integration ? [
                'status' => $integration->status?->value,
                'facebook_user' => $settings['fb_user_name'] ?? null,
                'token_expires_at' => $settings['token_expires_at'] ?? null,
                'data_access_expires_at' => $settings['data_access_expires_at'] ?? null,
                'last_error' => $integration->last_error,
                'last_checked_at' => $integration->last_synced_at?->toIso8601String(),
                'connected_at' => $integration->created_at?->toIso8601String(),
                'connected_by' => $integration->connectedBy?->name,
            ] : null,
            'pages' => $pages->map(fn (FacebookPage $p) => [
                'id' => $p->id,
                'page_id' => $p->page_id,
                'name' => $p->name,
                'status' => $p->status,
                'is_subscribed' => $p->is_subscribed,
                'last_error' => $p->last_error,
                'last_lead_at' => $p->last_lead_at?->toIso8601String(),
                'forms' => $p->forms->map(fn (FacebookLeadForm $f) => [
                    'id' => $f->id,
                    'form_id' => $f->form_id,
                    'name' => $f->name,
                    'fb_status' => $f->fb_status,
                    'is_enabled' => $f->is_enabled,
                    'assigned_user' => $f->assignee ? ['id' => $f->assignee->ulid, 'name' => $f->assignee->name] : null,
                    'leads_count' => $f->leads_count,
                    'duplicates_count' => $f->duplicates_count,
                    'last_lead_at' => $f->last_lead_at?->toIso8601String(),
                    'last_synced_at' => $f->last_synced_at?->toIso8601String(),
                ])->values(),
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
