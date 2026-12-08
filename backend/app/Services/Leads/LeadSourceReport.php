<?php

namespace App\Services\Leads;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Source-wise lead count और conversion report (current tenant — TenantScope)।
 *
 * Conversion rate = converted ÷ total × 100 (उस period में बनी leads में से)।
 * Dates business के timezone में; created_at UTC में compare होता है।
 */
class LeadSourceReport
{
    private const UTM_LIMIT = 10;

    /** @return array<string, mixed> */
    public function build(?string $from, ?string $to, string $timezone): array
    {
        $base = fn (): Builder => Lead::query()
            ->when($from, fn (Builder $q, string $d) => $q->where('created_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $timezone)->startOfDay()->utc()))
            ->when($to, fn (Builder $q, string $d) => $q->where('created_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $timezone)->endOfDay()->utc()));

        $bySource = $this->aggregate($base(), 'lead_source_id')->keyBy('grp');
        $sources = LeadSource::query()->orderByDesc('is_system')->orderBy('name')->get();

        $rows = $sources->map(fn (LeadSource $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'type' => $s->type?->value,
            'is_system' => $s->is_system,
            'is_active' => $s->is_active,
            ...$this->metrics($bySource->get($s->id)),
        ])
            // बंद source जिस पर कोई lead नहीं — report में शोर
            ->reject(fn (array $r) => ! $r['is_active'] && $r['total'] === 0)
            ->sortByDesc('total')->values();

        return [
            'data' => $rows,
            'unattributed' => $this->metrics($bySource->get(null) ?? $bySource->get('')),
            'totals' => $this->metrics($this->aggregate($base(), null)->first()),
            'utm' => [
                'sources' => $this->utm($base(), 'utm_source'),
                'mediums' => $this->utm($base(), 'utm_medium'),
                'campaigns' => $this->utm($base(), 'utm_campaign'),
            ],
        ];
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Collection<int, object>
     */
    private function aggregate(Builder $query, ?string $groupBy, ?int $limit = null): Collection
    {
        $converted = LeadStatus::Converted->value;
        $lost = LeadStatus::Lost->value;

        $query = $query->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as converted', [$converted])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as lost', [$lost])
            ->selectRaw('sum(case when status = ? then coalesce(value, 0) else 0 end) as converted_value', [$converted]);

        if ($groupBy !== null) {
            $query->addSelect("{$groupBy} as grp")->groupBy($groupBy);
        }
        if ($limit !== null) {
            $query->orderByDesc('total')->limit($limit);
        }

        return $query->get();
    }

    /** @return array{total: int, open: int, converted: int, lost: int, conversion_rate: float, converted_value: float} */
    private function metrics(?object $row): array
    {
        $total = (int) ($row->total ?? 0);
        $converted = (int) ($row->converted ?? 0);
        $lost = (int) ($row->lost ?? 0);

        return [
            'total' => $total,
            'open' => $total - $converted - $lost,
            'converted' => $converted,
            'lost' => $lost,
            'conversion_rate' => $total > 0 ? round($converted / $total * 100, 1) : 0.0,
            'converted_value' => round((float) ($row->converted_value ?? 0), 2),
        ];
    }

    /**
     * Top UTM values (खाली values छोड़कर)
     *
     * @param  Builder<Lead>  $query
     * @return list<array<string, mixed>>
     */
    private function utm(Builder $query, string $column): array
    {
        return $this->aggregate($query->whereNotNull($column)->where($column, '!=', ''), $column, self::UTM_LIMIT)
            ->map(fn (object $row) => ['value' => $row->grp, ...$this->metrics($row)])
            ->values()->all();
    }
}
