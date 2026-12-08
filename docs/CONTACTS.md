# Contacts Management (Step 14)

हर business (tenant) के customers की list — Add / Edit / Delete / View, search, filters, CSV import/export,
duplicate जाँच और activity history। सब कुछ **सिर्फ़ current tenant** के अंदर।

## Database

| बदलाव | क्यों |
|---|---|
| `contacts.company` (150), `contacts.address` (500) | नए fields |
| index `contacts (tenant_id, email)` | duplicate email जाँच + search तेज़ (unique नहीं — email optional है, soft-deleted rows) |
| नई table `contact_activities` | contact की timeline (user-facing; `audit_logs` security trail है — IP/user-agent customers को नहीं दिखाते) |

`contacts (tenant_id, phone)` पहले से unique है।

```
contact_activities: id, tenant_id, contact_id, user_id (NULL = system), type, description,
                    changes JSON {"email": {"old": "a@x", "new": "b@x"}}, created_at   — append-only
type: created | updated | deleted | restored | imported
```

## API (`/api/v1`, login + verified + `tenant` middleware)

| Method | URL | Permission | काम |
|---|---|---|---|
| GET | `/contacts` | contacts.view | list + `meta.abilities` (UI buttons के लिए) |
| POST | `/contacts` | contacts.create | नया contact |
| GET | `/contacts/{id}` | contacts.view | detail + leads/conversations count |
| PATCH | `/contacts/{id}` | contacts.update | बदलाव (old → new history में) |
| DELETE | `/contacts/{id}` | contacts.delete | soft delete |
| GET | `/contacts/{id}/activities` | contacts.view | history, नया पहले, paginated |
| GET | `/contacts/export` | contacts.export | CSV (list वाले filters लागू), 10/min |
| POST | `/contacts/import` | contacts.import | CSV upload, 10/min |

**List filters:** `search` (name / mobile / email / company), `opt_in_status`, `source`, `has_email=1|0`,
`created_from`, `created_to` (business timezone), `sort=created_at|name|company|last_message_at`,
`direction=asc|desc`, `per_page=5..100`, `page`.

## Validation और duplicates

- **Name** और **Mobile** ज़रूरी। Mobile E.164 में save होता है (`+919876543210`); country code न लिखा हो
  तो business के देश का code लगता है (`98765 43210` → `+919876543210`)।
- Email valid होना चाहिए; company ≤ 150, address ≤ 500 अक्षर।
- **Duplicate mobile / email** — उसी workspace में दोबारा नहीं (422)। दूसरे business में वही number चल सकता है।
- Deleted contact का mobile दोबारा डालें → नया नहीं बनता, **पुराना contact history के साथ restore** होता है।

## CSV Import

- पहली row header: `Name, Mobile, Email, Company, Address` (Phone / WhatsApp / Full Name / Organization जैसे नाम भी चलते हैं)
- अधिकतम **5,000 rows, 2 MB**; comma / semicolon / tab; UTF-8 या Excel (ANSI) file
- `duplicate_action=skip` (default) या `update` (खाली cells पुराना data नहीं मिटातीं)
- `default_country_code=91` — बिना country code वाले numbers के लिए
- गलत rows छोड़कर बाकी import होती हैं; जवाब:

```json
{ "data": { "summary": { "total_rows": 5, "created": 2, "updated": 0, "skipped": 1, "failed": 2 },
            "errors": [ { "row": 5, "message": "Invalid mobile number \"12345\"." } ] } }
```

## CSV Export

- Stream download (`contacts-YYYY-MM-DD.csv`), UTF-8 BOM (Excel में हिंदी नाम सही)
- **Formula injection से बचाव:** `= + - @` से शुरू होने वाली cell के आगे `'`
- Tenant export शुरू होते ही पकड़ लिया जाता है — stream बाद में चले तब भी दूसरे business का data नहीं आ सकता

## Tenant isolation (परतें)

1. `tenant` middleware — membership जाँच
2. `TenantScope` — हर query पर `tenant_id`
3. `ContactPolicy` — दूसरे tenant का record → 404; role permission न हो → 403
4. `tenant_id` कभी input से नहीं; validation (`TenantRule::unique`) सिर्फ़ इसी tenant में
5. Import/export/activities भी उसी tenant तक (tests में जाँचा)

## React UI

- `/contacts` — search (350ms debounce), filters, sortable columns, per-page, pagination,
  Add / Edit modal (field-wise errors), Delete confirm, Import dialog (drag & drop, sample CSV, result report), Export
- `/contacts/:id` — details, opt-in, source, counts, Edit/Delete, activity timeline ("Load older activity")
- Buttons role permission के हिसाब से दिखते हैं (agent को Delete/Import/Export नहीं)

## Tests

`tests/Feature/Contacts/` — `ContactServiceTest` (schema, history, phone normalize), `ContactApiTest` (CRUD, search, filters,
duplicates, isolation, permissions), `ContactCsvTest` (import/export, errors, limits, formula safety, isolation)।
