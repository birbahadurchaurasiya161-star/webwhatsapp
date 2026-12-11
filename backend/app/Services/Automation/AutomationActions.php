<?php

namespace App\Services\Automation;

use App\Enums\LeadStatus;
use App\Enums\MessageDirection;
use App\Enums\OptInStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Agent;
use App\Models\Automation;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Message;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Leads\LeadService;
use App\Services\WhatsApp\WhatsAppMessagingService;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\Inbox\InboxBroadcaster;
use App\Support\Inbox\InboxMembers;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Automation actions चलाना। हर action का नतीजा: done | skipped | failed + साफ़ कारण (logs में)।
 *
 * WhatsApp policies:
 *  - opted-out contact को कभी कुछ नहीं;
 *  - free-form text सिर्फ़ 24-घंटे window में (customer ने लिखा हो);
 *  - window बाहर (business-initiated) सिर्फ़ Meta-approved template, और सिर्फ़ opted-in contact को;
 *  - एक chat में एक घंटे में MAX_PER_HOUR से ज़्यादा automated messages नहीं (loop / spam रोक)।
 */
class AutomationActions
{
    public const MAX_PER_HOUR = 5;

    public const TYPES = ['send_text', 'send_template', 'assign_conversation', 'create_lead', 'assign_lead', 'create_task'];

    public function __construct(
        private readonly WhatsAppMessagingService $messaging,
        private readonly WhatsAppTemplateService $templates,
        private readonly LeadService $leads,
        private readonly InboxBroadcaster $broadcaster,
    ) {}

    /**
     * @return list<array{type: string, status: string, detail: string}>
     */
    public function run(Automation $automation, AutomationContext $ctx): array
    {
        $results = [];
        foreach ((array) $automation->actions as $action) {
            $results[] = $this->runOne($automation, $ctx, (array) $action);
        }

        return $results;
    }

    /**
     * एक action (rule की list से या flow के action node से) — वही policy guards।
     *
     * @return array{type: string, status: string, detail: string}
     */
    public function runOne(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $type = (string) ($action['type'] ?? '');
        try {
            [$status, $detail] = match ($type) {
                'send_text' => $this->sendText($automation, $ctx, $action),
                'send_template' => $this->sendTemplate($automation, $ctx, $action),
                'assign_conversation' => $this->assignConversation($automation, $ctx, $action),
                'create_lead' => $this->createLead($automation, $ctx, $action),
                'assign_lead' => $this->assignLead($automation, $ctx, $action),
                'create_task' => $this->createTask($ctx, $action),
                default => ['failed', "Unknown action “{$type}”."],
            };
        } catch (ValidationException $e) {
            [$status, $detail] = ['failed', collect($e->errors())->flatten()->first() ?? $e->getMessage()];
        } catch (Throwable $e) {
            report($e);
            [$status, $detail] = ['failed', 'Unexpected error: '.mb_strimwidth($e->getMessage(), 0, 200, '…')];
        }

        return ['type' => $type, 'status' => $status, 'detail' => mb_strimwidth($detail, 0, 300, '…')];
    }

    // ───────────────────────── WhatsApp messages ─────────────────────────

    /** @return array{0: string, 1: string} */
    private function sendText(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $conv = $ctx->conversation;
        if (! $conv) {
            return ['skipped', 'There is no WhatsApp chat with this customer yet. Use an approved template instead.'];
        }
        if ($reason = $this->policyBlock($conv, $ctx)) {
            return ['skipped', $reason];
        }
        if (! $this->messaging->windowOpen($conv)) {
            return ['skipped', 'The 24-hour customer service window is closed, so a free-form message is not allowed. Use an approved template.'];
        }

        $text = trim($this->render((string) ($action['text'] ?? ''), $ctx));
        if ($text === '') {
            return ['failed', 'The message text is empty.'];
        }
        $message = $this->messaging->sendText($conv, null, mb_substr($text, 0, 4096), null, $this->meta($automation));

        return ['done', "Message queued (#{$message->id})."];
    }

