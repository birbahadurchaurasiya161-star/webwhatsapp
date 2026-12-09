<?php

namespace App\Support\Inbox;

use App\Events\InboxUpdated;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Inbox events → Reverb। Transaction commit के बाद ही (rollback वाला बदलाव न दिखे)।
 * WebSocket server बंद हो तो भी messaging नहीं रुकती (error सिर्फ़ report)।
 */
class InboxBroadcaster
{
    /** @param  list<int|null>  $alsoAgentIds  पुराने assignee को भी बताओ (chat उसकी list से हटे) */
    public function conversation(Conversation $conversation, string $type, ?int $messageId = null, array $alsoAgentIds = []): void
    {
        $tenantUlid = Tenant::query()->whereKey($conversation->tenant_id)->value('ulid');
        if (! $tenantUlid) {
            return;
        }

        $agentIds = array_values(array_filter(array_unique([$conversation->assigned_agent_id, ...$alsoAgentIds])));
        $userUlids = $agentIds
            ? User::query()->whereIn('id', Agent::withoutTenantScope()->where('tenant_id', $conversation->tenant_id)->whereIn('id', $agentIds)->select('user_id'))->pluck('ulid')->all()
            : [];

        $channels = [InboxChannels::all($tenantUlid), ...array_map(fn ($u) => InboxChannels::user($tenantUlid, $u), $userUlids)];
        $event = new InboxUpdated($channels, $type, $conversation->ulid, $messageId);

        DB::afterCommit(function () use ($event): void {
            rescue(function () use ($event): void {
                broadcast($event);
            }, report: true);
        });
    }
}
