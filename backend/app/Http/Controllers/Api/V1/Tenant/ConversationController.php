<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\ConversationResource;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/conversations — सिर्फ़ current tenant की chats।
 * Agent (inbox.view_assigned) को सिर्फ़ अपनी assigned chats दिखती हैं।
 */
class ConversationController extends Controller
{
    private const RELATIONS = ['contact', 'whatsappNumber', 'assignedAgent'];

    public function index(Request $request, TenantPermissions $permissions): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Conversation::class);

        /** @var User $user */
        $user = $request->user();

        $conversations = Conversation::query()
            ->with(self::RELATIONS)
            ->unless($permissions->has($user, 'inbox.view_all'), fn ($q) => $q->whereIn(
                'assigned_agent_id',
                Agent::query()->where('user_id', $user->getKey())->select('id'),
            ))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('last_message_at')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return ConversationResource::collection($conversations);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        Gate::authorize('view', $conversation);

        return new ConversationResource($conversation->load(self::RELATIONS));
    }
}
