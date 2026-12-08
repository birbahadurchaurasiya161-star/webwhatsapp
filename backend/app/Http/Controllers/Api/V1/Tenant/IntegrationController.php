<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\IntegrationResource;
use App\Models\Integration;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** /api/v1/integrations — सिर्फ़ current tenant के integrations (credentials कभी नहीं दिखते) */
class IntegrationController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Integration::class);

        return IntegrationResource::collection(Integration::query()->orderBy('id')->get());
    }

    public function show(Integration $integration): IntegrationResource
    {
        Gate::authorize('view', $integration);

        return new IntegrationResource($integration);
    }
}
