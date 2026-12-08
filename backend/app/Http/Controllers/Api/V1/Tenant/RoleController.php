<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TeamInvitation;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Team\TeamService;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Roles & Permissions (Tenant Admin)।
 *
 *  GET    /team/roles          → system + इस workspace के custom roles, permission matrix   (members.view या roles.manage)
 *  POST   /team/roles          → custom role                                                (roles.manage)
 *  PUT    /team/roles/{id}     → custom role का नाम / permissions                           (roles.manage)
 *  DELETE /team/roles/{id}     → custom role (कोई member / pending invite न हो)             (roles.manage)
 *
 * System roles (Owner/Admin/Manager/Agent) सबके साझा हैं — इन्हें कोई tenant नहीं बदल सकता।
 * दूसरे workspace का custom role → 404।
 * Escalation नहीं: role में सिर्फ़ वही permissions डाल सकते हैं जो आपके पास खुद हैं;
 * और अपना ही role edit नहीं कर सकते।
 */
class RoleController extends Controller
{
    /** Matrix के columns: permission का action-हिस्सा → column */
    private const COLUMNS = ['view' => 'view', 'create' => 'create', 'update' => 'edit', 'delete' => 'delete', 'export' => 'export'];

    /** Matrix में module के नाम (बाकी Str::headline से) */
    private const LABELS = ['whatsapp' => 'WhatsApp', 'audit' => 'Audit logs', 'teams' => 'Inbox teams'];

    public function __construct(
        private readonly TeamService $team,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->permissions()->hasAny($user, 'members.view', 'roles.manage'), 403, 'You do not have permission to perform this action.');

        $tenant = $this->tenant();
        $myRoleId = $this->myRoleId($user);
        $mine = $this->permissions()->forUser($user);

        $memberCounts = TenantUser::query()->where('tenant_id', $tenant->getKey())
            ->selectRaw('role_id, count(*) as c')->groupBy('role_id')->pluck('c', 'role_id');

