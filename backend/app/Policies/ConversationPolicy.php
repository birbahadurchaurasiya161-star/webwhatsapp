<?php

namespace App\Policies;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Conversations:
 *  - inbox.view_all      → tenant की सारी chats (owner, admin, manager)
 *  - inbox.view_assigned → सिर्फ़ अपने को assign हुई chats (agent)
 */
class ConversationPolicy extends TenantPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->permissions->hasAny($user, 'inbox.view_all', 'inbox.view_assigned')
            ? Response::allow()
            : Response::deny('You do not have permission to perform this action.');
    }

    public function view(User $user, Conversation $record): Response
    {
        if (! $record->belongsToCurrentTenant()) {
            return Response::denyAsNotFound();
        }

        if ($this->permissions->has($user, 'inbox.view_all')) {
            return Response::allow();
        }

        // Agent: सिर्फ़ अपनी chat; दूसरे agent की chat → 404 (होने का भी पता न चले)
        if ($this->permissions->has($user, 'inbox.view_assigned')) {
            // (lazy loading से बचने के लिए सीधी query — Agent भी tenant-scoped है)
            $agentUserId = $record->assigned_agent_id
                ? Agent::query()->whereKey($record->assigned_agent_id)->value('user_id')
                : null;

            return $agentUserId === $user->getKey()
                ? Response::allow()
                : Response::denyAsNotFound();
        }

        return Response::deny('You do not have permission to perform this action.');
    }
}
