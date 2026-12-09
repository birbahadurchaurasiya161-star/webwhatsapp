<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\TenantUserStatus;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Role;
use App\Models\TeamInvitation;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Team\TeamService;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Team Management (Tenant Admin) — सिर्फ़ current workspace के members।
 *
 *  GET    /team                               → members + pending invites + roles + abilities   (members.view)
 *  PATCH  /team/members/{user}                → role बदलना / active ↔ suspended                (members.update)
 *  DELETE /team/members/{user}                → workspace से हटाना                              (members.remove)
 *  POST   /team/invitations                   → employee को invite (queued email)               (members.invite)
 *  POST   /team/invitations/{invitation}/resend                                                 (members.invite)
 *  DELETE /team/invitations/{invitation}      → invite रद्द                                     (members.invite)
 *
 * {user} = user ULID — पर membership हमेशा current tenant में ढूँढी जाती है (दूसरे tenant का → 404)।
 * हर बदलाव audit log में (tenant_id के साथ)।
 */
class TeamController extends Controller
{
    public function __construct(
        private readonly TeamService $team,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission($request->user(), 'members.view');
        $tenant = $this->tenant();
        $user = $request->user();

        $members = TenantUser::query()
            ->where('tenant_id', $tenant->getKey())
            ->with(['user:id,ulid,name,email,last_login_at', 'role:id,name,slug,is_system', 'inviter:id,name'])
            ->orderBy('id')
            ->get();

        // हर member के assigned records (एक-एक query नहीं — grouped count)
        $leadCounts = Lead::query()->toBase()->selectRaw('assigned_user_id, count(*) as c')
            ->whereNotNull('assigned_user_id')->groupBy('assigned_user_id')->pluck('c', 'assigned_user_id');
        $contactCounts = Contact::query()->toBase()->selectRaw('owner_user_id, count(*) as c')
            ->whereNotNull('owner_user_id')->groupBy('owner_user_id')->pluck('c', 'owner_user_id');

        $canInvite = $this->permissions()->has($user, 'members.invite');
        $invitations = $canInvite
            ? TeamInvitation::query()->pending()->with(['role:id,name,slug', 'inviter:id,name'])->latest()->get()
            : collect();

        $limit = app(Entitlements::class)->limit($tenant, 'max_users');
        $used = $members->where('status', TenantUserStatus::Active)->count()
            + $invitations->filter(fn (TeamInvitation $i) => ! $i->isExpired())->count();

        return response()->json([
            'data' => [
                'members' => $members->map(fn (TenantUser $m) => [
                    'id' => $m->user->ulid,
                    'name' => $m->user->name,
                    'email' => $m->user->email,
                    'role' => ['id' => $m->role->id, 'name' => $m->role->name, 'slug' => $m->role->slug],
                    'status' => $m->status->value,
                    'is_owner' => $m->role->slug === Role::OWNER,
                    'is_me' => $m->user_id === $user->getKey(),
                    'joined_at' => $m->joined_at?->toIso8601String(),
                    'last_login_at' => $m->user->last_login_at?->toIso8601String(),
                    'invited_by' => $m->inviter?->name,
                    'leads_count' => (int) ($leadCounts[$m->user_id] ?? 0),
                    'contacts_count' => (int) ($contactCounts[$m->user_id] ?? 0),
                ])->values(),
                'invitations' => $invitations->map(fn (TeamInvitation $i) => $this->invitationJson($i))->values(),
            ],
            'meta' => [
                'abilities' => [
                    'invite' => $canInvite,
                    'update' => $this->permissions()->has($user, 'members.update'),
                    'remove' => $this->permissions()->has($user, 'members.remove'),
                    'manage_roles' => $this->permissions()->has($user, 'roles.manage'),
                ],
                'seats' => ['used' => $used, 'limit' => $limit],
                // Dropdown: सिर्फ़ वो roles जो यह user दे सकता है (owner कभी नहीं)
                'assignable_roles' => $this->assignableRoles($tenant, $user),
            ],
        ]);
    }

