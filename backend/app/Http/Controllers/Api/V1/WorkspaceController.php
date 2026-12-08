<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthSession;
use App\Http\Resources\TenantResource;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 *  - GET  /api/v1/workspace                    → current workspace + उसके members  (middleware: tenant)
 *  - GET  /api/v1/workspaces                   → user के सारे workspaces
 *  - POST /api/v1/workspaces/{tenant}/switch   → दूसरे workspace पर जाना (सिर्फ़ अपने)
 */
class WorkspaceController extends Controller
{
    public function show(Request $request, CurrentTenant $current): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Tenant $tenant */
        $tenant = $current->get();

        // सिर्फ़ इसी tenant की memberships — दूसरे tenant का कोई member कभी नहीं दिखता
        $members = TenantUser::query()
            ->where('tenant_id', $tenant->getKey())
            ->with(['user:id,ulid,name,email', 'role:id,slug,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (TenantUser $m) => [
                'id' => $m->user->ulid,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'role' => $m->role->slug,
                'status' => $m->status->value,
            ]);

        return response()->json([
            ...AuthSession::make($user, $tenant),
            'members' => $members,
        ]);
    }

    public function index(Request $request, TenantResolver $resolver): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $current = $resolver->resolve($user);

        $workspaces = $resolver->accessibleTenants($user)->orderBy('name')->get()
            ->map(fn (Tenant $tenant) => [
                ...(new TenantResource($tenant))->resolve($request),
                'role' => $user->roleIn($tenant)?->slug,
                'current' => $tenant->is($current),
            ]);

        return response()->json(['data' => $workspaces]);
    }

    public function switch(Request $request, string $tenant, TenantResolver $resolver): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // दूसरे tenant का ULID डालकर कोशिश → 404 (यह भी नहीं बताते कि वो tenant मौजूद है)
        $target = $resolver->accessibleTenants($user)->where('ulid', $tenant)->first();

        if (! $target || ! $resolver->switchTo($user, $target)) {
            return response()->json(['message' => 'Workspace not found.'], 404);
        }

        return response()->json([
            'message' => "Switched to {$target->name}.",
            ...AuthSession::make($user, $target),
        ]);
    }
}
