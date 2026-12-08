<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\LeadNoteResource;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Services\Leads\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/leads/{lead}/notes — lead पर team के notes।
 * Note हमेशा URL वाली lead का ही होना चाहिए (दूसरी lead / दूसरे tenant का note → 404)।
 */
class LeadNoteController extends Controller
{
    public function __construct(private readonly LeadService $leads) {}

    public function index(Request $request, Lead $lead): AnonymousResourceCollection
    {
        Gate::authorize('view', $lead);
        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        return LeadNoteResource::collection($lead->notes()->with('user:id,ulid,name')->paginate($perPage));
    }

    public function store(Request $request, Lead $lead): JsonResponse
    {
        Gate::authorize('view', $lead);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $note = $this->leads->addNote($lead, trim($data['body']), $request->user());

        return (new LeadNoteResource($note->load('user:id,ulid,name')))->response()->setStatusCode(201);
    }

    public function update(Request $request, Lead $lead, LeadNote $note): LeadNoteResource
    {
        Gate::authorize('updateNote', [$lead, $note]);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $note->update(['body' => trim($data['body'])]);

        return new LeadNoteResource($note->load('user:id,ulid,name'));
    }

    public function destroy(Lead $lead, LeadNote $note): JsonResponse
    {
        Gate::authorize('deleteNote', [$lead, $note]);

        $note->delete();

        return response()->json(['message' => 'Note deleted.']);
    }
}
