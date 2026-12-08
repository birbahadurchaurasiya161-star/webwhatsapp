<?php

namespace App\Http\Requests\Tenant;

use App\Enums\OptInStatus;
use App\Models\Contact;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /contacts और GET /contacts/export — एक जैसे search / filters / sort।
 *
 *   ?search=asha&opt_in_status=opted_in&source=csv_import&has_email=1
 *   &created_from=2026-11-01&created_to=2026-11-30&sort=name&direction=asc&per_page=25
 *
 * Dates business के timezone में। Sort सिर्फ़ allow-list वाले columns (SQL injection नहीं)।
 */
class ContactIndexRequest extends FormRequest
{
    public const SORTS = ['created_at', 'name', 'company', 'last_message_at'];

    public function authorize(): bool
    {
        return true; // policy controller में
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'opt_in_status' => ['nullable', Rule::enum(OptInStatus::class)],
            'source' => ['nullable', 'string', 'max:30'],
            'has_email' => ['nullable', 'boolean'],
            'owner' => ['nullable', 'string', 'regex:/^(me|none|[0-9A-HJKMNP-TV-Z]{26})$/i'],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:created_from'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /** @return Builder<Contact> TenantScope पहले से लगा है — यहाँ सिर्फ़ user के filters */
    public function contacts(): Builder
    {
        $data = $this->validated();
        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
        $search = trim((string) ($data['search'] ?? ''));

        $query = Contact::query()
            ->visibleTo($this->user())   // contacts.view_all नहीं → सिर्फ़ अपने (owner) contacts
            ->when($data['owner'] ?? null, fn (Builder $q, string $who) => match ($who) {
                'me' => $q->where('owner_user_id', $this->user()->getKey()),
                'none' => $q->whereNull('owner_user_id'),
                default => $q->where('owner_user_id', User::query()->where('ulid', $who)->value('id') ?? 0),
            })
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $phone = preg_replace('/[\s\-().]/', '', $search);

                $q->where(fn (Builder $q) => $q
                    ->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->when($phone !== '', fn (Builder $q) => $q->orWhere('phone', 'like', '%'.addcslashes($phone, '%_\\').'%')));
            })
            ->when($data['opt_in_status'] ?? null, fn (Builder $q, string $s) => $q->where('opt_in_status', $s))
            ->when($data['source'] ?? null, fn (Builder $q, string $s) => $q->where('source', $s))
            ->when(isset($data['has_email']), fn (Builder $q) => $this->boolean('has_email')
                ? $q->whereNotNull('email')
                : $q->whereNull('email'))
            ->when($data['created_from'] ?? null, fn (Builder $q, string $d) => $q->where(
                'created_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->startOfDay()->utc()))
            ->when($data['created_to'] ?? null, fn (Builder $q, string $d) => $q->where(
                'created_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->endOfDay()->utc()));

        $sort = $data['sort'] ?? 'created_at';
        $direction = $data['direction'] ?? ($sort === 'name' || $sort === 'company' ? 'asc' : 'desc');

        return $query->orderBy($sort, $direction)->orderBy('id', $direction);
    }

    public function perPage(): int
    {
        return (int) ($this->validated()['per_page'] ?? 25);
    }
}
