# Leads Management (Step 15)

This step lets a workspace track enquiries from first contact through to customer. It covers:

- create, edit, delete and view leads
- statuses and assignment
- follow-ups with email reminders
- notes and an activity history
- converting a lead to a contact or customer
- search, filters and CSV export

Every lead is protected by `tenant_id`.

## Database changes (and why)

| Change | Why |
|---|---|
| `leads`: add `name`, `phone`, `email`, `company`, `requirement` | A lead is often an enquiry that is **not yet a contact**. The lead must hold its own details. |
| `leads.contact_id` becomes nullable, `nullOnDelete` | Lead and contact are now linked only after conversion. Deleting a contact keeps its lead history. |
| `leads.title` → `requirement` (backfilled, then dropped) | The prompt asks for a "Requirement" field. Existing titles were copied into it, so no data was lost. |
| `won_at` → `converted_at`; statuses `proposal` → `interested`, `won` → `converted` | Matches the required statuses: New, Contacted, Interested, Qualified, Converted, Lost. |
| `follow_up_at`, `reminder_at`, `reminder_sent_at` | Follow-up date plus reminder. `reminder_sent_at` stops duplicate emails and is reset when the reminder time changes. |
| `created_by` | Gives the reminder a fallback recipient and shows "Added by". |
| New `lead_notes` table (old `leads.notes` text migrated into it) | Many notes per lead, each with its author and time. Authors can edit their own notes. |
| New `lead_activities` table (append-only) | Activity history: created, updated, status, assigned, follow-up, note, converted, reminder sent, deleted. |
| `contacts.customer_since` | "Convert to customer" marks the contact as a paying customer without a separate customers table. |
| Indexes `(tenant_id, follow_up_at)`, `(tenant_id, phone)`, `(reminder_at, reminder_sent_at)` | Fast "overdue / today" filters, duplicate-phone lookup on convert, and the reminder scan. |

Both migrations have a working `down()`.

## API (all under `/api/v1`, `tenant` middleware)

| Method | Path | Permission |
|---|---|---|
| GET | `/leads` | `leads.view`. Accepts `search`, `status` (comma list), `assigned_to` (`me` / `unassigned` / user id), `source`, `follow_up` (`overdue` / `today` / `upcoming` / `none`), `created_from`, `created_to`, `sort`, `direction`, `per_page`. `meta` includes `abilities`, `status_counts` and `follow_ups`. |
| POST | `/leads` | `leads.create`. Without `leads.assign` the lead is assigned to the creator. |
| GET | `/leads/{id}` | `leads.view` |
| PATCH | `/leads/{id}` | `leads.update` |
| DELETE | `/leads/{id}` | `leads.delete` (soft delete) |
| POST | `/leads/{id}/assign` | `leads.update`. Assigning to others needs `leads.assign`; you can assign or unassign yourself without it. |
| POST | `/leads/{id}/convert` `{as: contact\|customer}` | `leads.update`. Reuses the linked contact or a contact with the same phone, so no duplicates are created. |
| GET | `/leads/{id}/activities` | `leads.view` |
| GET/POST | `/leads/{id}/notes` | view / `leads.update` |
| PATCH/DELETE | `/leads/{id}/notes/{note}` | Edit: author only. Delete: author or `leads.delete`. |
| GET | `/leads/export` | `leads.export` (throttled to 10 per minute). The CSV follows the current filters. |
| GET | `/lead-sources` | `leads.view` |

Permission changes: `leads.assign` and `leads.export` are new. Manager gets both, Owner and Admin get all permissions, and Agent gets neither.

## Reminders

- `php artisan leads:send-reminders` runs every minute (`routes/console.php`) and emails the assignee, or the creator if the lead is unassigned.
- It skips closed leads and inactive members, and sends once per reminder time.
- On a local machine with Laragon, keep the scheduler running:
  ```
  php artisan schedule:work
  ```
  Emails go to Mailpit on `127.0.0.1:1025`. Production email is never faked.
- On a server, add the usual cron entry: `* * * * * php artisan schedule:run`.

## Tenant isolation

- `TenantScope` hides other workspaces' leads, notes and activities. `LeadPolicy` returns 404 for a lead in another workspace.
- Assignees must be **active members of the same workspace** (`ActiveTenantMember`). Sources and contacts are validated with `TenantRule`.
- Export binds the tenant before streaming (`CurrentTenant::runAs` plus an explicit `tenant_id` where-clause).
- The reminder command runs each lead inside its own tenant context.

## Deploying this step

```
php artisan migrate
php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=RoleSeeder
```

## Tests

- `tests/Feature/Leads/LeadManagementTest.php`: CRUD, validation, statuses, assignment rules, notes, conversion, isolation.
- `tests/Feature/Leads/LeadListExportReminderTest.php`: search, filters, counts, sorting, export, reminders and mail.

Run the full suite:

```
php artisan test
```