        $roles = Role::query()->availableTo($tenant)->with('permissions:id,name')
            ->orderByDesc('is_system')->orderBy('id')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
                'description' => $r->description,
                'is_system' => (bool) $r->is_system,
                'permissions' => $r->permissions->pluck('name')->sort()->values(),
                'members_count' => (int) ($memberCounts[$r->id] ?? 0),
                'is_mine' => $r->id === $myRoleId,
            ]);

        return response()->json([
            'data' => $roles,
            'meta' => [
                'abilities' => ['manage' => $this->permissions()->has($user, 'roles.manage')],
                'groups' => $this->matrix(),
                // UI इन्हें disabled दिखाए — server भी यही जाँचता है
                'grantable' => $mine,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorizeManage($user);
        $tenant = $this->tenant();
        $data = $this->validated($request, $tenant, null);
        $this->team->assertCanGrant($data['permissions'], $user);

        $role = DB::transaction(function () use ($tenant, $data): Role {
            $role = new Role([
                'name' => $data['name'],
                'slug' => $this->uniqueSlug($tenant, $data['name']),
                'description' => $data['description'] ?? null,
                'is_system' => false,
            ]);
            $role->tenant_id = $tenant->getKey();
            $role->save();
            $role->permissions()->sync(Permission::query()->whereIn('name', $data['permissions'])->pluck('id'));

            return $role;
        });

        Audit::record($request, 'team.role.created', $role, $tenant->getKey(), null, ['name' => $role->name, 'permissions' => $data['permissions']]);

        return response()->json(['message' => 'Role created.', 'data' => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug]], 201);
    }

    public function update(Request $request, int $role): JsonResponse
    {
        $user = $request->user();
        $this->authorizeManage($user);
        $tenant = $this->tenant();
        $model = $this->customRole($tenant, $role);

        if ($model->id === $this->myRoleId($user)) {
            abort(403, 'You cannot edit the role assigned to you.');
        }

        $data = $this->validated($request, $tenant, $model);
        $this->team->assertCanGrant($data['permissions'], $user);

        $old = ['name' => $model->name, 'permissions' => $model->permissions()->pluck('name')->sort()->values()->all()];
        DB::transaction(function () use ($model, $data): void {
            $model->fill(['name' => $data['name'], 'description' => $data['description'] ?? null])->save();
            $model->permissions()->sync(Permission::query()->whereIn('name', $data['permissions'])->pluck('id'));
        });

        Audit::record($request, 'team.role.updated', $model, $tenant->getKey(), $old, ['name' => $model->name, 'permissions' => $data['permissions']]);

        return response()->json(['message' => 'Role updated.', 'data' => ['id' => $model->id, 'name' => $model->name, 'slug' => $model->slug]]);
    }

    public function destroy(Request $request, int $role): JsonResponse
    {
        $this->authorizeManage($request->user());
        $tenant = $this->tenant();
        $model = $this->customRole($tenant, $role);

        $members = TenantUser::query()->where('tenant_id', $tenant->getKey())->where('role_id', $model->id)->count();
        $invites = TeamInvitation::query()->pending()->where('role_id', $model->id)->count();
        if ($members > 0 || $invites > 0) {
            return response()->json([
                'message' => 'This role is in use by '.$members.' member(s) and '.$invites.' pending invitation(s). Move them to another role first.',
            ], 422);
        }

        // Accepted (पुराने) invites भी इस role को point करते हैं — वो history है, हटाओ ताकि FK न अटके
        TeamInvitation::query()->where('role_id', $model->id)->delete();
        $model->delete();
        Audit::record($request, 'team.role.deleted', $model, $tenant->getKey(), ['name' => $model->name]);

        return response()->json(['message' => 'Role deleted.']);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** Scoped services हर बार container से — constructor में रखने पर लंबे चलने वाले worker में पुराना tenant/cache रह जाता */
    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return app(CurrentTenant::class)->get();
    }

    private function authorizeManage(User $user): void
    {
        abort_unless($this->permissions()->has($user, 'roles.manage'), 403, 'You do not have permission to manage roles.');
    }

    /** सिर्फ़ इसी workspace का custom role; system role → 403, दूसरे tenant का → 404 */
    private function customRole(Tenant $tenant, int $id): Role
    {
        $role = Role::query()->availableTo($tenant)->whereKey($id)->first();
        abort_if($role === null, 404, 'Role not found.');
        abort_if($role->is_system || $role->tenant_id === null, 403, 'System roles cannot be changed.');

        return $role;
    }

    private function myRoleId(User $user): ?int
    {
        return TenantUser::query()->where('tenant_id', $this->tenant()->getKey())
            ->where('user_id', $user->getKey())->value('role_id');
    }

    /** @return array{name: string, description?: ?string, permissions: list<string>} */
    private function validated(Request $request, Tenant $tenant, ?Role $role): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'min:2', 'max:50',
                Rule::unique('roles', 'name')->where(fn ($q) => $q->where('tenant_id', $tenant->getKey()))->ignore($role?->id),
                // System role के नाम ("Admin") से टकराव नहीं — dropdown में दो "Admin" भ्रम करते
                Rule::notIn(Role::query()->system()->pluck('name')->all()),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', 'distinct', Rule::exists('permissions', 'name')],
        ], [
            'name.unique' => 'A role with this name already exists.',
            'name.not_in' => 'This name is reserved for a built-in role.',
            'permissions.required' => 'Select at least one permission.',
        ]);

        $data['permissions'] = array_values(array_unique($data['permissions']));

        return $data;
    }

    private function uniqueSlug(Tenant $tenant, string $name): string
    {
        $base = Str::slug($name) ?: 'role';
        $reserved = [Role::OWNER, Role::ADMIN, Role::MANAGER, Role::AGENT];
        $slug = in_array($base, $reserved, true) ? $base.'-custom' : $base;

        $i = 2;
        $candidate = $slug;
        while (Role::query()->where('tenant_id', $tenant->getKey())->where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.$i++;
        }

        return $candidate;
    }

    /**
     * Permission matrix: हर module की एक row — View / Create / Edit / Delete / Export columns,
     * बाकी permissions (assign, import, view_all, manage…) "more" में।
     *
     * @return list<array{group: string, label: string, columns: array<string, ?array{name: string, description: ?string}>, more: list<array{name: string, description: ?string}>}>
     */
    private function matrix(): array
    {
        return Permission::query()->orderBy('id')->get(['name', 'group', 'description'])
            ->groupBy('group')
            ->map(function ($perms, string $group) {
                $columns = array_fill_keys(array_values(self::COLUMNS), null);
                $more = [];
                foreach ($perms as $p) {
                    $action = Str::after($p->name, '.');
                    $entry = ['name' => $p->name, 'description' => $p->description];
                    if (isset(self::COLUMNS[$action])) {
                        $columns[self::COLUMNS[$action]] = $entry;
                    } else {
                        $more[] = $entry;
                    }
                }

                return [
                    'group' => $group,
                    'label' => self::LABELS[$group] ?? Str::headline($group),
                    'columns' => $columns,
                    'more' => $more,
                ];
            })->values()->all();
    }
}
