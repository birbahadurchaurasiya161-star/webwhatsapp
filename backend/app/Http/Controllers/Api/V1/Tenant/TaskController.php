<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\TaskIndexRequest;
use App\Http\Requests\Tenant\TaskRequest;
use App\Http\Resources\Tenant\TaskResource;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskService;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/tasks — सिर्फ़ current tenant के tasks।
 *
 * Isolation: 'tenant' middleware → TenantScope → TaskPolicy (record + permission) → TaskRequest
 * (lead / contact / assignee इसी tenant के)। हर बदलाव TaskService से (lead timeline + queued emails)।
 */
class TaskController extends Controller
{
    private const RELATIONS = ['lead', 'contact', 'assignedUser', 'creator', 'completer'];

    public function __construct(private readonly TaskService $tasks) {}

    public function index(TaskIndexRequest $request, TenantPermissions $permissions): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Task::class);

        $user = $request->user();
        $tasks = $request->sorted()->with(self::RELATIONS)->paginate($request->perPage())->withQueryString();

        // Tabs की गिनती — बाकी filters (search, assignee, priority, link) वही, status / due हटाकर
        $base = fn () => $request->tasks(withTabs: false);
        $counts = [
            'open' => $base()->whereIn('status', TaskStatus::openValues())->count(),
            'overdue' => $request->applyDue($base(), 'overdue')->count(),
            'today' => $request->applyDue($base(), 'today')->count(),
            'upcoming' => $request->applyDue($base(), 'upcoming')->count(),
            'completed' => $base()->where('status', TaskStatus::Completed->value)->count(),
            'all' => $base()->count(),
        ];

        return TaskResource::collection($tasks)->additional(['meta' => [
            'abilities' => collect(['create', 'update', 'delete', 'assign'])
                ->mapWithKeys(fn (string $a) => [$a => $permissions->has($user, "tasks.{$a}")]),
            'counts' => $counts,
        ]]);
    }

    public function store(TaskRequest $request): JsonResponse
    {
        Gate::authorize('create', Task::class);

        $data = $this->attributes($request, null);
        // Assign permission नहीं → बनाने वाले को ही assign
        if (! array_key_exists('assigned_user_id', $data) && Gate::denies('assign', Task::class)) {
            $data['assigned_user_id'] = $request->user()->getKey();
        }

        $task = $this->tasks->create($data, $request->user());

        return (new TaskResource($task->refresh()->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function show(Task $task): TaskResource
    {
        Gate::authorize('view', $task);

        return new TaskResource($task->load(self::RELATIONS));
    }

    public function update(TaskRequest $request, Task $task): TaskResource
    {
        Gate::authorize('update', $task);

        $task = $this->tasks->update($task, $this->attributes($request, $task), $request->user());

        return new TaskResource($task->refresh()->load(self::RELATIONS));
    }

    public function destroy(Task $task): JsonResponse
    {
        Gate::authorize('delete', $task);

        $this->tasks->delete($task);

        return response()->json(['message' => 'Task deleted.']);
    }

    /** @return array<string, mixed> */
    private function attributes(TaskRequest $request, ?Task $task): array
    {
        $data = $request->validated();

        // "2026-06-16T11:00:00+05:30" → UTC Carbon (string सीधे देने पर Eloquent offset छोड़ देता है)
        foreach (['due_at', 'reminder_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $data[$field] ? Carbon::parse($data[$field])->utc() : null;
            }
        }

        // Lead और contact में से एक ही link: एक दिया तो दूसरा हट जाता है
        if (array_key_exists('lead_id', $data)) {
            $data['lead_id'] = $data['lead_id'] ? Lead::query()->where('ulid', $data['lead_id'])->firstOrFail()->getKey() : null;
            if ($data['lead_id']) {
                $data['contact_id'] = null;
            }
        }
        if (array_key_exists('contact_id', $data) && is_string($data['contact_id'])) {
            $data['contact_id'] = Contact::query()->where('ulid', $data['contact_id'])->firstOrFail()->getKey();
            $data['lead_id'] = null;
        }

        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id']
                ? User::query()->where('ulid', $data['assigned_user_id'])->value('id')
                : null;
            $this->authorizeAssignment($request->user(), $task, $data['assigned_user_id']);
        }

        return $data;
    }

    /** खुद को assign करना / अपना task छोड़ना हर किसी को; बाकी के लिए tasks.assign */
    private function authorizeAssignment(User $user, ?Task $task, ?int $assigneeId): void
    {
        $current = $task?->assigned_user_id;
        if ($assigneeId === $current) {
            return;
        }
        $selfOnly = ($assigneeId === null || $assigneeId === $user->getKey())
            && ($current === null || $current === $user->getKey());

        if (! $selfOnly) {
            Gate::authorize('assign', $task ?? Task::class);
        }
    }
}