    /** @return array{0: string, 1: string} */
    private function sendTemplate(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $template = WhatsappTemplate::query()->where('ulid', (string) ($action['template_id'] ?? ''))->first();
        if (! $template) {
            return ['failed', 'The template no longer exists. Edit this automation and choose another template.'];
        }
        if (strtoupper((string) $template->status) !== 'APPROVED') {
            return ['skipped', "Template “{$template->name}” is ".strtolower((string) $template->status).' — only Meta-approved templates are sent.'];
        }
        $described = $this->templates->describe($template);
        if (in_array($described['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true)) {
            return ['skipped', 'Templates with a media header cannot be sent by automations yet.'];
        }
        if (! $described['sendable']) {
            return ['skipped', $described['unsupported_reason'] ?? 'This template cannot be sent.'];
        }

        $contact = $ctx->contact;
        if (! $contact) {
            return ['skipped', 'There is no contact to message.'];
        }

        $values = [
            'header_text' => isset($action['variables']['header_text']) ? $this->render((string) $action['variables']['header_text'], $ctx) : null,
            'body' => array_map(fn ($v) => $this->render((string) $v, $ctx), array_values((array) ($action['variables']['body'] ?? []))),
            'buttons' => array_map(fn ($v) => $this->render((string) $v, $ctx), (array) ($action['variables']['buttons'] ?? [])),
        ];

        $conv = $ctx->conversation;
        if ($conv && $conv->whatsappNumber?->whatsapp_account_id !== $template->whatsapp_account_id) {
            return ['skipped', 'The template belongs to a different WhatsApp Business Account than this chat’s number.'];
        }
        $businessInitiated = ! $conv || ! $this->messaging->windowOpen($conv);
        if ($conv && ($reason = $this->policyBlock($conv, $ctx))) {
            return ['skipped', $reason];
        }
        if ($contact->opt_in_status === OptInStatus::OptedOut) {
            return ['skipped', 'The customer opted out of WhatsApp messages.'];
        }
        // Business-initiated (window बाहर / नई chat) → साफ़ opt-in ज़रूरी (WhatsApp Business Messaging Policy)
        if ($businessInitiated && $contact->opt_in_status !== OptInStatus::OptedIn) {
            return ['skipped', 'The customer has not opted in to WhatsApp messages, so a business-initiated template is not sent.'];
        }

        if ($conv) {
            $message = $this->messaging->sendTemplate($conv, null, $template, $values, null, $this->meta($automation));
        } else {
            $number = WhatsappNumber::query()->where('whatsapp_account_id', $template->whatsapp_account_id)->orderByDesc('is_default')->orderBy('id')->first();
            if (! $number) {
                return ['skipped', 'No WhatsApp number is connected for this template’s account.'];
            }
            $probe = new Conversation(['whatsapp_number_id' => $number->id]);
            $probe->setRelation('whatsappNumber', $number->load('account'))->setRelation('contact', $contact);
            if ($reason = $this->messaging->blockedReason($probe, template: true)) {
                return ['skipped', $reason];
            }
            $message = $this->messaging->startWithTemplate($contact, $number, null, $template, $values, null, $this->meta($automation));
            $ctx->conversation = $message->conversation;
        }

        return ['done', "Template “{$template->name}” queued (#{$message->id})."];
    }

    /** Opt-out + per-chat rate limit */
    private function policyBlock(Conversation $conv, AutomationContext $ctx): ?string
    {
        if ($ctx->contact?->opt_in_status === OptInStatus::OptedOut) {
            return 'The customer opted out of WhatsApp messages.';
        }
        // Number / account / Meta config — वरना message queue होकर fail ही होता
        if ($reason = $this->messaging->blockedReason($conv, template: true)) {
            return $reason;
        }
        $recent = Message::query()->where('conversation_id', $conv->id)
            ->where('direction', MessageDirection::Outbound)
            ->whereNull('sent_by_user_id')
            ->where('created_at', '>=', now()->subHour())
            ->count();
        if ($recent >= self::MAX_PER_HOUR) {
            return 'Safety limit reached: '.self::MAX_PER_HOUR.' automated messages to this chat in the last hour.';
        }

        return null;
    }

    // ───────────────────────── Assignment / leads / tasks ─────────────────────────

    /** @return array{0: string, 1: string} */
    private function assignConversation(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $conv = $ctx->conversation;
        if (! $conv) {
            return ['skipped', 'There is no chat to assign.'];
        }
        if (($action['only_if_unassigned'] ?? true) && $conv->assigned_agent_id) {
            return ['skipped', 'The chat is already assigned.'];
        }
        $member = $this->pickMember($automation, (array) ($action['user_ids'] ?? []), 'conversation', inboxOnly: true);
        if (! $member) {
            return ['skipped', 'None of the chosen teammates is active with inbox access.'];
        }

        $agent = Agent::query()->firstOrCreate(
            ['user_id' => $member['user_id']],
            ['tenant_id' => $conv->tenant_id, 'display_name' => $member['name'], 'availability' => 'offline', 'is_active' => true],
        );
        $previous = $conv->assigned_agent_id;
        $conv->forceFill(['assigned_agent_id' => $agent->id])->save();
        $this->broadcaster->conversation($conv, 'conversation.assigned', null, [$previous]);

        return ['done', "Chat assigned to {$member['name']}."];
    }

    /** @return array{0: string, 1: string} */
    private function createLead(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $contact = $ctx->contact;
        if (! $contact) {
            return ['skipped', 'There is no contact to create a lead for.'];
        }
        $open = Lead::query()->where('contact_id', $contact->id)->whereIn('status', LeadStatus::openValues())->latest('id')->first();
        if ($open) {
            $ctx->lead = $open;

            return ['skipped', 'The customer already has an open lead.'];
        }

        $member = ! empty($action['user_ids']) ? $this->pickMember($automation, (array) $action['user_ids'], 'lead', inboxOnly: false) : null;
        $lead = $this->leads->create(array_filter([
            'contact_id' => $contact->id,
            'name' => $contact->name ?: $contact->phone,
            'phone' => $contact->phone,
            'email' => $contact->email,
            'lead_source_id' => LeadSource::matchUtm('whatsapp')?->getKey(),
            'requirement' => $ctx->message?->body ? mb_strimwidth((string) $ctx->message->body, 0, 1000, '…') : null,
            'assigned_user_id' => $member['user_id'] ?? null,
        ], fn ($v) => $v !== null), null);
        $ctx->lead = $lead;

        return ['done', 'Lead created'.($member ? " and assigned to {$member['name']}" : '').'.'];
    }

    /** @return array{0: string, 1: string} */
    private function assignLead(Automation $automation, AutomationContext $ctx, array $action): array
    {
        $lead = $ctx->lead ?? ($ctx->contact ? Lead::query()->where('contact_id', $ctx->contact->id)->whereIn('status', LeadStatus::openValues())->latest('id')->first() : null);
        if (! $lead) {
            return ['skipped', 'There is no open lead to assign.'];
        }
        if (($action['only_if_unassigned'] ?? true) && $lead->assigned_user_id) {
            return ['skipped', 'The lead is already assigned.'];
        }
        $member = $this->pickMember($automation, (array) ($action['user_ids'] ?? []), 'lead', inboxOnly: false);
        if (! $member) {
            return ['skipped', 'None of the chosen teammates is active.'];
        }

        $this->leads->update($lead, ['assigned_user_id' => $member['user_id']], null);
        $ctx->lead = $lead->fresh();

        return ['done', "Lead assigned to {$member['name']}."];
    }

    /** @return array{0: string, 1: string} */
    private function createTask(AutomationContext $ctx, array $action): array
    {
        $assignee = match ($action['assign_to'] ?? 'chat_assignee') {
            'user' => collect(InboxMembers::active(false))->firstWhere('id', (string) ($action['user_id'] ?? ''))['user_id'] ?? null,
            'lead_owner' => $ctx->lead?->assigned_user_id,
            default => $ctx->conversation?->assigned_agent_id
                ? Agent::query()->whereKey($ctx->conversation->assigned_agent_id)->value('user_id')
                : ($ctx->lead?->assigned_user_id),
        };
        $due = now()->addMinutes(max(0, (int) ($action['due_in_minutes'] ?? 60)));

        $task = Task::create([
            'tenant_id' => app(CurrentTenant::class)->id(),
            'title' => mb_substr($this->render((string) ($action['title'] ?? 'Follow up with {{contact.name}}'), $ctx), 0, 200),
            'description' => 'Created by automation'.($ctx->conversation ? ' from a WhatsApp chat' : '').'.',
            'contact_id' => $ctx->contact?->id,
            'lead_id' => $ctx->lead?->id,
            'assigned_user_id' => $assignee,
            'priority' => TaskPriority::tryFrom((string) ($action['priority'] ?? '')) ?? TaskPriority::Medium,
            'status' => TaskStatus::Pending,
            'due_at' => $due,
            'reminder_at' => $due,   // tasks:send-reminders उस समय assignee को याद दिलाता है
        ]);

        return ['done', 'Reminder task created'.($assignee ? '' : ' (unassigned — no chat or lead owner yet)').", due {$due->toDayDateTimeString()}."];
    }

    // ───────────────────────── helpers ─────────────────────────

    /**
     * Round-robin: चुने हुए members में बारी-बारी (automation.state में cursor, lock के साथ)।
     *
     * @param  list<string>  $userUlids
     * @return array{id: string, user_id: int, name: string, scope: string}|null
     */
    private function pickMember(Automation $automation, array $userUlids, string $key, bool $inboxOnly): ?array
    {
        $eligible = array_values(array_filter(InboxMembers::active($inboxOnly), fn ($m) => in_array($m['id'], $userUlids, true)));
        if (! $eligible) {
            return null;
        }

        return DB::transaction(function () use ($automation, $eligible, $key) {
            $locked = Automation::query()->whereKey($automation->id)->lockForUpdate()->first();
            $state = (array) ($locked->state ?? []);
            $index = ((int) ($state["rr_{$key}"] ?? -1) + 1) % count($eligible);
            $state["rr_{$key}"] = $index;
            $locked->forceFill(['state' => $state])->save();

            return $eligible[$index];
        });
    }

    /** {{contact.name}}, {{contact.first_name}}, {{contact.phone}}, {{business.name}}, {{lead.name}} */
    public function render(string $text, AutomationContext $ctx): string
    {
        $name = trim((string) ($ctx->contact?->name ?? ''));
        $map = [
            'contact.name' => $name !== '' ? $name : 'there',
            'contact.first_name' => $name !== '' ? explode(' ', $name)[0] : 'there',
            'contact.phone' => (string) ($ctx->contact?->phone ?? ''),
            'business.name' => (string) (Tenant::query()->whereKey(app(CurrentTenant::class)->id())->value('name') ?? ''),
            'lead.name' => (string) ($ctx->lead?->name ?? $name),
        ];

        return (string) preg_replace_callback('/\{\{\s*([a-z_]+\.[a-z_]+)\s*\}\}/', fn ($m) => $map[$m[1]] ?? $m[0], $text);
    }

    /** @return array<string, mixed> message payload में — inbox दिखाता है "Automation: …" */
    private function meta(Automation $automation): array
    {
        return ['automation' => ['id' => $automation->ulid, 'name' => $automation->name]];
    }
}
