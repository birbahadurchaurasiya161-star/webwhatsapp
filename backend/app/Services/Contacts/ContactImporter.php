<?php

namespace App\Services\Contacts;

use App\Enums\ContactActivityType;
use App\Models\Contact;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * CSV → contacts (current tenant में)।
 *
 * - Header से columns पहचानता है (Name / Mobile / Email / Company / Address — कुछ और नाम भी चलते हैं)
 * - Mobile ज़रूरी; country code न हो तो $defaultDialCode लगता है
 * - Duplicate: file के अंदर दोबारा आया → skip; workspace में पहले से → 'skip' या 'update'
 * - Email किसी दूसरे contact का हो → वह row fail (duplicate email नहीं बनने देते)
 * - Valid rows import होती हैं, गलत rows की line number के साथ error report
 */
class ContactImporter
{
    public const MAX_ROWS = 5000;

    public const MAX_ERRORS = 100;

    /** CSV header (lowercase, बिना space/underscore) → हमारा field */
    private const ALIASES = [
        'name' => 'name', 'fullname' => 'name', 'contactname' => 'name', 'customername' => 'name',
        'mobile' => 'phone', 'phone' => 'phone', 'mobilenumber' => 'phone', 'phonenumber' => 'phone',
        'whatsapp' => 'phone', 'whatsappnumber' => 'phone', 'contactnumber' => 'phone', 'number' => 'phone',
        'email' => 'email', 'emailaddress' => 'email', 'mail' => 'email',
        'company' => 'company', 'companyname' => 'company', 'organization' => 'company', 'organisation' => 'company', 'business' => 'company',
        'address' => 'address', 'fulladdress' => 'address', 'location' => 'address',
    ];

    public function __construct(
        private readonly ContactService $contacts,
        private readonly Entitlements $entitlements,
        private readonly CurrentTenant $tenant,
    ) {}