    public function invite(Request $request): JsonResponse
    {
        $this->authorizePermission($request->user(), 'members.invite');

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:191'],
            'name' => ['nullable', 'string', 'max:100'],
            'role_id' => ['required', 'integer'],
        ]);

        $invitation = $this->team->invite($this->tenant(), $data, $request->user());
        Audit::record($request, 'team.member.invited', $invitation, $this->tenant()->getKey(), null, [
            'email' => $invitation->email, 'role' => $invitation->role?->slug,
        ]);

        return response()->json([
            'message' => "Invitation sent to {$invitation->email}.",
            'data' => $this->invitationJson($invitation->load(['role', 'inviter'])),
        ], 201);
    }

    public function resend(Request $request, TeamInvitation $invitation): JsonResponse
    {
        $this->authorizePermission($request->user(), 'members.invite');

        $this->team->resend($this->tenant(), $invitation, $request->user());
        Audit::record($request, 'team.member.invite_resent', $invitation, $this->tenant()->getKey());

        return response()->json([
            'message' => "Invitation resent to {$invitation->email}.",
            'data' => $this->invitationJson($invitation->load(['role', 'inviter'])),
        ]);
    }

    public function cancel(Request $request, TeamInvitation $invitation): JsonResponse
    {
        $this->authorizePermission($request->user(), 'members.invite');

        if (! $invitation->isPending()) {
            return response()->json(['message' => 'This invitation has already been accepted.'], 422);
        }
        $invitation->delete();
        Audit::record($request, 'team.member.invite_cancelled', $invitation, $this->tenant()->getKey(), ['email' => $invitation->email]);

        return response()->json(['message' => 'Invitation cancelled.']);
    }

    public function update(Request $request, string $user): JsonResponse
    {
        $actor = $request->user();
        $member = $this->membership($user);

        $data = $request->validate([
            'role_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', Rule::in([TenantUserStatus::Active->value, TenantUserStatus::Suspended->value])],
        ]);
        if ($data === []) {
            return response()->json(['message' => 'Nothing to update.'], 422);
        }
        $this->authorizePermission($actor, 'members.update');

        $old = ['role' => $member->role->slug, 'status' => $member->status->value];
        $member = $this->team->updateMember($this->tenant(), $member, $data, $actor);
        $member->load('role');
        Audit::record($request, 'team.member.updated', $member, $this->tenant()->getKey(), $old, [
            'role' => $member->role->slug, 'status' => $member->status->value,
        ]);

        $message = match (true) {
            isset($data['status']) && $member->status === TenantUserStatus::Suspended => 'Member deactivated. They can no longer access this workspace.',
            isset($data['status']) && $old['status'] !== $member->status->value => 'Member activated.',
            default => 'Member updated.',
        };

        return response()->json([
            'message' => $message,
            'data' => [
                'id' => $user,
                'role' => ['id' => $member->role->id, 'name' => $member->role->name, 'slug' => $member->role->slug],
                'status' => $member->status->value,
            ],
        ]);
    }

    public function destroy(Request $request, string $user): JsonResponse
    {
        $member = $this->membership($user);
        $this->authorizePermission($request->user(), 'members.remove');

        $email = $member->user->email;
        $this->team->removeMember($this->tenant(), $member, $request->user());
        Audit::record($request, 'team.member.removed', $member, $this->tenant()->getKey(), ['email' => $email, 'role' => $member->role->slug]);

        return response()->json(['message' => 'Member removed from the workspace.']);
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

    /** Current tenant की membership — नहीं तो 404 (दूसरे workspace के user का पता भी नहीं चलता) */
    private function membership(string $userUlid): TenantUser
    {
        return TenantUser::query()
            ->where('tenant_id', $this->tenant()->getKey())
            ->whereHas('user', fn ($q) => $q->where('ulid', $userUlid))
            ->with(['user', 'role'])
            ->firstOr(fn () => abort(404, 'Member not found.'));
    }

    private function authorizePermission(User $user, string $permission): void
    {
        abort_unless($this->permissions()->has($user, $permission), 403, 'You do not have permission to perform this action.');
    }

    /** @return list<array{id: int, name: string, slug: string, is_system: bool}> */
    private function assignableRoles(Tenant $tenant, User $user): array
    {
        $mine = $this->permissions()->forUser($user);

        return Role::query()->availableTo($tenant)->where('slug', '!=', Role::OWNER)
            ->with('permissions:id,name')->orderByDesc('is_system')->orderBy('id')->get()
            ->filter(fn (Role $r) => array_diff($r->permissions->pluck('name')->all(), $mine) === [])
            ->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug, 'is_system' => $r->is_system])
            ->values()->all();
    }

    /** @return array<string, mixed> */
    private function invitationJson(TeamInvitation $i): array
    {
        return [
            'id' => $i->ulid,
            'email' => $i->email,
            'name' => $i->name,
            'role' => $i->role ? ['id' => $i->role->id, 'name' => $i->role->name, 'slug' => $i->role->slug] : null,
            'invited_by' => $i->inviter?->name,
            'expires_at' => $i->expires_at->toIso8601String(),
            'is_expired' => $i->isExpired(),
            'sent_at' => ($i->last_sent_at ?? $i->created_at)?->toIso8601String(),
        ];
    }
}
