<?php

namespace App\Services\Leads;

use App\Enums\ContactActivityType;
use App\Enums\LeadActivityType;
use App\Enums\LeadStatus;
use App\Jobs\RunAutomations;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadNote;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lead के सारे बदलाव यहीं से — हर बदलाव timeline (lead_activities) में दर्ज होता है।
 * सब current tenant के अंदर: Lead, LeadNote, LeadActivity, Contact सब BelongsToTenant हैं।
 */
class LeadService
{
    /** "Updated" activity में दिखने वाले fields (status / assign / follow-up की अपनी activity है) */
    private const DETAIL_FIELDS = ['name', 'phone', 'email', 'company', 'requirement', 'value', 'lead_source_id', 'utm_source', 'utm_medium', 'utm_campaign', 'expected_close_date', 'lost_reason'];

    public function __construct(private readonly ContactService $contacts) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  User|null  $by  null = system (Facebook Lead Ads webhook आदि)
     */
    public function create(array $data, ?User $by): Lead
    {
        // Source नहीं चुना पर utm_source है (fb / google / ig …) → वही source अपने-आप
        if (empty($data['lead_source_id']) && ! empty($data['utm_source'])) {
            $data['lead_source_id'] = LeadSource::matchUtm($data['utm_source'])?->getKey();
        }

        return DB::transaction(function () use ($data, $by): Lead {
            $lead = Lead::create([
                'status' => LeadStatus::New,
                'currency' => 'INR',
                ...$data,
                'created_by' => $by?->getKey(),
            ]);

            $this->log($lead, $by, LeadActivityType::Created, 'Lead created');
            if ($lead->assigned_user_id) {
                $this->log($lead, $by, LeadActivityType::Assigned, 'Assigned to '.$this->userName($lead->assigned_user_id));
            }
            if ($lead->follow_up_at) {
                $this->log($lead, $by, LeadActivityType::FollowUpSet, 'Follow-up set for '.$this->when($lead->follow_up_at));
            }

            // Lead automations (assignment / welcome template / reminder) — commit के बाद queue में
            RunAutomations::dispatch($lead->tenant_id, 'lead', $lead->id)->afterCommit();

            return $lead;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Lead $lead, array $data, ?User $by): Lead
    {
        return DB::transaction(function () use ($lead, $data, $by): Lead {
            $lead->fill($data);

            $statusChanged = $lead->isDirty('status');
            $oldStatus = $lead->getOriginal('status');
            $assignChanged = $lead->isDirty('assigned_user_id');
            $followUpChanged = $lead->isDirty('follow_up_at') || $lead->isDirty('reminder_at');
            $details = $this->diff($lead, self::DETAIL_FIELDS);

            $lead->save();

            // कम ज़रूरी पहले, status आख़िर में — timeline (नया पहले) में status सबसे ऊपर दिखे
            if ($details !== []) {
                $this->log($lead, $by, LeadActivityType::Updated, 'Lead details updated', $details);
            }
            if ($followUpChanged) {
                $this->log($lead, $by, LeadActivityType::FollowUpSet, $lead->follow_up_at
                    ? 'Follow-up set for '.$this->when($lead->follow_up_at)
                    : 'Follow-up removed');
            }
            if ($assignChanged) {
                $this->log($lead, $by, LeadActivityType::Assigned, $lead->assigned_user_id
                    ? 'Assigned to '.$this->userName($lead->assigned_user_id)
                    : 'Unassigned');
            }
            if ($statusChanged) {
                $from = $oldStatus instanceof LeadStatus ? $oldStatus->label() : ucfirst((string) $oldStatus);
                $this->log($lead, $by, LeadActivityType::StatusChanged, "Status changed from {$from} to {$lead->status->label()}", [
                    'status' => ['old' => $oldStatus instanceof LeadStatus ? $oldStatus->value : $oldStatus, 'new' => $lead->status->value],
                ]);
            }

            return $lead;
        });
    }

    public function delete(Lead $lead, User $by): void
    {
        DB::transaction(function () use ($lead, $by): void {
            $lead->delete();
            $this->log($lead, $by, LeadActivityType::Deleted, 'Lead deleted');
        });
    }

    public function addNote(Lead $lead, string $body, User $by): LeadNote
    {
        return DB::transaction(function () use ($lead, $body, $by): LeadNote {
            $note = LeadNote::create([
                'tenant_id' => $lead->tenant_id,
                'lead_id' => $lead->getKey(),
                'user_id' => $by->getKey(),
                'body' => $body,
            ]);
            $this->log($lead, $by, LeadActivityType::NoteAdded, 'Note added', ['note' => ['old' => null, 'new' => mb_strimwidth($body, 0, 200, '…')]]);

            return $note;
        });
    }

    /**
     * Lead → Contact (या Customer)।
     *  - Lead पहले से contact से जुड़ी हो तो वही contact
     *  - वरना उसी mobile का contact (deleted भी — restore होता है); न हो तो नया contact
     *  - Contact के खाली fields lead से भरते हैं (मौजूदा data नहीं बदलता)
     *  - Customer: lead status = Converted, contact.customer_since = अभी
     */
    public function convert(Lead $lead, string $as, User $by): Lead
    {
        if (! $lead->phone && ! $lead->contact_id) {
            throw ValidationException::withMessages(['phone' => 'Add a mobile number to the lead before converting it.']);
        }

        return DB::transaction(function () use ($lead, $as, $by): Lead {
            $contact = $lead->contact_id
                ? Contact::query()->find($lead->contact_id)
                : Contact::query()->where('phone', $lead->phone)->first();

            if ($contact) {
                $fill = [];
                foreach (['name', 'company'] as $field) {
                    if (! $contact->{$field} && $lead->{$field}) {
                        $fill[$field] = $lead->{$field};
                    }
                }
                // Email किसी दूसरे contact का हो तो नहीं भरते (duplicate email नहीं)
                if (! $contact->email && $lead->email && ! Contact::query()->where('email', $lead->email)->exists()) {
                    $fill['email'] = $lead->email;
                }
                if ($fill !== []) {
                    $this->contacts->update($contact, $fill, $by, 'Details added from lead');
                }
            } else {
                $emailFree = $lead->email && ! Contact::query()->where('email', $lead->email)->exists();
                $contact = $this->contacts->create([
                    'name' => $lead->name,
                    'phone' => $lead->phone,
                    'email' => $emailFree ? $lead->email : null,
                    'company' => $lead->company,
                    'source' => 'lead',
                ], $by);
            }

            $isCustomer = $as === 'customer';
            if ($isCustomer && ! $contact->customer_since) {
                $contact->forceFill(['customer_since' => now()])->save();
            }
            $this->contacts->log($contact, $by, ContactActivityType::LeadConverted, $isCustomer
                ? 'Became a customer from a lead'
                : 'Linked to a lead');

            $lead->contact_id = $contact->getKey();
            if ($isCustomer && $lead->status !== LeadStatus::Converted) {
                $this->update($lead, ['status' => LeadStatus::Converted], $by);
            } else {
                $lead->save();
            }

            $this->log($lead, $by, LeadActivityType::Converted, $isCustomer
                ? 'Converted to customer'
                : 'Converted to contact', ['contact' => ['old' => null, 'new' => $contact->name ?: $contact->phone]]);

            return $lead->refresh();
        });
    }

    public function reminderSent(Lead $lead, ?User $to): void
    {
        $lead->forceFill(['reminder_sent_at' => now()])->saveQuietly();
        $this->log($lead, null, LeadActivityType::ReminderSent, $to
            ? "Follow-up reminder sent to {$to->name}"
            : 'Follow-up reminder due (nobody to notify)');
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function diff(Lead $lead, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            if ($lead->isDirty($field)) {
                $old = $lead->getOriginal($field);
                $new = $lead->getAttribute($field);
                if ($field === 'lead_source_id') {
                    [$old, $new] = [$this->sourceName($old), $this->sourceName($new)];
                    $field = 'source';
                }
                $changes[$field] = ['old' => $this->plain($old), 'new' => $this->plain($new)];
            }
        }

        return $changes;
    }

    private function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => $value,
        };
    }

    private function when(DateTimeInterface $at): string
    {
        $tz = $this->currentTimezone();

        return CarbonImmutable::instance($at)->setTimezone($tz)->format('d M Y, h:i A');
    }

    private function currentTimezone(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
    }

    private function userName(?int $id): string
    {
        return $id ? (string) User::query()->whereKey($id)->value('name') : '—';
    }

    private function sourceName(mixed $id): ?string
    {
        return $id ? LeadSource::query()->whereKey($id)->value('name') : null;
    }

    /** @param  array<string, mixed>|null  $changes */
    public function log(Lead $lead, ?User $by, LeadActivityType $type, string $description, ?array $changes = null): void
    {
        LeadActivity::create([
            'tenant_id' => $lead->tenant_id,
            'lead_id' => $lead->getKey(),
            'user_id' => $by?->getKey(),
            'type' => $type,
            'description' => $description,
            'changes' => $changes,
        ]);
    }
}