    /**
     * @return array{summary: array{total_rows: int, created: int, updated: int, skipped: int, failed: int}, errors: list<array{row: int, message: string}>}
     */
    public function import(UploadedFile $file, ?User $by, string $duplicateAction, ?string $defaultDialCode): array
    {
        [$columns, $rows] = $this->read($file);

        // Workspace में पहले से मौजूद (active) contacts — हर row पर query न करनी पड़े
        $byPhone = Contact::query()->pluck('id', 'phone')->all();
        $byEmail = Contact::query()->whereNotNull('email')->pluck('id', 'email')->all();

        $summary = ['total_rows' => count($rows), 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $errors = [];
        $seenPhones = [];
        $seenEmails = [];
        // Plan की contact limit — उतने ही नए बनेंगे, बाकी rows "skipped" (update चलते रहते हैं)
        $tenant = $this->tenant->get();
        $remaining = $tenant ? $this->entitlements->remaining($tenant, 'max_contacts') : null;

        foreach ($rows as $line => $cells) {
            $data = $this->mapRow($columns, $cells);
            $error = null;

            $phone = PhoneNumber::normalize($data['phone'] ?? null, $defaultDialCode);
            if ($phone === null) {
                $error = ($data['phone'] ?? '') === ''
                    ? 'Mobile number is missing.'
                    : "Invalid mobile number \"{$data['phone']}\".";
            } else {
                $data['phone'] = $phone;
                $error = $this->validate($data);
            }

            $email = $data['email'] ?? null;

            if ($error === null && isset($seenPhones[$phone])) {
                $error = "Duplicate mobile in file (same as row {$seenPhones[$phone]}).";
                $summary['skipped']++;
                $this->addError($errors, $line, $error);

                continue;
            }
            if ($error === null && $email && isset($seenEmails[$email])) {
                $error = "Duplicate email in file (same as row {$seenEmails[$email]}).";
            }

            $existingId = $phone ? ($byPhone[$phone] ?? null) : null;
            if ($error === null && $email && isset($byEmail[$email]) && $byEmail[$email] !== $existingId) {
                $error = "Email {$email} already belongs to another contact.";
            }

            if ($error !== null) {
                $summary['failed']++;
                $this->addError($errors, $line, $error);

                continue;
            }

            $seenPhones[$phone] = $line;
            if ($email) {
                $seenEmails[$email] = $line;
            }

            if ($existingId !== null) {
                if ($duplicateAction !== 'update') {
                    $summary['skipped']++;

                    continue;
                }
                // सिर्फ़ CSV में भरे fields — खाली cell पुराना data नहीं मिटाती
                $contact = Contact::query()->findOrFail($existingId);
                $this->contacts->update($contact, array_filter($data, fn ($v) => $v !== null && $v !== ''), $by, 'Contact updated from CSV import');
                $summary['updated']++;
            } else {
                if ($remaining !== null && $remaining <= 0) {
                    $summary['skipped']++;
                    $this->addError($errors, $line, 'Not imported: your plan\'s contact limit is reached. Upgrade on the Billing page to import more.');

                    continue;
                }
                $remaining = $remaining === null ? null : $remaining - 1;
                $contact = $this->contacts->create([...$data, 'source' => 'csv_import'], $by, ContactActivityType::Imported);
                $byPhone[$phone] = $contact->id;
                $summary['created']++;
            }

            if ($email) {
                $byEmail[$email] = $byPhone[$phone];
            }
        }

        return ['summary' => $summary, 'errors' => $errors];
    }

    /**
     * File पढ़ना: BOM हटाना, non-UTF-8 (Excel ANSI) को UTF-8 में, comma / semicolon / tab पहचानना।
     *
     * @return array{0: array<int, string>, 1: array<int, list<string|null>>} [column index → field], [line → cells]
     */
    private function read(UploadedFile $file): array
    {
        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split('/\r\n|\n|\r/', $content);
        $headerLine = (string) ($lines[0] ?? '');
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($headerLine, $d))->first();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv($stream, null, $delimiter, '"', '') ?: [];
        $columns = [];
        foreach ($header as $i => $title) {
            $key = preg_replace('/[^a-z]/', '', strtolower((string) $title));
            if (isset(self::ALIASES[$key]) && ! in_array(self::ALIASES[$key], $columns, true)) {
                $columns[$i] = self::ALIASES[$key];
            }
        }

        if (! in_array('phone', $columns, true)) {
            fclose($stream);
            throw ValidationException::withMessages([
                'file' => 'The CSV must have a "Mobile" (or "Phone") column in the first row.',
            ]);
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
                continue; // खाली line
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                throw ValidationException::withMessages([
                    'file' => 'The CSV has more than '.number_format(self::MAX_ROWS).' contacts. Please split it into smaller files.',
                ]);
            }
            $rows[$line] = $cells;
        }
        fclose($stream);

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The CSV has no contact rows.']);
        }

        return [$columns, $rows];
    }

    /**
     * @param  array<int, string>  $columns
     * @param  list<string|null>  $cells
     * @return array<string, string|null>
     */
    private function mapRow(array $columns, array $cells): array
    {
        $data = [];
        foreach ($columns as $i => $field) {
            $value = trim(preg_replace('/\s+/', ' ', (string) ($cells[$i] ?? '')));
            // Export में लगाया गया ' (formula protection) वापस हटाओ
            if (str_starts_with($value, "'") && strlen($value) > 1 && in_array($value[1], ['=', '+', '-', '@'], true)) {
                $value = substr($value, 1);
            }
            $data[$field] = $value === '' ? null : $value;
        }
        if (isset($data['email'])) {
            $data['email'] = strtolower($data['email']);
        }

        return $data;
    }

    /** @param  array<string, string|null>  $data */
    private function validate(array $data): ?string
    {
        $validator = Validator::make($data, [
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'company' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        return $validator->fails() ? $validator->errors()->first() : null;
    }

    /** @param  list<array{row: int, message: string}>  $errors */
    private function addError(array &$errors, int $line, string $message): void
    {
        if (count($errors) < self::MAX_ERRORS) {
            $errors[] = ['row' => $line, 'message' => $message];
        }
    }
}
