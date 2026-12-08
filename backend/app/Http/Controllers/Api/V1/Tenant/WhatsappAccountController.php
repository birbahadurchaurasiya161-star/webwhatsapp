<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\WhatsappAccountResource;
use App\Models\WhatsappAccount;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/whatsapp-accounts — सिर्फ़ current tenant के WhatsApp Business accounts + numbers।
 * (Connect / disconnect वाला flow WhatsApp step में बनेगा।)
 */
class WhatsappAccountController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', WhatsappAccount::class);

        return WhatsappAccountResource::collection(
            WhatsappAccount::query()->with('numbers')->orderBy('id')->get()
        );
    }

    public function show(WhatsappAccount $whatsappAccount): WhatsappAccountResource
    {
        Gate::authorize('view', $whatsappAccount);

        return new WhatsappAccountResource($whatsappAccount->load('numbers'));
    }
}
