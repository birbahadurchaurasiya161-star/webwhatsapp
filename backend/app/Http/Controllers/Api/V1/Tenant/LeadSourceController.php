<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** GET /api/v1/lead-sources — lead form / filter के लिए इस business के active sources */
class LeadSourceController extends Controller
{
    public function __invoke(): JsonResponse
    {
        Gate::authorize('viewAny', Lead::class);

        $sources = LeadSource::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'type']);

        return response()->json(['data' => $sources->map(fn (LeadSource $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'type' => $s->type?->value,
        ])]);
    }
}
