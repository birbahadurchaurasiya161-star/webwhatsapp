<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\LeadSourceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\LeadSourceRequest;
use App\Models\LeadSource;
use App\Services\Leads\LeadSourceReport;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * /api/v1/lead-sources — सिर्फ़ current tenant के sources (TenantScope + LeadSourcePolicy)।
 *
 *  GET    /lead-sources              active sources (lead form / filters)
 *  GET    /lead-sources?all=1        सब + leads_count (lead_sources.manage)
 *  POST   /lead-sources              custom source
 *  PATCH  /lead-sources/{id}         rename / activate / deactivate
 *  DELETE /lead-sources/{id}         सिर्फ़ custom और बिना leads वाला
 *  GET    /lead-sources/report       source-wise count + conversion + UTM (reports.view)
 */
class LeadSourceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', LeadSource::class);

        $all = $request->boolean('all');
        if ($all) {
            Gate::authorize('create', LeadSource::class);
        }

        $sources = LeadSource::query()
            ->when(! $all, fn ($q) => $q->where('is_active', true))
            ->when($all, fn ($q) => $q->withCount('leads'))
            ->orderByDesc('is_system')->orderBy('name')
            ->get();

        return response()->json(['data' => $sources->map(fn (LeadSource $s) => $this->present($s))]);
    }

    public function store(LeadSourceRequest $request): JsonResponse
    {
        Gate::authorize('create', LeadSource::class);

        $data = $request->validated();
        $source = LeadSource::create([
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($data['name']),
            'type' => $data['type'] ?? LeadSourceType::Other,
            'is_system' => false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['data' => $this->present($source->loadCount('leads'))], 201);
    }

    public function update(LeadSourceRequest $request, LeadSource $leadSource): JsonResponse
    {
        Gate::authorize('update', $leadSource);

        // Slug नहीं बदलता (UTM mapping / integrations उसी पर); is_system कभी input से नहीं
        $leadSource->update($request->safe()->only(['name', 'type', 'is_active']));

        return response()->json(['data' => $this->present($leadSource->loadCount('leads'))]);
    }

    public function destroy(LeadSource $leadSource): JsonResponse
    {
        Gate::authorize('delete', $leadSource);

        if ($leadSource->is_system) {
            throw ValidationException::withMessages(['source' => 'Default sources cannot be deleted. Deactivate it instead.']);
        }

        // withTrashed: soft-deleted leads भी इस source को refer करती हैं (restore होने पर source चाहिए)
        $used = $leadSource->leads()->withTrashed()->count();
        if ($used > 0) {
            throw ValidationException::withMessages(['source' => "{$used} ".Str::plural('lead', $used).' use this source. Deactivate it instead so their history is kept.']);
        }

        $leadSource->delete();

        return response()->json(['message' => 'Lead source deleted.']);
    }

    public function report(Request $request, LeadSourceReport $report, CurrentTenant $tenant): JsonResponse
    {
        Gate::authorize('viewReport', LeadSource::class);

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json($report->build($data['from'] ?? null, $data['to'] ?? null, $tenant->get()?->timezone ?: 'UTC'));
    }

    /** @return array<string, mixed> */
    private function present(LeadSource $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'slug' => $s->slug,
            'type' => $s->type?->value,
            'is_system' => $s->is_system,
            'is_active' => $s->is_active,
            'leads_count' => $s->hasAttribute('leads_count') ? (int) $s->leads_count : null,
        ];
    }

    /** इसी tenant में unique slug ("Trade Fair" → trade-fair, trade-fair-2 …) */
    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'source', 90, '');
        $slug = $base;
        for ($i = 2; LeadSource::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
