# Tasks & Follow-ups (Step 17)

Tasks and follow-ups for the team, linked to leads or customers. They have due dates, priorities and reminders. Email notifications are sent through the **Laravel queue**.

## Architecture

```
React (Tasks page · Tasks card on lead/contact · Dashboard reminders)
   │  /api/v1/tasks  (tenant middleware → TenantScope → TaskPolicy → TaskRequest)
   ▼
TaskService ──► tasks table (tenant_id) ──► lead timeline ("Task added / completed")
   │
   ├─ assigned to someone else ──► TaskAssigned ─────┐
   └─ tasks:send-reminders (every minute) ─► TaskDueReminder ─┤─► Queue (Redis) ─► queue:work ─► Email
                                                    ┘
```

## Database — new `tasks` table

| Column | Notes |
|---|---|
| `ulid`, `tenant_id` | Public id. The tenant is never taken from input. |
| `title`, `description` | |
| `lead_id` / `contact_id` | At most one link. A customer is a contact with `customer_since` set, so it does not need its own column. On hard delete the link becomes `NULL` and the task is kept. |
| `assigned_user_id`, `created_by`, `completed_by` | Foreign keys to users, `nullOnDelete`. |
| `priority` | One of `low`, `medium`, `high`, `urgent`. |
| `status` | One of `pending`, `in_progress`, `completed`, `cancelled`. |
| `due_at`, `reminder_at`, `reminder_sent_at`, `completed_at` | Stored in UTC. A reminder is re-armed when `reminder_at` changes. |
| `deleted_at` | Soft delete. |

Indexes:

- `(tenant_id, status, due_at)`: Overdue, Today and Upcoming lists.
- `(tenant_id, assigned_user_id, status)`: "my tasks" and the dashboard.
- `(reminder_at, reminder_sent_at)`: the reminder scan.

Migration: `2026_12_11_100001_create_tasks_table.php`.

## Permissions

| Permission | Owner | Admin | Manager | Agent |
|---|---|---|---|---|
| `tasks.view`, `tasks.create`, `tasks.update` | ✔ | ✔ | ✔ | ✔ |
| `tasks.delete` (any task) | ✔ | ✔ | ✔ | — (own tasks only) |
| `tasks.assign` (to others) | ✔ | ✔ | ✔ | — (self only) |

Without `tasks.assign`, a new task is assigned to its creator.

## API (`/api/v1`)

| Method | Path | Notes |
|---|---|---|
| GET | `/tasks` | See "Filters for `GET /tasks`" below. |
| POST | `/tasks` | Fields: `title*`, `description`, `priority`, `lead_id` or `contact_id` (ULID), `assigned_user_id`, `due_at`, `reminder_at` (ISO 8601). |
| GET | `/tasks/{id}` | |
| PATCH | `/tasks/{id}` | Same fields as create, plus `status`. Setting `completed` records `completed_at` and `completed_by`. |
| DELETE | `/tasks/{id}` | Soft delete. |
| GET | `/dashboard` | New `follow_ups.tasks` and `follow_ups.leads` sections: my overdue items and items due today, with counts. |

Filters for `GET /tasks`:

- `search`
- `status` (`open` or a comma-separated list)
- `priority`
- `assigned_to`: `me`, `unassigned` or a user
- `due`: `overdue`, `today`, `upcoming` or `none`
- `lead`, `contact`
- `sort`: `due_at`, `priority`, `created_at` or `title`

`meta.counts` returns `open`, `overdue`, `today`, `upcoming`, `completed` and `all`. `meta.abilities` returns the user's task permissions.

Validation:

- A reminder needs a due date, and it must be on or before the due time.
- A task cannot be linked to both a lead and a contact.
- The lead, contact and assignee must belong to the same workspace.

## Queue and notifications

- `TaskAssigned` is sent when a task is assigned to someone other than the person doing it.
- `TaskDueReminder` is sent by `tasks:send-reminders`, which runs every minute.
- `LeadFollowUpReminder` is now queued as well.
- All three implement `ShouldQueue` with `afterCommit()`. They retry 3 times with a 60-second backoff.
- **No model is serialised.** The constructor builds a text snapshot inside the tenant context. The worker never has to read tenant data, so one business's data cannot leak into another's.
- The recipient must still be an active member of the workspace. Otherwise no email is sent and the reminder is marked handled.

### Running it on Laragon

`QUEUE_CONNECTION=redis` is already set in `backend/.env`. Keep these running in two terminals:

```
php artisan schedule:work     # runs leads:send-reminders + tasks:send-reminders every minute
php artisan queue:work        # sends the queued emails (Mailpit on 127.0.0.1:1025 locally)
```

On a server, run `php artisan schedule:run` from cron every minute, and keep `php artisan queue:work --tries=3` running under Supervisor or systemd. Restart it after each deploy with `php artisan queue:restart`.

## UI

- **`/tasks`:**
  - Tabs with counts: Open, Overdue, Due today, Upcoming, Completed, All.
  - An overdue banner.
  - Search, plus filters for assignee and priority.
  - Sort by due date, priority or newest.
  - A round checkbox to complete or reopen a task.
  - Add, edit and delete.
  - `?task={id}` (the link in emails) opens that task.
- **Lead and contact detail pages:** a "Tasks" card. Tasks added from there are linked to that record automatically. The lead timeline shows "Task added" and "Task completed".
- **Dashboard:** a "Your follow-up reminders" card showing my overdue tasks and tasks due today, plus lead follow-ups.

## Tests

`tests/Feature/Tasks/TaskManagementTest.php` covers:

- CRUD
- validation
- links, including switching between a lead and a customer
- lead timeline entries
- agent assignment and delete rules
- queued assignment email and its snapshot content
- `ShouldQueue` on all notifications
- filters, tab counts and sorting
- dashboard follow-ups
- reminder command: sent once, correct tenant, inactive member
- isolation between workspaces
