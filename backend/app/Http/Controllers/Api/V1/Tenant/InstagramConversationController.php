<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use App\Models\User;
use App\Rules\ActiveTenantMember;
use App\Services\Instagram\InstagramMessagingService;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Instagram DMs (inbox permissions):
 *  inbox.view_all → सारी conversations; inbox.view_assigned → सिर्फ़ मुझे assigned; inbox.reply → जवाब; inbox.assign → assign।
 *
 *  GET   /instagram/conversations                       ?account=&status=open|closed&search=&page=
 *  GET   /instagram/conversations/{conversation}        ?before={message id}  (messages, नए → पुराने 50)
 *  POST  /instagram/conversations/{conversation}/messages  {text}
 *  PATCH /instagram/conversations/{conversation}        {status?, assigned_user_id?}
 *
 * जो conversation दिखनी नहीं चाहिए → 404 (दूसरे workspace या दूसरे agent की)।
 */
class InstagramConversationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorizeView($user);
        $filters = $request->validate([
            'account' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:open,closed'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $page = InstagramConversation::query()
            ->visibleTo($user)
            ->with(['account:id,username', 'assignee:id,ulid,name', 'lead:id,ulid,name,status'])
            ->when($filters['account'] ?? null, fn ($q, $id) => $q->where('instagram_account_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('username', 'like', '%'.addcslashes(ltrim($s, '@'), '%_\\').'%')))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (InstagramConversation $c) => $this->summary($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'abilities' => $this->abilities($user),
            ],
        ]);
    }

    public function show(Request $request, InstagramConversation $conversation): JsonResponse
    {
        $this->authorizeVisible($request->user(), $conversation);
        $before = $request->integer('before') ?: null;

        $messages = $conversation->messages()
            ->with('sender:id,name')
            ->when($before, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        if (! $before && $conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }

        return response()->json([
            'data' => [
                ...$this->summary($conversation->load(['account:id,username,status', 'assignee:id,ulid,name', 'lead:id,ulid,name,status', 'contact:id,ulid,name'])),
                'messages' => $messages->map(fn (InstagramMessage $m) => $this->message($m)),
                'has_more' => $messages->count() === 50,
            ],
            'meta' => ['abilities' => $this->abilities($request->user())],
        ]);
    }

    public function reply(Request $request, InstagramConversation $conversation, InstagramMessagingService $messaging): JsonResponse
    {
        $this->authorizeVisible($request->user(), $conversation);
        abort_unless(app(TenantPermissions::class)->has($request->user(), 'inbox.reply'), 403, 'You do not have permission to reply to conversations.');
        $data = $request->validate(['text' => ['required', 'string', 'max:1000']]);

        $message = $messaging->send($conversation, trim($data['text']), $request->user());

        return response()->json(['message' => 'Sending…', 'data' => $this->message($message->load('sender:id,name'))], 202);
    }

    public function update(Request $request, InstagramConversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeVisible($user, $conversation);
        $permissions = app(TenantPermissions::class);
        $data = $request->validate([
            'status' => ['sometimes', 'in:open,closed'],
            'assigned_user_id' => ['sometimes', 'nullable', 'string', new ActiveTenantMember],
        ]);

        if (array_key_exists('status', $data)) {
            abort_unless($permissions->has($user, 'inbox.reply'), 403, 'You do not have permission to update conversations.');
        }
        if (array_key_exists('assigned_user_id', $data)) {
            abort_unless($permissions->has($user, 'inbox.assign'), 403, 'You do not have permission to assign conversations.');
            $data['assigned_user_id'] = $data['assigned_user_id'] ? User::query()->where('ulid', $data['assigned_user_id'])->value('id') : null;
        }
        $conversation->fill($data)->save();

        return response()->json(['message' => 'Conversation updated.', 'data' => $this->summary($conversation->fresh(['account:id,username', 'assignee:id,ulid,name', 'lead:id,ulid,name,status']))]);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array<string, mixed> */
    private function summary(InstagramConversation $c): array
    {
        return [
            'id' => $c->ulid,
            'name' => $c->displayName(),
            'username' => $c->username,
            'account' => $c->account ? ['id' => $c->account->id, 'username' => $c->account->username] : null,
            'status' => $c->status,
            'assigned_user' => $c->assignee ? ['id' => $c->assignee->ulid, 'name' => $c->assignee->name] : null,
            'lead' => $c->lead ? ['id' => $c->lead->ulid, 'name' => $c->lead->name, 'status' => $c->lead->status?->value] : null,
            'contact' => $c->relationLoaded('contact') && $c->contact ? ['id' => $c->contact->ulid, 'name' => $c->contact->name] : null,
            'referral' => $c->referral,
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'last_message_preview' => $c->last_message_preview,
            'unread_count' => $c->unread_count,
            'can_reply' => $c->canReply(),
            'window_expires_at' => $c->windowExpiresAt()?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function message(InstagramMessage $m): array
    {
        return [
            'id' => $m->id,
            'direction' => $m->direction,
            'type' => $m->type,
            'body' => $m->body,
            'attachments' => $m->attachments ?? [],
            'reactions' => $m->reactions,
            'is_deleted' => $m->is_deleted,
            'status' => $m->status,
            'error' => $m->error,
            'sent_by' => $m->sender?->name,
            'sent_at' => ($m->sent_at ?? $m->created_at)?->toIso8601String(),
        ];
    }

    /** @return array<string, bool> */
    private function abilities(User $user): array
    {
        $p = app(TenantPermissions::class);

        return [
            'reply' => $p->has($user, 'inbox.reply'),
            'assign' => $p->has($user, 'inbox.assign'),
            'view_all' => $p->has($user, 'inbox.view_all'),
        ];
    }

    private function authorizeView(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->hasAny($user, 'inbox.view_all', 'inbox.view_assigned'), 403, 'You do not have permission to view conversations.');
    }

    private function authorizeVisible(User $user, InstagramConversation $conversation): void
    {
        $this->authorizeView($user);
        abort_unless(InstagramConversation::query()->visibleTo($user)->whereKey($conversation->getKey())->exists(), 404);
    }
}
