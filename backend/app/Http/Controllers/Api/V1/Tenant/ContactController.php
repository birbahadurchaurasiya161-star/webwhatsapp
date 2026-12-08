<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ContactRequest;
use App\Http\Resources\Tenant\ContactResource;
use App\Models\Contact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/contacts — सिर्फ़ current tenant के contacts।
 *
 * Isolation की परतें: 'tenant' middleware → TenantScope (हर query) → ContactPolicy (record + permission)
 * → ContactRequest (tenant_id कभी input से नहीं, phone unique सिर्फ़ इसी tenant में)।
 */
class ContactController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Contact::class);

        $search = trim((string) $request->query('search', ''));

        $contacts = Contact::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->latest('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return ContactResource::collection($contacts);
    }

    public function store(ContactRequest $request): JsonResponse
    {
        Gate::authorize('create', Contact::class);

        // tenant_id नहीं दिया — BelongsToTenant current tenant से भरेगा
        $contact = Contact::create([
            ...$request->validated(),
            'owner_user_id' => $request->user()->getKey(),
        ]);

        return (new ContactResource($contact->refresh()))->response()->setStatusCode(201);
    }

    public function show(Contact $contact): ContactResource
    {
        Gate::authorize('view', $contact);

        return new ContactResource($contact);
    }

    public function update(ContactRequest $request, Contact $contact): ContactResource
    {
        Gate::authorize('update', $contact);

        $contact->update($request->validated());

        return new ContactResource($contact);
    }

    public function destroy(Contact $contact): JsonResponse
    {
        Gate::authorize('delete', $contact);

        $contact->delete();

        return response()->json(['message' => 'Contact deleted.']);
    }
}
