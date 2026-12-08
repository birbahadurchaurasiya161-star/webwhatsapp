<?php

namespace App\Http\Requests\Tenant;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /tasks — search / filters / sort।
 *
 *   ?search=call&status=open|pending,in_progress|completed&priority=high,urgent
 *   &assigned_to=me|unassigned|{user ulid}&due=overdue|today|upcoming|none
 *   &lead={ulid}&contact={ulid}&sort=due_at&direction=asc&per_page=25
 *
 * due=overdue/today/upcoming सिर्फ़ open tasks (pending / in progress)। "आज" business timezone में।
 */
class TaskIndexRequest extends FormRequest
{
    public const SORTS = ['due_at', 'priority', 'created_at', 'title', 'updated_at'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $listOf = fn (array $allowed) => function (string $attribute, mixed $value, \Closure $fail) use ($allowed) {
            if (array_diff($this->list($attribute), $allowed) !== []) {
                $fail("The selected {$attribute} is invalid.");
            }
        };

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:100', $listOf([...TaskStatus::values(), 'open'])],
            'priority' => ['nullable', 'string', 'max:100', $listOf(TaskPriority::values())],
            'assigned_to' => ['nullable', 'string', 'max:40'],
            'due' => ['nullable', Rule::in(['overdue', 'today', 'upcoming', 'none'])],
            'lead' => ['nullable', 'string', 'max:40'],
            'contact' => ['nullable', 'string', 'max:40'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->input($key, '')))));
    }

    public function timezone(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} आज की शुरुआत / अंत (UTC) */
    public function today(): array
    {
        $now = CarbonImmutable::now($this->timezone());

        return [$now->startOfDay()->utc(), $now->endOfDay()->utc()];
    }

    /**
     * $withTabs=false → status / due हटाकर (tab counts के लिए बाकी filters वही)
     *
     * @return Builder<Task>
     */
    public function tasks(bool $withTabs = true): Builder
    {
        $data = $this->validated();
        $search = trim((string) ($data['search'] ?? ''));
        $statuses = collect($this->list('status'))->flatMap(fn ($s) => $s === 'open' ? TaskStatus::openValues() : [$s])->unique()->values()->all();
        $priorities = $this->list('priority');

        return Task::query()
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $q) => $q->where('title', 'like', $like)->orWhere('description', 'like', $like));
            })
            ->when($withTabs && $statuses !== [], fn (Builder $q) => $q->whereIn('status', $statuses))
            ->when($priorities !== [], fn (Builder $q) => $q->whereIn('priority', $priorities))
            ->when($data['assigned_to'] ?? null, function (Builder $q, string $who) {
                match ($who) {
                    'me' => $q->where('assigned_user_id', $this->user()->getKey()),
                    'unassigned' => $q->whereNull('assigned_user_id'),
                    default => $q->where('assigned_user_id', User::query()->where('ulid', $who)->value('id') ?? 0),
                };
            })
            // ULID → id इसी tenant में (TenantScope); दूसरे tenant का ULID → 0 → खाली list
            ->when($data['lead'] ?? null, fn (Builder $q, string $ulid) => $q->where('lead_id', Lead::query()->where('ulid', $ulid)->value('id') ?? 0))
            ->when($data['contact'] ?? null, fn (Builder $q, string $ulid) => $q->where('contact_id', Contact::query()->where('ulid', $ulid)->value('id') ?? 0))
            ->when($withTabs ? ($data['due'] ?? null) : null, fn (Builder $q, string $when) => $this->applyDue($q, $when));
    }

    /** @param  Builder<Task>  $q */
    public function applyDue(Builder $q, string $when): Builder
    {
        [$dayStart, $dayEnd] = $this->today();

        return match ($when) {
            'overdue' => $q->whereIn('status', TaskStatus::openValues())->where('due_at', '<', now()),
            'today' => $q->whereIn('status', TaskStatus::openValues())->where('due_at', '>=', now())->where('due_at', '<=', $dayEnd),
            'upcoming' => $q->whereIn('status', TaskStatus::openValues())->where('due_at', '>', $dayEnd),
            'none' => $q->whereNull('due_at'),
            default => $q,
        };
    }

    /** @return Builder<Task> */
    public function sorted(): Builder
    {
        $data = $this->validated();
        $sort = $data['sort'] ?? 'due_at';
        $direction = $data['direction'] ?? (in_array($sort, ['due_at', 'title'], true) ? 'asc' : 'desc');
        $query = $this->tasks();

        if ($sort === 'priority') {
            $query->orderByRaw("case priority when 'urgent' then 4 when 'high' then 3 when 'medium' then 2 else 1 end {$direction}")
                ->orderByRaw('due_at IS NULL')->orderBy('due_at');
        } else {
            if ($sort === 'due_at') {
                $query->orderByRaw('due_at IS NULL'); // बिना due date वाले आख़िर में
            }
            $query->orderBy($sort, $direction);
        }

        return $query->orderBy('id', $direction);
    }

    public function perPage(): int
    {
        return (int) ($this->validated()['per_page'] ?? 25);
    }
}
