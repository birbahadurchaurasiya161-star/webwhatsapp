<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\ContactActivityType;
use App\Enums\OptInStatus;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactList;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Contact lists (campaign audience) — current tenant।
 *
 *  GET    /contact-lists                          (contacts.view)
 *  POST   /contact-lists  PUT/DELETE /{id}        (contacts.update)
 *  GET    /contact-lists/{id}/members?search=     (contacts.view — सिर्फ़ दिखने लायक contacts)
 *  POST   /contact-lists/{id}/members  {contact_ids[]}   DELETE … {contact_ids[]}   (contacts.update)
 *  POST   /contact-lists/{id}/opt-in  {status, consent}  सभी members का WhatsApp opt-in / opt-out (contacts.update)
 */
class ContactListController extends Controller
{
    public function __construct(private readonly ContactService $contacts) {}

    public function index(Request $request): JsonResponse
    {
        $this->require($request->user(), 'contacts.view');

        $lists = ContactList::query()->orderBy('name')->get();
        $counts = DB::table('contact_list_members as m')
            ->join('contacts as c', 'c.id', '=', 'm.contact_id')
            ->whereNull('c.deleted_at')
            ->whereIn('m.contact_list_id', $lists->pluck('id'))
            ->groupBy('m.contact_list_id')
            ->selectRaw("m.contact_list_id, count(*) as total, sum(c.opt_in_status = 'opted_in') as opted_in, sum(c.opt_in_status = 'opted_out') as opted_out")
            ->get()->keyBy('contact_list_id');

        return response()->json([
            'data' => $lists->map(fn (ContactList $l) => [
                ...$this->present($l),
                'members_count' => (int) ($counts[$l->id]->total ?? 0),
                'opted_in_count' => (int) ($counts[$l->id]->opted_in ?? 0),
                'opted_out_count' => (int) ($counts[$l->id]->opted_out ?? 0),
            ])->values(),
            'meta' => ['abilities' => ['manage' => $this->permissions()->has($request->user(), 'contacts.update')]],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500']]);

        $list = ContactList::create([...$data, 'tenant_id' => app(CurrentTenant::class)->id(), 'created_by' => $request->user()->getKey()]);
        Audit::record($request, 'contact_list.created', $list, $list->tenant_id, null, ['name' => $list->name]);

        return response()->json(['data' => [...$this->present($list), 'members_count' => 0, 'opted_in_count' => 0, 'opted_out_count' => 0]], 201);
    }

    public function update(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $contactList->update($request->validate(['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500']]));

        return response()->json(['data' => $this->present($contactList)]);
    }

    public function destroy(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $contactList->delete();
        Audit::record($request, 'contact_list.deleted', $contactList, $contactList->tenant_id, ['name' => $contactList->name]);

        return response()->json(['message' => 'List deleted. The contacts themselves were not deleted.']);
    }

    public function members(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.view');
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));

