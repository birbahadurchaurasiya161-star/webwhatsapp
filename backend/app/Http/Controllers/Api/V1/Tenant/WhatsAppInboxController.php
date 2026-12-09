<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\TenantUserStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Lead;
use App\Models\Message;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\WhatsAppMessagingService;
use App\Support\Audit;
use App\Support\Inbox\InboxBroadcaster;
use App\Support\Inbox\InboxChannels;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WhatsApp Inbox (current tenant)।
 *
 *  GET   /whatsapp/conversations?number=&status=&search=     list (+ numbers, abilities)
 *  GET   /whatsapp/conversations/{ulid}?before=               message history (50 / page) + window
 *  POST  /whatsapp/conversations/{ulid}/messages              text या file (+caption) — inbox.reply
 *  PATCH /whatsapp/conversations/{ulid}  {status}             open / resolved — inbox.reply
 *  GET   /whatsapp/messages/{id}/media                        private file (login + chat देखने की permission)
 *
 * inbox.view_all → सारी chats; inbox.view_assigned → सिर्फ़ मुझे assigned (दूसरी → 404)।
 */
class WhatsAppInboxController extends Controller
{
    public function __construct(
        private readonly WhatsAppMessagingService $messaging,
        private readonly InboxBroadcaster $broadcaster,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Conversation::class);
        /** @var User $user */
        $user = $request->user();
        $filters = $request->validate([
            'number' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:open,pending,resolved,closed'],
            'assigned' => ['nullable', 'string', 'max:30'],   // me | unassigned | {user ulid}
            'unread' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $base = fn () => $this->visible($user)
            ->when($filters['number'] ?? null, fn ($q, $id) => $q->where('whatsapp_number_id', $id))
            ->when($filters['assigned'] ?? null, fn ($q, $a) => $this->filterAssigned($q, $a, $user))
            ->when($filters['search'] ?? null, function ($q, $s) {
                $like = '%'.addcslashes($s, '%_\\').'%';
                $q->whereHas('contact', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like));
            });

        $page = $base()
            ->with(['contact:id,ulid,name,phone,opt_in_status', 'assignedAgent:id,user_id,display_name', 'assignedAgent.user:id,ulid,name', 'whatsappNumber' => fn ($q) => $q->withTrashed()->select('id', 'display_phone_number', 'verified_name', 'deleted_at')])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->whereIn('status', $this->statusValues($s)))
            ->when($request->boolean('unread'), fn ($q) => $q->where('unread_count', '>', 0))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(30);

        // Tabs के counts — उन्हीं filters (number / assigned / search) पर, status छोड़कर
        $byStatus = $base()->toBase()->selectRaw('status, count(*) as total, sum(case when unread_count > 0 then 1 else 0 end) as unread_chats')->groupBy('status')->get();
        $count = fn (string $s) => (int) $byStatus->whereIn('status', $this->statusValues($s))->sum('total');

