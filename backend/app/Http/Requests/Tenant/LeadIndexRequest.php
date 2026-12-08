<?php

namespace App\Http\Requests\Tenant;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /leads और GET /leads/export — एक जैसे search / filters / sort।
 *
 *   ?search=asha&status=new,contacted&assigned_to=me|unassigned|{user ulid}&source=3|none
 *   &utm_source=facebook&utm_medium=cpc&utm_campaign=diwali
 *   &follow_up=overdue|today|upcoming|none&created_from=2026-11-01&created_to=2026-11-30
 *   &sort=follow_up_at&direction=asc&per_page=25
 *
 * "आज" / dates business के timezone में। Sort सिर्फ़ allow-list वाले columns।
 */
class LeadIndexRequest extends FormRequest
{
    public const SORTS = ['created_at', 'name', 'follow_up_at', 'value', 'status', 'updated_at'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail) {
                if (array_diff($this->statuses(), LeadStatus::values()) !== []) {
                    $fail('The selected status is invalid.');
                }
            }],
            'assigned_to' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'regex:/^(none|\d+)$/'],
            'utm_source' => ['nullable', 'string', 'max:150'],
            'utm_medium' => ['nullable', 'string', 'max:150'],
            'utm_campaign' => ['nullable', 'string', 'max:150'],
            'follow_up' => ['nullable', Rule::in(['overdue', 'today', 'upcoming', 'none'])],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:created_from'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /** @return list<string> */
    public function statuses(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->input('status', '')))));
    }

    public function timezone(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
    }

    /**
     * सारे filters; $withStatus=false → status tabs के counts के लिए (बाकी filters वही)
     *
     * @return Builder<Lead>
     */
    public function leads(bool $withStatus = true): Builder
    {
        $data = $this->validated();
        $tz = $this->timezone();
        $search = trim((string) ($data['search'] ?? ''));
        $statuses = $this->statuses();

        return Lead::query()
            ->visibleTo($this->user())   // leads.view_all नहीं → सिर्फ़ अपनी leads
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $phone = preg_replace('/[\s\-().]/', '', $search);
                $q->where(fn (Builder $q) => $q
                    ->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->orWhere('requirement', 'like', $like)
                    ->orWhere('utm_campaign', 'like', $like)
                    ->when($phone !== '', fn (Builder $q) => $q->orWhere('phone', 'like', '%'.addcslashes($phone, '%_\\').'%')));
            })
            ->when($withStatus && $statuses !== [], fn (Builder $q) => $q->whereIn('status', $statuses))
            ->when($data['assigned_to'] ?? null, function (Builder $q, string $who) {
                match ($who) {
                    'me' => $q->where('assigned_user_id', $this->user()->getKey()),
                    'unassigned' => $q->whereNull('assigned_user_id'),
                    // ULID → id; दूसरे tenant का user हो तो भी इस tenant की कोई lead उससे assigned नहीं → खाली
                    default => $q->where('assigned_user_id', User::query()->where('ulid', $who)->value('id') ?? 0),
                };
            })
            ->when($data['source'] ?? null, fn (Builder $q, string $source) => $source === 'none'
                ? $q->whereNull('lead_source_id')
                : $q->where('lead_source_id', (int) $source))
            ->when($data['utm_source'] ?? null, fn (Builder $q, string $v) => $q->where('utm_source', mb_strtolower(trim($v))))
            ->when($data['utm_medium'] ?? null, fn (Builder $q, string $v) => $q->where('utm_medium', mb_strtolower(trim($v))))
            ->when($data['utm_campaign'] ?? null, fn (Builder $q, string $v) => $q->where('utm_campaign', mb_strtolower(trim($v))))
            ->when($data['follow_up'] ?? null, function (Builder $q, string $when) use ($tz) {
                $now = CarbonImmutable::now($tz);
                [$dayStart, $dayEnd] = [$now->startOfDay()->utc(), $now->endOfDay()->utc()];
                match ($when) {
                    'overdue' => $q->whereIn('status', LeadStatus::openValues())->where('follow_up_at', '<', now()),
                    'today' => $q->whereBetween('follow_up_at', [$dayStart, $dayEnd]),
                    'upcoming' => $q->where('follow_up_at', '>', $dayEnd),
                    'none' => $q->whereNull('follow_up_at'),
                };
            })
            ->when($data['created_from'] ?? null, fn (Builder $q, string $d) => $q->where(
                'created_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->startOfDay()->utc()))
            ->when($data['created_to'] ?? null, fn (Builder $q, string $d) => $q->where(
                'created_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->endOfDay()->utc()));
    }

    /** @return Builder<Lead> */
    public function sorted(): Builder
    {
        $data = $this->validated();
        $sort = $data['sort'] ?? 'created_at';
        $direction = $data['direction'] ?? (in_array($sort, ['name', 'follow_up_at'], true) ? 'asc' : 'desc');
        $query = $this->leads();

        // follow_up_at asc में खाली (NULL) dates आख़िर में
        if ($sort === 'follow_up_at') {
            $query->orderByRaw('follow_up_at IS NULL');
        }

        return $query->orderBy($sort, $direction)->orderBy('id', $direction);
    }

    public function perPage(): int
    {
        return (int) ($this->validated()['per_page'] ?? 25);
    }
}
