# Team Management, Roles & Permissions (Step 18)

Tenant Admins invite employees, give each person a role (built-in or custom), switch access on or off, and decide who sees which leads and contacts. The Super Admin panel (`/admin`, `super.admin` middleware) stays completely separate — a workspace admin can never reach it, and nothing below is reachable from it.

## Architecture

```
React  /team (Members · Roles & permissions)      /invite/:token (public)
   │  /api/v1/team/*  (auth:sanctum → verified → tenant → permission check)
   ▼
TeamController / RoleController ──► TeamService (owner/self/escalation guards, seat limit)
   │                                   │
   │                                   ├─ team_invitations (token hash) ──► TeamInvitationNotification ─► Queue ─► Email
   │                                   └─ tenant_users (role_id, status) ◄── InvitationController (accept)
   ▼
Audit log (tenant_id) — team.member.invited / updated / removed / joined, team.role.created / updated / deleted
```

## Database

**New table `team_invitations`.** This is a schema change, so here is why it was needed. `tenant_users` requires a `user_id`. Inviting someone who has no account would mean creating a "ghost" user with no password, which would break login and password reset and leave stray accounts behind when an email address is mistyped. A membership is created only after the invite is accepted.

| Column | Notes |
|---|---|
| `ulid`, `tenant_id` | Public id. The tenant always comes from the current workspace. |
| `email`, `name` | Email is stored lowercased. |
| `role_id` | `restrictOnDelete`. A role with pending invites cannot be deleted. |
| `token_hash` | SHA-256 of a 64-character random token. The plain token exists only in the email link. |
| `invited_by`, `accepted_by` | Users, `nullOnDelete`. |
| `expires_at` | Seven days. **Resend** issues a new token and expiry, and the old link stops working. |
| `accepted_at`, `last_sent_at` | Resend is limited to once per minute. |

There is no other schema change. `contacts.owner_user_id` and `leads.assigned_user_id` already existed.

## Roles & permissions

- **Built-in roles** (`tenant_id = NULL`, shared by every workspace): Owner, Admin, Manager and Agent. Workspaces cannot edit them, but they can **copy** one as a starting point.
- **Custom roles** (`tenant_id` = workspace) are any mix of permissions. The slug is unique per workspace, and the names of built-in roles are reserved.
- **Permission matrix.** Each module has the columns **View / Create / Edit / Delete / Export**, which map to `*.view`, `*.create`, `*.update`, `*.delete` and `*.export`. Every other permission (assign, import, view_all, manage…) appears under "More".
- **New permissions (45 in total):**

| Permission | Meaning | Roles that have it |
|---|---|---|
| `contacts.view_all` | See every contact. Without it, a user sees only contacts they **own**. | Owner, Admin, Manager |
| `contacts.assign` | Make another member the owner of a contact. | Owner, Admin, Manager |
| `leads.view_all` | See every lead. Without it, a user sees only leads **assigned to them or created by them**. | Owner, Admin, Manager |

The Agent role does not have `*.view_all`, so **agents see only their own data**.

## Security rules (enforced on the server)

1. **Tenant isolation**
   - Members, invites and roles are always looked up inside the current workspace.
   - A user ULID, invite or custom role that belongs to another business returns **404**.
   - A role ID from another business returns **422**.
2. **Owner protection.** No one can change, deactivate or remove the Owner membership. The Owner role is never offered or accepted.
3. **No self-changes.** Users cannot change their own role or status, or remove themselves. Nobody can lock themselves out or promote themselves.
4. **No privilege escalation.**
   - You can only assign a role, or build a custom role, whose permissions you already have. For example, a Manager cannot make someone an Admin, and an Admin cannot grant `billing.manage`.
   - You cannot edit the role you are assigned to.
5. **Deactivating** sets `tenant_users.status = suspended`. On the next request the `tenant` middleware refuses access to that workspace (403), and the person's account and data stay intact.
6. **Removing** deletes the membership and unassigns the person's leads, contacts and open tasks. Only this workspace's records are touched.
7. **Data visibility** (`Lead::visibleTo`, `Contact::visibleTo`) applies to:
   - lists, CSV export and status counts;
   - dashboard lead widgets;
   - policies — view/edit/delete of a record you cannot see returns **404**, so its existence is not revealed.
8. **Accepting an invite**
   - **Existing account:** the person must log in with the invited email.
   - **Logged in with another email:** they must log out first.
   - **New person:** they create an account on the invite page, and the email counts as verified because the link reached that inbox.
   - The token is matched by its hash, and the route is rate-limited to 20 requests per minute per IP.
9. **Seat limit.** Active members plus unexpired pending invites must stay within the plan's `max_users`.
10. Every team and role change is written to `audit_logs` with the `tenant_id`.

## API

| Method & path | Permission |
|---|---|
| `GET /team` — members, pending invites, assignable roles, seats, abilities | `members.view` |
| `POST /team/invitations` `{email, name?, role_id}` | `members.invite` |
| `POST /team/invitations/{id}/resend` · `DELETE /team/invitations/{id}` | `members.invite` |
| `PATCH /team/members/{userUlid}` `{role_id?, status?: active\|suspended}` | `members.update` |
| `DELETE /team/members/{userUlid}` | `members.remove` |
| `GET /team/roles` — roles, matrix `groups`, `grantable` | `members.view` or `roles.manage` |
| `POST /team/roles` · `PUT /team/roles/{id}` · `DELETE /team/roles/{id}` `{name, description?, permissions[]}` | `roles.manage` |
| `GET /invitations/{token}` · `POST /invitations/{token}/accept` `{name, password, password_confirmation}` | public (throttled) |
| `GET /contacts?owner=me\|none\|{userUlid}` · `owner_id` on contact create/update | `contacts.view` / `contacts.assign` for other members |

## Frontend

- `/team`
  - **Members:** role dropdown, Activate/Deactivate, Remove (with a warning about unassigning), and pending invites with Resend/Cancel.
  - **Roles & permissions:** custom roles (New, Edit, Delete, Copy from built-in), and the matrix editor. Permissions you don't have are greyed out.
- `/invite/:token` — join page for three cases: new account, "log in to accept", and "wrong account, log out".
- Contacts: an **Owner** field in the add/edit form (when you have `contacts.assign`), an Owner filter (when you have `contacts.view_all`), and the owner shown in the list.

## Upgrading an existing installation

```bash
php artisan migrate
php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=RoleSeeder
php artisan queue:work   # invite emails are queued
```

## Tests

`tests/Feature/Team/TeamManagementTest.php` has 13 tests covering:

- invite hashing and queuing;
- new and existing-account accept, wrong account, expiry and resend;
- role changes and deactivation blocking access;
- owner, self and escalation guards;
- removal unassigning work in one tenant only;
- the custom-role matrix and CRUD, including another tenant's role;
- view-all visibility;
- contact assignment;
- the seat limit.

Existing tests were updated for the new rule that agents see only their own records.