        return response()->json([
            'data' => collect($page->items())->map(fn (Conversation $c) => $this->summary($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'abilities' => $this->abilities($user),
                'counts' => ['open' => $count('open'), 'pending' => $count('pending'), 'closed' => $count('closed')],
                'unread_chats' => (int) $byStatus->sum('unread_chats'),
                'agents' => $this->permissions()->hasAny($user, 'inbox.assign', 'inbox.view_all') ? $this->assignableMembers() : [],
                'realtime' => $this->realtime($user),
                'numbers' => WhatsappNumber::query()->orderByDesc('is_default')->orderBy('id')->get()->map(fn (WhatsappNumber $n) => [
                    'id' => $n->id,
                    'display_phone_number' => $n->display_phone_number,
                    'verified_name' => $n->verified_name,
                    'status' => $n->status?->value,
                    'is_default' => (bool) $n->is_default,
                    'is_test_number' => (bool) $n->is_test_number,
                ]),
            ],
        ]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        $before = $request->integer('before') ?: null;

        $messages = $conv->messages()
            ->with(['sender:id,name', 'replyTo:id,type,body,direction'])
            ->when($before, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        if (! $before && $conv->unread_count > 0) {
            $conv->forceFill(['unread_count' => 0])->save();
            $this->broadcaster->conversation($conv, 'conversation.read');
        }

        return response()->json([
            'data' => [
                ...$this->summary($conv->loadMissing(['assignedAgent.user:id,ulid,name'])),
                'profile' => $before ? null : $this->profile($conv, $request->user()),
                'messages' => $messages->map(fn (Message $m) => $this->message($m)),
                'has_more' => $messages->count() === 50,
            ],
            'meta' => ['abilities' => $this->abilities($request->user())],
        ]);
    }

    public function send(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        abort_unless($this->permissions()->has($request->user(), 'inbox.reply'), 403, 'You do not have permission to reply to conversations.');

        $data = $request->validate([
            'text' => ['required_without:file', 'nullable', 'string', 'max:4096'],
            // पहली जाँच (size / upload) — type + Meta की size सीमा service में असली bytes से
            'file' => ['nullable', 'file', 'max:'.(int) ceil(max(array_map(fn ($t) => config("whatsapp.media.{$t}.max_bytes"), ['image', 'video', 'audio', 'document', 'sticker'])) / 1024)],
            'caption' => ['nullable', 'string', 'max:1024'],
            'reply_to' => ['nullable', 'integer'],
        ], [
            'text.required_without' => 'Type a message or attach a file.',
            'file.max' => 'This file is larger than WhatsApp allows.',
        ]);

        $replyTo = isset($data['reply_to']) ? $conv->messages()->whereKey($data['reply_to'])->whereNotNull('wa_message_id')->first() : null;
        $message = $request->hasFile('file')
            ? $this->messaging->sendMedia($conv, $request->user(), $request->file('file'), $data['caption'] ?? $data['text'] ?? null, $replyTo)
            : $this->messaging->sendText($conv, $request->user(), trim((string) $data['text']), $replyTo);

        return response()->json(['message' => 'Sending…', 'data' => $this->message($message->load(['sender:id,name', 'replyTo:id,type,body,direction']))], 202);
    }

    /** Approved template भेजो — 24-घंटे window बंद हो तब भी (Meta नियम) */
    public function sendTemplate(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        abort_unless($this->permissions()->has($request->user(), 'inbox.reply'), 403, 'You do not have permission to reply to conversations.');
        [$template, $values] = $this->templateInput($request);

        $message = $this->messaging->sendTemplate($conv, $request->user(), $template, $values, $request->file('header_file'));

        return response()->json(['message' => 'Sending…', 'data' => $this->message($message->load(['sender:id,name', 'replyTo:id,type,body,direction']))], 202);
    }

    /** नई chat: contact + business number + approved template */
    public function start(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Conversation::class);
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->permissions()->has($user, 'inbox.reply'), 403, 'You do not have permission to message customers.');
        $data = $request->validate(['contact_id' => ['required', 'string', 'max:30'], 'whatsapp_number_id' => ['required', 'integer']]);

        $contact = Contact::query()->where('ulid', $data['contact_id'])->firstOrFail();
        Gate::authorize('view', $contact);
        $number = WhatsappNumber::query()->findOrFail($data['whatsapp_number_id']);

        // सिर्फ़ assigned chats देखने वाला user — नई chat उसी को assign (वरना वह खुद नहीं देख पाएगा)
        $agentId = null;
        if (! $this->permissions()->has($user, 'inbox.view_all')) {
            $agentId = Agent::query()->where('user_id', $user->getKey())->value('id');
            abort_unless($agentId, 403, 'Only team members who can see all chats, or agents, can start new chats.');
        }

        [$template, $values] = $this->templateInput($request);
        $message = $this->messaging->startWithTemplate($contact, $number, $user, $template, $values, $request->file('header_file'));
        if ($agentId) {
            Conversation::query()->whereKey($message->conversation_id)->whereNull('assigned_agent_id')->update(['assigned_agent_id' => $agentId]);
            $this->broadcaster->conversation(Conversation::query()->findOrFail($message->conversation_id), 'conversation.assigned');
        }

        return response()->json(['message' => 'Template is being sent.', 'conversation_id' => $message->conversation->ulid, 'data' => $this->message($message->load('sender:id,name'))], 201);
    }

