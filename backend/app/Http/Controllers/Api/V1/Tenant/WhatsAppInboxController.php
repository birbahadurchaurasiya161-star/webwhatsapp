<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\WhatsAppMessagingService;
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
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Conversation::class);
        /** @var User $user */
        $user = $request->user();
        $filters = $request->validate([
            'number' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:open,pending,resolved,closed'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $page = $this->visible($user)
            ->with(['contact:id,ulid,name,phone,opt_in_status', 'whatsappNumber' => fn ($q) => $q->withTrashed()->select('id', 'display_phone_number', 'verified_name', 'deleted_at')])
            ->when($filters['number'] ?? null, fn ($q, $id) => $q->where('whatsapp_number_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, function ($q, $s) {
                $like = '%'.addcslashes($s, '%_\\').'%';
                $q->whereHas('contact', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (Conversation $c) => $this->summary($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'abilities' => $this->abilities($user),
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
        }

        return response()->json([
            'data' => [
                ...$this->summary($conv),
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
        $data = $request->validate(['status' => ['required', 'in:open,resolved']]);

        $conv->forceFill([
            'status' => ConversationStatus::from($data['status']),
            'resolved_at' => $data['status'] === 'resolved' ? now() : null,
        ])->save();

        return response()->json(['message' => $data['status'] === 'resolved' ? 'Conversation resolved.' : 'Conversation reopened.', 'data' => $this->summary($conv)]);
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
            'status' => $c->status?->value,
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
        ];
    }
}
