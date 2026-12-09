<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebsiteForm;
use App\Rules\ActiveTenantMember;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Website lead forms — देखना: reports.view / lead_sources.manage; बनाना / बदलना: lead_sources.manage।
 *
 *  GET    /website-forms
 *  POST   /website-forms                {name, allowed_domains?, assigned_user_id?, redirect_url?}
 *  PATCH  /website-forms/{form}
 *  POST   /website-forms/{form}/rotate-key   → पुराना key बंद (copy हुआ code बदलना होगा)
 *  DELETE /website-forms/{form}
 */
class WebsiteFormController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(app(TenantPermissions::class)->hasAny($request->user(), 'reports.view', 'lead_sources.manage', 'integrations.manage'), 403);

        return response()->json(['data' => WebsiteForm::query()->with('assignee:id,ulid,name')->latest('id')->get()->map(fn ($f) => $this->resource($f))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $form = WebsiteForm::query()->create([...$this->validated($request), 'created_by' => $request->user()->getKey()]);

        return response()->json(['message' => 'Website form created. Copy the code into your website.', 'data' => $this->resource($form->load('assignee:id,ulid,name'))], 201);
    }

    public function update(Request $request, WebsiteForm $form): JsonResponse
    {
        $this->authorizeManage($request->user());
        $form->fill($this->validated($request, partial: true))->save();

        return response()->json(['message' => 'Website form updated.', 'data' => $this->resource($form->load('assignee:id,ulid,name'))]);
    }

    public function rotateKey(Request $request, WebsiteForm $form): JsonResponse
    {
        $this->authorizeManage($request->user());
        $form->forceFill(['public_key' => 'wf_'.Str::lower(Str::random(32))])->save();

        return response()->json(['message' => 'New form key created. Update the code on your website — the old one has stopped working.', 'data' => $this->resource($form->load('assignee:id,ulid,name'))]);
    }

    public function destroy(Request $request, WebsiteForm $form): JsonResponse
    {
        $this->authorizeManage($request->user());
        $form->delete();

        return response()->json(['message' => 'Website form deleted. Leads it collected are kept.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $data = $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:150'],
            'allowed_domains' => ['sometimes', 'nullable', 'array', 'max:20'],
            'allowed_domains.*' => ['string', 'max:191', 'regex:/^(\*\.)?([a-z0-9-]+\.)+[a-z]{2,}$|^localhost$/i'],
            'assigned_user_id' => ['sometimes', 'nullable', 'string', new ActiveTenantMember],
            'redirect_url' => ['sometimes', 'nullable', 'string', 'max:2000', 'url:http,https'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'allowed_domains.*.regex' => 'Enter domains like example.com (without https://).',
        ]);

        if (array_key_exists('allowed_domains', $data)) {
            $data['allowed_domains'] = collect($data['allowed_domains'] ?? [])->map(fn ($d) => Str::lower(ltrim($d, '*.')))->unique()->values()->all() ?: null;
        }
        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id'] ? User::query()->where('ulid', $data['assigned_user_id'])->value('id') : null;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function resource(WebsiteForm $f): array
    {
        return [
            'id' => $f->ulid,
            'name' => $f->name,
            'public_key' => $f->public_key,
            'submit_url' => $f->submitUrl(),
            'embed_url' => $f->submitUrl().'/embed.js',
            'allowed_domains' => $f->allowed_domains ?? [],
            'assigned_user' => $f->assignee ? ['id' => $f->assignee->ulid, 'name' => $f->assignee->name] : null,
            'redirect_url' => $f->redirect_url,
            'is_active' => $f->is_active,
            'submissions_count' => $f->submissions_count,
            'last_submission_at' => $f->last_submission_at?->toIso8601String(),
            'created_at' => $f->created_at?->toIso8601String(),
        ];
    }

    private function authorizeManage(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->has($user, 'lead_sources.manage'), 403, 'You do not have permission to manage website forms.');
    }
}
