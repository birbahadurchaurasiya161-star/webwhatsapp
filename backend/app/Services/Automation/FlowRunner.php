<?php

namespace App\Services\Automation;

use App\Enums\OptInStatus;
use App\Models\Automation;
use App\Models\AutomationFlowWait;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Billing\Entitlements;
use App\Services\WhatsApp\WhatsAppMessagingService;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Visual flow builder का executor (automations.definition_version = 2, automations.graph)।
 *
 *  trigger ─▶ action ─▶ condition ─yes─▶ action …
 *                               └─no──▶ wait (N मिनट) ─▶ action …
 *
 * - Action nodes वही AutomationActions::runOne चलाते हैं → वही WhatsApp policy guards
 *   (opt-out, 24-घंटे window, सिर्फ़ approved template, opt-in, प्रति घंटा सीमा)।
 * - Wait node पर run रुकता है (automation_flow_waits); automations:resume-waits उसे resume_at पर आगे बढ़ाता है।
 * - Graph save पर ही जाँचा जाता है (DAG, हर node जुड़ा, ports सही); यहाँ फिर भी MAX_STEPS से loop असंभव।
 */
class FlowRunner
{
    public const MAX_STEPS = 60;

    public const CONDITIONS = [
        'message_contains' => 'Message contains a keyword',
        'business_hours' => 'Business is open now',
        'opted_in' => 'Customer opted in to WhatsApp messages',
        'window_open' => '24-hour reply window is open',
    ];

    public function __construct(
        private readonly AutomationActions $actions,
        private readonly WhatsAppMessagingService $messaging,
    ) {}

    /** @return list<array<string, mixed>> */
    public function start(Automation $automation, AutomationContext $ctx, AutomationRun $run): array
    {
        $results = [];
        $this->walk($automation, $ctx, $run, self::next((array) $automation->graph, 'trigger', 'next'), $results);

        return $results;
    }