    /** @return array{0: WhatsappTemplate, 1: array{header_text?: string|null, body?: list<string>, buttons?: array<int|string, string>}} */
    private function templateInput(Request $request): array
    {
        $data = $request->validate([
            'template_id' => ['required', 'string', 'max:30'],
            'header_text' => ['nullable', 'string', 'max:60'],
            'body' => ['nullable', 'array', 'max:50'],
            'body.*' => ['nullable', 'string', 'max:1024'],
            'buttons' => ['nullable', 'array', 'max:10'],
            'buttons.*' => ['nullable', 'string', 'max:2000'],
            'header_file' => ['nullable', 'file', 'max:'.(int) ceil(config('whatsapp.media.document.max_bytes') / 1024)],
        ]);
        $template = WhatsappTemplate::query()->where('ulid', $data['template_id'])->first()
            ?? throw ValidationException::withMessages(['template_id' => 'Choose a template.']);

        return [$template, ['header_text' => $data['header_text'] ?? null, 'body' => array_values($data['body'] ?? []), 'buttons' => $data['buttons'] ?? []]];
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        abort_unless($this->permissions()->has($request->user(), 'inbox.reply'), 403, 'You do not have permission to update conversations.');
        $data = $request->validate(['status' => ['required', 'in:open,pending,closed,resolved']]);
        $status = $data['status'] === 'resolved' ? ConversationStatus::Closed : ConversationStatus::from($data['status']);

        $conv->forceFill([
            'status' => $status,
            'resolved_at' => $status === ConversationStatus::Closed ? now() : null,
        ])->save();
        $this->broadcaster->conversation($conv, 'conversation.updated');

        return response()->json([
            'message' => match ($status) {
                ConversationStatus::Closed => 'Conversation closed.',
                ConversationStatus::Pending => 'Conversation marked as pending.',
                default => 'Conversation reopened.',
            },
            'data' => $this->summary($conv->load('assignedAgent.user:id,ulid,name')),
        ]);
    }

    /** Agent assignment (inbox.assign)। user_id = member का ulid, या null = unassign */
    public function assign(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->permissions()->has($user, 'inbox.assign'), 403, 'You do not have permission to assign conversations.');
        $data = $request->validate(['user_id' => ['nullable', 'string', 'max:30']]);

        $previous = $conv->assigned_agent_id;
        $agent = null;
        if ($data['user_id'] ?? null) {
            $member = collect($this->assignableMembers())->firstWhere('id', $data['user_id'])
                ?? throw ValidationException::withMessages(['user_id' => 'Choose an active team member who can use the inbox.']);
            $memberId = User::query()->where('ulid', $member['id'])->value('id');
            // पहली बार assign हो रहे member का agent profile (उसी workspace में)
            $agent = Agent::query()->firstOrCreate(
                ['user_id' => $memberId],
                ['tenant_id' => $conv->tenant_id, 'display_name' => $member['name'], 'availability' => 'offline', 'is_active' => true],
            );
        }

        $conv->forceFill(['assigned_agent_id' => $agent?->id])->save();
        Audit::record($request, 'inbox.conversation.assigned', $conv, $conv->tenant_id, ['agent_id' => $previous], ['agent_id' => $agent?->id]);
        $this->broadcaster->conversation($conv, 'conversation.assigned', null, [$previous]);

