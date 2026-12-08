<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Platform के सारे customer users (super admins इस list में नहीं)।
 *
 *  GET   /admin/users                 search + status filter
 *  PATCH /admin/users/{ulid}/status   enable / disable (reason ज़रूरी)
 *
 * Disable करते ही: login बंद (LoginController), हर tenant route पर logout (SetCurrentTenant),
 * और उसके remember-me / बाकी sessions भी बेकार (remember_token बदलता है)।
 */
class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $users = User::query()
            ->where('is_super_admin', false)
            ->when($validated['search'] ?? null, function ($query, string $search) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->latest('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $memberships = TenantUser::query()
            ->whereIn('user_id', $users->getCollection()->modelKeys())
            ->with(['tenant:id,ulid,name,status', 'role:id,name'])
            ->get()
            ->groupBy('user_id');

        $users->through(fn (User $user) => [
            'id' => $user->ulid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => $user->status->value,
            'email_verified' => $user->email_verified_at !== null,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            'businesses' => ($memberships[$user->id] ?? collect())
                ->filter(fn (TenantUser $m) => $m->tenant !== null)
                ->map(fn (TenantUser $m) => [
                    'id' => $m->tenant->ulid,
                    'name' => $m->tenant->name,
                    'status' => $m->tenant->status->value,
                    'role' => $m->role->name,
                ])->values(),
        ]);

        return response()->json($users);
    }

    public function updateStatus(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        // Super admins यहाँ से manage नहीं होते (न खुद को, न दूसरे admin को lock कर सकते)
        if ($user->is_super_admin) {
            return response()->json(['message' => 'Platform administrators cannot be changed from this screen.'], 403);
        }

        $old = $user->status->value;

        if ($old === $validated['status']) {
            return response()->json(['message' => 'The user already has this status.'], 422);
        }

        DB::transaction(function () use ($user, $validated) {
            $user->forceFill(['status' => $validated['status']])->setRememberToken(null);
            $user->save();

            // Disabled → उसके सारे API tokens भी ख़त्म
            if ($validated['status'] === UserStatus::Disabled->value) {
                $user->tokens()->delete();
            }
        });

        Audit::record($request, 'admin.user.status_changed', $user, null,
            ['status' => $old],
            ['status' => $validated['status'], 'reason' => $validated['reason']],
        );

        return response()->json([
            'message' => $validated['status'] === UserStatus::Disabled->value ? 'User disabled.' : 'User enabled.',
            'data' => ['id' => $user->ulid, 'status' => $user->status->value],
        ]);
    }
}