        $page = $contactList->contacts()->visibleTo($request->user())
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('contacts.name', 'like', $like)->orWhere('contacts.phone', 'like', $like));
            })
            ->orderBy('contacts.name')
            ->paginate(25, ['contacts.id', 'contacts.ulid', 'contacts.name', 'contacts.phone', 'contacts.opt_in_status', 'contacts.marketing_opted_out_at']);

        return response()->json([
            'data' => collect($page->items())->map(fn (Contact $c) => [
                'id' => $c->ulid, 'name' => $c->name, 'phone' => $c->phone,
                'opt_in_status' => $c->opt_in_status?->value, 'stopped_marketing' => $c->marketing_opted_out_at !== null,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function addMembers(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $ids = $this->visibleContactIds($request);

        $now = now();
        $added = DB::table('contact_list_members')->insertOrIgnore(array_map(fn (int $id) => [
            'tenant_id' => $contactList->tenant_id, 'contact_list_id' => $contactList->id, 'contact_id' => $id,
            'added_by' => $request->user()->getKey(), 'created_at' => $now,
        ], $ids));

        return response()->json(['message' => "{$added} contact(s) added to “{$contactList->name}”.", 'added' => $added]);
    }

    public function removeMembers(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $removed = DB::table('contact_list_members')->where('contact_list_id', $contactList->id)->whereIn('contact_id', $this->visibleContactIds($request))->delete();

        return response()->json(['message' => "{$removed} contact(s) removed from the list.", 'removed' => $removed]);
    }

    /**
     * सभी members का WhatsApp opt-in status। Opt-in के लिए "consent" ज़रूरी —
     * business confirm करता है कि customers ने WhatsApp messages के लिए सहमति दी है (WhatsApp policy)।
     * Opted-out contact को यहाँ से opt-in नहीं किया जाता — वह customer खुद START भेजे।
     */
    public function optIn(Request $request, ContactList $contactList): JsonResponse
    {
        $this->require($request->user(), 'contacts.update');
        $data = $request->validate([
            'status' => ['required', 'in:opted_in,opted_out'],
            'consent' => ['required_if:status,opted_in', 'accepted_if:status,opted_in'],
        ], ['consent.*' => 'Confirm that these customers agreed to receive WhatsApp messages from you.']);
        $optIn = $data['status'] === 'opted_in';

        $query = $contactList->contacts()->visibleTo($request->user())
            ->where('opt_in_status', '!=', $optIn ? OptInStatus::OptedIn->value : OptInStatus::OptedOut->value)
            ->when($optIn, fn ($q) => $q->where('opt_in_status', '!=', OptInStatus::OptedOut->value));
        $skippedOptedOut = $optIn ? $contactList->contacts()->visibleTo($request->user())->where('opt_in_status', OptInStatus::OptedOut->value)->count() : 0;

        $changed = 0;
        $query->select('contacts.*')->chunkById(500, function ($contacts) use ($optIn, $request, $contactList, &$changed) {
            foreach ($contacts as $contact) {
                $contact->forceFill($optIn
                    ? ['opt_in_status' => OptInStatus::OptedIn, 'opted_in_at' => now()]
                    : ['opt_in_status' => OptInStatus::OptedOut, 'opted_out_at' => now()])->save();
                $this->contacts->log($contact, $request->user(), ContactActivityType::Updated,
                    $optIn ? "WhatsApp opt-in recorded (consent confirmed, list “{$contactList->name}”)" : "Opted out of WhatsApp messages (list “{$contactList->name}”)");
                $changed++;
            }
        }, 'contacts.id', 'id');
        Audit::record($request, $optIn ? 'contact_list.opted_in' : 'contact_list.opted_out', $contactList, $contactList->tenant_id, null, ['changed' => $changed]);

        $msg = $optIn ? "{$changed} contact(s) marked as opted in." : "{$changed} contact(s) opted out.";
        if ($skippedOptedOut) {
            $msg .= " {$skippedOptedOut} opted-out contact(s) were left unchanged — they must send START themselves.";
        }

        return response()->json(['message' => $msg, 'changed' => $changed]);
    }

    /** @return list<int> */
    private function visibleContactIds(Request $request): array
    {
        $ulids = $request->validate(['contact_ids' => ['required', 'array', 'min:1', 'max:1000'], 'contact_ids.*' => ['string', 'size:26']])['contact_ids'];

        return Contact::query()->visibleTo($request->user())->whereIn('ulid', $ulids)->pluck('id')->all();
    }

    /** @return array<string, mixed> */
    private function present(ContactList $l): array
    {
        return ['id' => $l->ulid, 'name' => $l->name, 'description' => $l->description, 'created_at' => $l->created_at?->toIso8601String()];
    }

    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function require(User $user, string $permission): void
    {
        abort_unless($this->permissions()->has($user, $permission), 403, 'You do not have permission to perform this action.');
    }
}
