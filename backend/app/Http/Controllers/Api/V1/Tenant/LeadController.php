<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\LeadRequest;
use App\Http\Resources\Tenant\LeadResource;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** /api/v1/leads — सिर्फ़ current tenant की leads */
class LeadController extends Controller
{
    private const RELATIONS = ['contact', 'source', 'assignedUser', 'team'];

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Lead::class);

        $leads = Lead::query()
            ->with(self::RELATIONS)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return LeadResource::collection($leads);
    }

    public function store(LeadRequest $request): JsonResponse
    {
        Gate::authorize('create', Lead::class);

        $lead = Lead::create($this->attributes($request));

        return (new LeadResource($lead->refresh()->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function show(Lead $lead): LeadResource
    {
        Gate::authorize('view', $lead);

        return new LeadResource($lead->load(self::RELATIONS));
    }

    public function update(LeadRequest $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);

        $lead->update($this->attributes($request));

        return new LeadResource($lead->refresh()->load(self::RELATIONS));
    }

    public function destroy(Lead $lead): JsonResponse
    {
        Gate::authorize('delete', $lead);

        $lead->delete();

        return response()->json(['message' => 'Lead deleted.']);
    }

    /**
     * API में public ULIDs आते हैं → database के अंदरूनी ids में बदलना।
     * Contact lookup भी TenantScope से होता है (validation के बाद भी दोहरी सुरक्षा)।
     *
     * @return array<string, mixed>
     */
    private function attributes(LeadRequest $request): array
    {
        $data = $request->validated();

        if (array_key_exists('contact_id', $data)) {
            $data['contact_id'] = Contact::query()->where('ulid', $data['contact_id'])->firstOrFail()->getKey();
        }

        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id']
                ? User::query()->where('ulid', $data['assigned_user_id'])->value('id')
                : null;
        }

        return $data;
    }
}
