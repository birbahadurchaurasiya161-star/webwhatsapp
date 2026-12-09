<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ContactImportRequest;
use App\Http\Requests\Tenant\ContactIndexRequest;
use App\Http\Requests\Tenant\ContactRequest;
use App\Http\Resources\Tenant\ContactActivityResource;
use App\Http\Resources\Tenant\ContactResource;
use App\Models\Contact;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Contacts\ContactExporter;
use App\Services\Contacts\ContactImporter;
use App\Services\Contacts\ContactService;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /api/v1/contacts — सिर्फ़ current tenant के contacts।
 *
 * Isolation की परतें: 'tenant' middleware → TenantScope (हर query) → ContactPolicy (record + permission)
 * → ContactRequest (tenant_id कभी input से नहीं, phone/email unique सिर्फ़ इसी tenant में)।
 * हर बदलाव ContactService से → activity history।
 */
class ContactController extends Controller
{
    public function __construct(private readonly ContactService $contacts) {}

    public function index(ContactIndexRequest $request, TenantPermissions $permissions): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Contact::class);

        $contacts = $request->contacts()->with('owner:id,ulid,name')->paginate($request->perPage())->withQueryString();

        // UI को पता रहे कौन-से buttons दिखाने हैं (असली जाँच हर endpoint पर फिर से होती है)
        $user = $request->user();
        $abilities = collect(['create', 'update', 'delete', 'import', 'export', 'assign', 'view_all'])
            ->mapWithKeys(fn (string $a) => [$a => $permissions->has($user, "contacts.{$a}")]);

        return ContactResource::collection($contacts)->additional(['meta' => ['abilities' => $abilities]]);
    }

    public function store(ContactRequest $request): JsonResponse
    {
        Gate::authorize('create', Contact::class);
        // Plan की contact limit (docs/BILLING.md) — अपने-आप आए contacts (WhatsApp / leads) पर नहीं, सिर्फ़ manual
        app(Entitlements::class)->assertCanAdd(app(CurrentTenant::class)->get(), 'max_contacts', 1, 'name');

        $data = $this->attributes($request, null);

        $contact = $this->contacts->create([
            'source' => 'manual',
            ...$data,
        ], $request->user());

        return (new ContactResource($contact->refresh()->load('owner')))->response()->setStatusCode(201);
    }

    public function show(Contact $contact): ContactResource
    {
        Gate::authorize('view', $contact);

        return new ContactResource($contact->load('owner')->loadCount(['leads', 'conversations']));
    }

    public function update(ContactRequest $request, Contact $contact): ContactResource
    {
        Gate::authorize('update', $contact);

        $this->contacts->update($contact, $this->attributes($request, $contact), $request->user());

        return new ContactResource($contact->refresh()->load('owner')->loadCount(['leads', 'conversations']));
    }

    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        Gate::authorize('delete', $contact);

        $this->contacts->delete($contact, $request->user());

        return response()->json(['message' => 'Contact deleted.']);
    }

    /** GET /contacts/export — वही filters जो list में लगे हैं → CSV */
    public function export(ContactIndexRequest $request, ContactExporter $exporter): StreamedResponse
    {
        Gate::authorize('export', Contact::class);

        return $exporter->download($request->contacts(), app(CurrentTenant::class)->get());
    }

    /** POST /contacts/import — CSV upload → summary + row-wise errors */
    public function import(ContactImportRequest $request, ContactImporter $importer): JsonResponse
    {
        Gate::authorize('import', Contact::class);

        $result = $importer->import(
            $request->file('file'),
            $request->user(),
            $request->validated('duplicate_action') ?? 'skip',
            $request->dialCode(),
        );

        return response()->json(['data' => $result]);
    }

    /** GET /contacts/{contact}/activities — timeline, नया पहले */
    public function activities(Request $request, Contact $contact): AnonymousResourceCollection
    {
        Gate::authorize('view', $contact);

        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        return ContactActivityResource::collection(
            $contact->activities()->with('user:id,ulid,name')->paginate($perPage)
        );
    }

    /**
     * Validated data → DB columns (owner_id ULID → owner_user_id)।
     *
     * @return array<string, mixed>
     */
    private function attributes(ContactRequest $request, ?Contact $contact): array
    {
        $data = $request->validated();

        if (array_key_exists('owner_id', $data)) {
            $ownerId = $data['owner_id'] ? User::query()->where('ulid', $data['owner_id'])->value('id') : null;
            $this->authorizeAssignment($request->user(), $contact, $ownerId);
            $data['owner_user_id'] = $ownerId;
        }
        unset($data['owner_id']);

        return $data;
    }

    /**
     * खुद को owner बनाना / खुद को हटाना — update permission काफ़ी।
     * किसी दूसरे member को owner बनाना (या उससे छीनना) → contacts.assign चाहिए।
     */
    private function authorizeAssignment(User $user, ?Contact $contact, ?int $ownerId): void
    {
        $current = $contact ? $contact->owner_user_id : $user->getKey();   // नया contact: default owner = बनाने वाला
        if ($ownerId === $current) {
            return;
        }

        $selfOnly = ($ownerId === null || $ownerId === $user->getKey())
            && ($current === null || $current === $user->getKey());

        if (! $selfOnly) {
            Gate::authorize('assign', $contact ?? Contact::class);
        }
    }
}