        return response()->json([
            'message' => $agent ? "Assigned to {$agent->display_name}." : 'Conversation unassigned.',
            'data' => $this->summary($conv->load('assignedAgent.user:id,ulid,name')),
        ]);
    }

    /** Internal notes — सिर्फ़ team को, customer को कभी नहीं */
    public function notes(string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);

        return response()->json(['data' => $conv->notes()->with('author:id,ulid,name')->latest('id')->limit(100)->get()->map(fn (ConversationNote $n) => $this->note($n))]);
    }

    public function addNote(Request $request, string $conversation): JsonResponse
    {
        $conv = $this->find($conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        $note = $conv->notes()->create(['tenant_id' => $conv->tenant_id, 'user_id' => $request->user()->getKey(), 'body' => trim($data['body'])]);
        $this->broadcaster->conversation($conv, 'note.added');

        return response()->json(['message' => 'Note added. Only your team can see it.', 'data' => $this->note($note->load('author:id,ulid,name'))], 201);
    }

    public function deleteNote(Request $request, string $conversation, string $note): JsonResponse
    {
        $conv = $this->find($conversation);
        $model = $conv->notes()->where('ulid', $note)->firstOrFail();
        abort_unless($model->user_id === $request->user()->getKey() || $this->permissions()->has($request->user(), 'inbox.assign'), 403, 'Only the author or a team lead can delete this note.');

        $model->delete();
        $this->broadcaster->conversation($conv, 'note.deleted');

        return response()->json(['message' => 'Note deleted.']);
    }

    public function media(int $message): StreamedResponse
    {
        // Route binding tenant resolve होने से पहले चलती है — इसलिए यहाँ (tenant scope के साथ) खोजो
        $message = Message::query()->findOrFail($message);
        Gate::authorize('view', $message->conversation ?? abort(404));
        $disk = Storage::disk(config('whatsapp.media.disk'));
        abort_unless($message->media_path && $disk->exists($message->media_path), 404, 'This file is not available.');

        $mime = (string) ($message->media_mime_type ?: 'application/octet-stream');
        $inline = (bool) preg_match('~^(image/(jpeg|png|webp)|video/(mp4|3gpp)|audio/)~', $mime);
        $name = $message->payload['filename'] ?? basename($message->media_path);

        return $disk->response($message->media_path, $name, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return Builder<Conversation> */
    private function visible(User $user): Builder
    {
        return Conversation::query()->unless($this->permissions()->has($user, 'inbox.view_all'), fn ($q) => $q->whereIn(
            'assigned_agent_id',
            Agent::query()->where('user_id', $user->getKey())->select('id'),
        ));
    }

    /** हर request पर ताज़ा (controller instance route पर cache रहता है) */
    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function find(string $ulid): Conversation
    {
        $conv = Conversation::query()->where('ulid', $ulid)
            ->with(['contact:id,ulid,name,phone,wa_id,opt_in_status', 'whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])
            ->firstOrFail();
        Gate::authorize('view', $conv);

        return $conv;
    }

    /** @return array<string, mixed> */
    private function summary(Conversation $c): array
    {
        $full = $c->whatsappNumber?->relationLoaded('account');

        return [
            'id' => $c->ulid,
            'name' => $c->contact?->name ?: $c->contact?->phone,
            'phone' => $c->contact?->phone,
            'contact_id' => $c->contact?->ulid,
            'status' => $c->status === ConversationStatus::Resolved ? 'closed' : $c->status?->value,
            'assignee' => $c->assignedAgent?->user ? ['id' => $c->assignedAgent->user->ulid, 'name' => $c->assignedAgent->user->name] : null,
            'number' => $c->whatsappNumber ? [
                'id' => $c->whatsappNumber->id,
                'display_phone_number' => $c->whatsappNumber->display_phone_number,
                'verified_name' => $c->whatsappNumber->verified_name,
            ] : null,
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'last_message_preview' => $c->last_message_preview,
            'unread_count' => $c->unread_count,
            'window_expires_at' => $c->window_expires_at?->toIso8601String(),
            'window_open' => $this->messaging->windowOpen($c),
            // पूरा कारण सिर्फ़ thread में (number + account लोड हों तब)
            'blocked_reason' => $full ? $this->messaging->blockedReason($c) : null,
            // window बंद हो तब भी template जा सकता है — यह null हो तो "Send template" दिखाओ
            'template_blocked_reason' => $full ? $this->messaging->blockedReason($c, template: true) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function message(Message $m): array
    {
        $hasMedia = $m->media_id || $m->media_path;

        return [
            'id' => $m->id,
            'direction' => $m->direction === MessageDirection::Inbound ? 'in' : 'out',
            'type' => $m->type?->value,
            'body' => $m->body,
            'media' => $hasMedia ? [
                'url' => $m->media_path ? route('api.v1.whatsapp.messages.media', $m->id) : null,
                'mime_type' => $m->media_mime_type,
                'size' => $m->media_size,
                'filename' => $m->payload['filename'] ?? null,
                'state' => $m->media_path ? 'ready' : (isset($m->payload['media_error']) ? 'unavailable' : 'downloading'),
                'error' => $m->payload['media_error'] ?? null,
            ] : null,
            'template' => $m->type === MessageType::Template ? [
                'name' => $m->payload['template']['name'] ?? null,
                'language' => $m->payload['template']['language'] ?? null,
                'header' => $m->payload['header'] ?? null,
                'footer' => $m->payload['footer'] ?? null,
                'buttons' => $m->payload['buttons'] ?? [],
            ] : null,
            'reply_to' => $m->replyTo ? ['id' => $m->replyTo->id, 'body' => $m->replyTo->body ? mb_strimwidth($m->replyTo->body, 0, 80, '…') : '['.$m->replyTo->type?->value.']'] : null,
            'status' => $m->status?->value,
            'error_code' => $m->error_code,
            'error_message' => $m->error_message,
            'sent_by' => $m->sender?->name,
            'created_at' => ($m->direction === MessageDirection::Inbound ? $m->sent_at : $m->created_at)?->toIso8601String(),
            'sent_at' => $m->sent_at?->toIso8601String(),
            'delivered_at' => $m->delivered_at?->toIso8601String(),
            'read_at' => $m->read_at?->toIso8601String(),
            'failed_at' => $m->failed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, bool> */
    private function abilities(User $user): array
    {
        return [
            'reply' => $this->permissions()->has($user, 'inbox.reply'),
            'view_all' => $this->permissions()->has($user, 'inbox.view_all'),
            'assign' => $this->permissions()->has($user, 'inbox.assign'),
        ];
    }

    /** "closed" tab में पुराने "resolved" भी */
    /** @return list<string> */
    private function statusValues(string $status): array
    {
        return in_array($status, ['closed', 'resolved'], true) ? ['closed', 'resolved'] : [$status];
    }

    /** @param  Builder<Conversation>  $q */
    private function filterAssigned(Builder $q, string $assigned, User $user): void
    {
        match ($assigned) {
            'me' => $q->whereIn('assigned_agent_id', Agent::query()->where('user_id', $user->getKey())->select('id')),
            'unassigned' => $q->whereNull('assigned_agent_id'),
            default => $q->whereIn('assigned_agent_id', Agent::query()->whereIn('user_id', User::query()->where('ulid', $assigned)->select('id'))->select('id')),
        };
    }

    /**
     * Assign किए जा सकने वाले: इस workspace के active members जिनके पास inbox देखने की permission है।
     *
     * @return list<array{id: string, name: string, scope: string}>
     */
    private function assignableMembers(): array
    {
        $tenantId = app(CurrentTenant::class)->id();

        return TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('status', TenantUserStatus::Active)
            ->with(['user:id,ulid,name,status', 'role.permissions:id,name'])
            ->get()
            ->filter(fn (TenantUser $m) => $m->user && $m->user->status === UserStatus::Active)
            ->map(function (TenantUser $m) {
                $perms = $m->role?->permissions->pluck('name') ?? collect();

                return $perms->contains('inbox.view_all') || $perms->contains('inbox.view_assigned')
                    ? ['id' => $m->user->ulid, 'name' => $m->user->name, 'scope' => $perms->contains('inbox.view_all') ? 'all' : 'assigned']
                    : null;
            })
            ->filter()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /** Browser को किन private channels पर सुनना है (permission के हिसाब से) */
    /** @return array<string, mixed> */
    private function realtime(User $user): array
    {
        $tenantUlid = (string) app(CurrentTenant::class)->get()?->ulid;
        $reverb = config('broadcasting.connections.reverb');

        return [
            'enabled' => config('broadcasting.default') === 'reverb' && filled($reverb['key'] ?? null),
            'channels' => $this->permissions()->has($user, 'inbox.view_all')
                ? [InboxChannels::all($tenantUlid)]
                : [InboxChannels::user($tenantUlid, $user->ulid)],
            // Public app key (secret नहीं) — browser WebSocket connection के लिए
            'key' => $reverb['key'] ?? null,
            'host' => $reverb['options']['host'] ?? null,
            'port' => (int) ($reverb['options']['port'] ?? 443),
            'scheme' => $reverb['options']['scheme'] ?? 'https',
        ];
    }

    /** Customer profile side panel — जितना user की permission अनुमति दे */
    /** @return array<string, mixed> */
    private function profile(Conversation $conv, User $user): array
    {
        $contact = Contact::query()->find($conv->contact_id);
        if (! $contact) {
            return ['can_view_contact' => false];
        }
        $canView = Gate::forUser($user)->allows('view', $contact);
        $leads = $canView
            ? Lead::query()->where('contact_id', $contact->id)->latest('id')->limit(5)->get()->filter(fn (Lead $l) => Gate::forUser($user)->allows('view', $l))
            : collect();

        return [
            'can_view_contact' => $canView,
            'name' => $contact->name,
            'phone' => $contact->phone,
            'opt_in_status' => $contact->opt_in_status?->value,
            'email' => $canView ? $contact->email : null,
            'company' => $canView ? $contact->company : null,
            'address' => $canView ? $contact->address : null,
            'source' => $canView ? $contact->source : null,
            'customer_since' => $canView ? $contact->created_at?->toIso8601String() : null,
            'last_message_at' => $contact->last_message_at?->toIso8601String(),
            'conversations' => Conversation::query()->where('contact_id', $contact->id)->count(),
            'leads' => $leads->map(fn (Lead $l) => [
                'id' => $l->ulid,
                'name' => $l->name,
                'status' => $l->status?->value ?? $l->status,
                'value' => $l->value,
                'currency' => $l->currency,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function note(ConversationNote $n): array
    {
        return [
            'id' => $n->ulid,
            'body' => $n->body,
            'author' => $n->author ? ['id' => $n->author->ulid, 'name' => $n->author->name] : null,
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