    /** Wait पूरा — current tenant context में बुलाएँ (command runAs करता है) */
    public function resume(AutomationFlowWait $wait): void
    {
        // Claim — दो workers / दोबारा चलने पर एक ही बार
        $claimed = AutomationFlowWait::query()->whereKey($wait->id)->where('status', 'waiting')
            ->update(['status' => 'resumed', 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        $run = AutomationRun::query()->find($wait->automation_run_id);
        if (! $run) {
            return;
        }

        $results = (array) $run->results;
        foreach ($results as $i => $r) {
            if (($r['node'] ?? null) === $wait->node_id && ($r['status'] ?? null) === 'waiting') {
                $results[$i]['status'] = 'info';
            }
        }

        $automation = Automation::query()->find($wait->automation_id);   // deleted (soft) → null
        $tenant = Tenant::query()->find($wait->tenant_id);
        $usable = $automation && $automation->is_active && $automation->definition_version >= 2
            && $tenant && app(Entitlements::class)->hasFeature($tenant, 'automation');
        $contact = $wait->contact_id ? Contact::query()->find($wait->contact_id) : null;

        if (! $usable) {
            $results[] = ['type' => 'wait', 'node' => $wait->node_id, 'status' => 'skipped', 'detail' => 'The automation was turned off or deleted while waiting, so the rest of the flow did not run.'];
        } elseif ($contact && $contact->opt_in_status === OptInStatus::OptedOut) {
            $results[] = ['type' => 'wait', 'node' => $wait->node_id, 'status' => 'skipped', 'detail' => 'The customer opted out while the flow was waiting — nothing more was sent.'];
        } else {
            $ctx = new AutomationContext(
                $automation->trigger,
                $wait->conversation_id ? Conversation::query()->with(['whatsappNumber' => fn ($q) => $q->withTrashed()->with('account')])->find($wait->conversation_id) : null,
                $contact,
                $wait->lead_id ? Lead::query()->find($wait->lead_id) : null,
                $wait->message_id ? Message::query()->find($wait->message_id) : null,
            );
            $this->walk($automation, $ctx, $run, self::next((array) $automation->graph, $wait->node_id, 'next'), $results);
        }

        [$status, $reason] = AutomationRun::summarize($results);
        $wasFailed = $run->status === 'failed';
        $run->forceFill(['status' => $status, 'reason' => $reason, 'results' => $results])->save();
        if ($automation && $status === 'failed' && ! $wasFailed) {
            Automation::query()->whereKey($automation->id)->increment('failures_count');
        }
    }

    /** @param  list<array<string, mixed>>  $results */
    private function walk(Automation $automation, AutomationContext $ctx, AutomationRun $run, ?string $nodeId, array &$results): void
    {
        $nodes = self::nodes((array) $automation->graph);
        $steps = 0;

        while ($nodeId !== null && $steps++ < self::MAX_STEPS) {
            $node = $nodes[$nodeId] ?? null;
            if (! $node) {
                return;
            }
            $config = (array) ($node['config'] ?? []);

            switch ($node['type'] ?? null) {
                case 'action':
                    $results[] = [...$this->actions->runOne($automation, $ctx, $config), 'node' => $nodeId];
                    $nodeId = self::next((array) $automation->graph, $nodeId, 'next');
                    break;

                case 'condition':
                    $yes = $this->evaluate($automation, $ctx, $config);
                    $label = self::CONDITIONS[$config['kind'] ?? ''] ?? 'Condition';
                    $results[] = ['type' => 'condition', 'node' => $nodeId, 'status' => 'info', 'detail' => $label.' → '.($yes ? 'Yes' : 'No')];
                    $nodeId = self::next((array) $automation->graph, $nodeId, $yes ? 'yes' : 'no');
                    break;

                case 'wait':
                    $next = self::next((array) $automation->graph, $nodeId, 'next');
                    if ($next === null) {
                        return;   // wait के बाद कुछ नहीं — रुकने का मतलब नहीं
                    }
                    $minutes = max(1, (int) ($config['minutes'] ?? 0));
                    $resumeAt = now()->addMinutes($minutes);
                    try {
                        AutomationFlowWait::create([
                            'tenant_id' => $automation->tenant_id,
                            'automation_id' => $automation->id,
                            'automation_run_id' => $run->id,
                            'node_id' => $nodeId,
                            'conversation_id' => $ctx->conversation?->id,
                            'contact_id' => $ctx->contact?->id,
                            'lead_id' => $ctx->lead?->id,
                            'message_id' => $ctx->message?->id,
                            'resume_at' => $resumeAt,
                        ]);
                    } catch (UniqueConstraintViolationException) {
                        return;
                    }
                    $results[] = ['type' => 'wait', 'node' => $nodeId, 'status' => 'waiting', 'detail' => 'Waiting '.self::duration($minutes).' before the next step.'];

                    return;

                default:
                    return;
            }
        }
    }

    private function evaluate(Automation $automation, AutomationContext $ctx, array $config): bool
    {
        return match ($config['kind'] ?? null) {
            'message_contains' => ($text = AutomationEngine::normalizeText($ctx->message?->body)) !== null
                && AutomationEngine::keywordMatches($config, $text),
            'business_hours' => BusinessHours::isOpen($config, (string) (Tenant::query()->whereKey($automation->tenant_id)->value('timezone') ?: 'UTC')),
            'opted_in' => $ctx->contact?->opt_in_status === OptInStatus::OptedIn,
            'window_open' => $ctx->conversation !== null && $this->messaging->windowOpen($ctx->conversation),
            default => false,
        };
    }

    // ───────────────────────── graph helpers ─────────────────────────

    /** @return array<string, array<string, mixed>> */
    public static function nodes(array $graph): array
    {
        $out = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $out[(string) ($node['id'] ?? '')] = (array) $node;
        }

        return $out;
    }

    public static function next(array $graph, string $from, string $port): ?string
    {
        foreach ((array) ($graph['edges'] ?? []) as $edge) {
            if (($edge['from'] ?? null) === $from && ($edge['port'] ?? 'next') === $port) {
                return (string) $edge['to'];
            }
        }

        return null;
    }

    public static function duration(int $minutes): string
    {
        return match (true) {
            $minutes % 1440 === 0 => ($minutes / 1440).' day'.($minutes === 1440 ? '' : 's'),
            $minutes % 60 === 0 => ($minutes / 60).' hour'.($minutes === 60 ? '' : 's'),
            default => $minutes.' minute'.($minutes === 1 ? '' : 's'),
        };
    }
}
