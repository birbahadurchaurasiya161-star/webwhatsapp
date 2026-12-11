<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Automation का एक चलना (log) — unique(automation_id, dedupe_key) duplicate trigger रोकता है */
#[Fillable([
    'tenant_id', 'automation_id', 'trigger', 'dedupe_key', 'conversation_id', 'contact_id', 'lead_id', 'message_id',
    'status', 'reason', 'results', 'created_at',
])]
class AutomationRun extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['results' => 'array'];
    }

    /**
     * Results → run status + reason। 'info' (flow में condition का रास्ता) गिना नहीं जाता;
     * 'waiting' = flow wait node पर रुका है (बाद में आगे चलेगा)।
     *
     * @param  list<array<string, mixed>>  $results
     * @return array{0: string, 1: ?string}
     */
    public static function summarize(array $results): array
    {
        $all = array_column($results, 'status');
        $waiting = in_array('waiting', $all, true);
        $statuses = array_values(array_diff($all, ['info', 'waiting']));
        $status = match (true) {
            $statuses === [] => $waiting ? 'waiting' : 'skipped',
            ! array_diff($statuses, ['done']) => $waiting ? 'waiting' : 'succeeded',
            in_array('done', $statuses, true) => 'partial',
            in_array('failed', $statuses, true) => 'failed',
            default => $waiting ? 'waiting' : 'skipped',
        };
        $problem = collect($results)->first(fn ($r) => ! in_array($r['status'] ?? '', ['done', 'info', 'waiting'], true));
        $reason = match (true) {
            $status === 'succeeded' => null,
            $problem !== null => (string) ($problem['detail'] ?? ''),
            $status === 'waiting' => (string) (collect($results)->firstWhere('status', 'waiting')['detail'] ?? ''),
            default => 'No action ran on this path of the flow.',
        };

        return [$status, $reason === null ? null : mb_strimwidth($reason, 0, 500, '…')];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class)->withTrashed();
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }
}
