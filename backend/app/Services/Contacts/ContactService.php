<?php

namespace App\Services\Contacts;

use App\Enums\ContactActivityType;
use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Contact बनाना / बदलना / हटाना — हर बदलाव के साथ activity history (form और CSV import दोनों यहीं से)।
 * सब कुछ current tenant के अंदर: Contact और ContactActivity दोनों BelongsToTenant हैं।
 */
class ContactService
{
    /** इन fields के बदलाव timeline में (old → new) दिखते हैं */
    public const TRACKED = ['name', 'phone', 'email', 'company', 'address', 'opt_in_status', 'source', 'owner_user_id'];

    /**
     * नया contact। उसी phone का soft-deleted contact हो तो नया बनाने के बजाय उसे restore करते हैं
     * (DB में (tenant_id, phone) unique है, और पुरानी history भी बनी रहती है)।
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?User $by, ContactActivityType $type = ContactActivityType::Created): Contact
    {
        return DB::transaction(function () use ($data, $by, $type): Contact {
            $trashed = Contact::onlyTrashed()->where('phone', $data['phone'])->lockForUpdate()->first();

            if ($trashed) {
                $trashed->restore();
                $this->log($trashed, $by, ContactActivityType::Restored, 'Contact restored');

                return $this->update($trashed, ['owner_user_id' => $by?->getKey() ?? $trashed->owner_user_id, ...$data], $by);
            }

            // Owner न दिया हो तो बनाने वाला — ताकि "सिर्फ़ अपने contacts" वाला user उसे देख सके
            $contact = Contact::create(['owner_user_id' => $by?->getKey(), ...$data]);

            $this->log($contact, $by, $type, $type === ContactActivityType::Imported
                ? 'Contact imported from CSV'
                : 'Contact created');

            return $contact;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Contact $contact, array $data, ?User $by, string $description = 'Contact updated'): Contact
    {
        return DB::transaction(function () use ($contact, $data, $by, $description): Contact {
            $contact->fill($data);
            $changes = $this->diff($contact);
            $contact->save();

            if ($changes !== []) {
                $this->log($contact, $by, ContactActivityType::Updated, $description, $changes);
            }

            return $contact;
        });
    }

    public function delete(Contact $contact, ?User $by): void
    {
        DB::transaction(function () use ($contact, $by): void {
            $contact->delete();
            $this->log($contact, $by, ContactActivityType::Deleted, 'Contact deleted');
        });
    }

    /**
     * Save से पहले dirty tracked fields → {"email": {"old": "a@x", "new": "b@x"}}
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function diff(Contact $contact): array
    {
        $changes = [];
        foreach (self::TRACKED as $field) {
            if ($field === 'owner_user_id' && $contact->isDirty($field)) {
                // History में user id नहीं, नाम ("Owner: Asha → Ravi")
                $name = fn (mixed $id) => $id ? User::query()->whereKey($id)->value('name') : null;
                $changes['owner'] = ['old' => $name($contact->getOriginal($field)), 'new' => $name($contact->getAttribute($field))];
            } elseif ($contact->isDirty($field)) {
                $changes[$field] = [
                    'old' => $this->plain($contact->getOriginal($field)),
                    'new' => $this->plain($contact->getAttribute($field)),
                ];
            }
        }

        return $changes;
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    /** @param  array<string, mixed>|null  $changes */
    public function log(Contact $contact, ?User $by, ContactActivityType $type, string $description, ?array $changes = null): void
    {
        ContactActivity::create([
            'tenant_id' => $contact->tenant_id,
            'contact_id' => $contact->getKey(),
            'user_id' => $by?->getKey(),
            'type' => $type,
            'description' => $description,
            'changes' => $changes,
        ]);
    }
}
