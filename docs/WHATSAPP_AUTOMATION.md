# WhatsApp Automation (Step 28)

पहला चरण: **simple rule-based automation** — "जब X हो (trigger) → अगर Y (conditions) → तो Z करो (actions)"।
दूसरा चरण: **visual drag-and-drop flow builder** — Step 38 में बना (नीचे §Visual flow builder)।

```
Meta webhook → message saved ─▶ RunAutomations job (queue, commit के बाद)
Lead बना (कहीं से भी) ────────▶ RunAutomations job
Scheduler (हर 5 मिनट) ────────▶ automations:follow-ups
                                     │
                         AutomationEngine
   1. STOP / START (opt-out / opt-in) — हमेशा सबसे पहले
   2. active rules, priority के क्रम में → conditions match?
   3. claim: automation_runs (automation_id, dedupe_key) UNIQUE  ← duplicate protection
   4. cooldown? → skipped
   5. AutomationActions (हर action पर policy guards) → नतीजा log में
```

## Requirements
| # | क्या | कैसे |
|---|---|---|
| 1 | Keyword automation | trigger `keyword` — contains (पूरा शब्द) / exact / starts with; case-insensitive |
| 2 | Welcome message | trigger `welcome` — पहला message (या N दिन बाद लौटा customer) |
| 3 | Business hours reply | trigger `outside_hours` — हर दिन के घंटे, workspace timezone (या अपना) |
| 4 | Lead assignment | `lead_created` → `assign_lead` (round-robin); chat से `create_lead`; chat के लिए `assign_conversation` |
| 5 | Follow-up reminder | `unanswered` (team ने जवाब नहीं दिया) / `no_customer_reply` (customer चुप) → `create_task` (reminder) या message / template |
| 6 | Approved templates | `send_template` — save और enable पर Meta status `APPROVED` ज़रूरी; भेजते समय फिर जाँच |
| 7 | Enable / Disable | नई automation हमेशा **Off**; switch से On। Enable पर template फिर जाँचा जाता है |
| 8 | Logs | `automation_runs` — हर run: succeeded / partial / skipped / failed + हर action का कारण; STOP/START भी |
| 9 | Duplicate trigger protection | unique `(automation_id, dedupe_key)` — webhook retry / दो workers पर भी एक बार। ऊपर से cooldown per customer |
| 10 | Opt-in / opt-out | STOP / UNSUBSCRIBE → `opted_out` तुरंत, फिर कोई automation / business message नहीं; START → `opted_in` |
| 11 | WhatsApp policies | नीचे देखें |

## WhatsApp Business Messaging Policy — कैसे पालन
- **Opt-out का सम्मान:** STOP-type keywords हर rule से पहले; opted-out contact को कोई automated message नहीं (inbox भी block करता है)।
- **24-घंटे window:** free-form text सिर्फ़ तब जब customer ने 24 घंटे में लिखा हो; वरना action `skipped` ("use an approved template")।
- **Business-initiated = सिर्फ़ approved template + opt-in:** window बाहर या नई chat पर template सिर्फ़ `opted_in` contact को।
- **Template Meta का status ही:** `APPROVED` के अलावा कुछ नहीं भेजा जाता; रद्द / pause हुआ template → skip + log।
- **Spam / loop रोक:** हमारे भेजे messages पर automation नहीं चलती; एक chat में 1 घंटे में max 5 automated messages; एक message पर default एक ही rule (stop processing); follow-up पर follow-up नहीं।
- **Number / account की हालत:** number disconnected, account restricted या Meta config न हो → skip (fake success नहीं)।
- **पारदर्शिता:** automated message inbox में "Automation: नाम" के साथ दिखता है; team के first response / unread को नहीं छूता।
- Media header वाले templates अभी automation से नहीं (file चाहिए) — साफ़ कारण के साथ मना।

## Permissions
| Permission | Owner | Admin | Manager | Agent |
|---|---|---|---|---|
| `automations.view` (list + logs) | ✓ | ✓ | ✓ | — |
| `automations.manage` (create / edit / on-off / delete) | ✓ | ✓ | ✓ | — |

Assign / reminder के लिए सिर्फ़ इसी workspace के **active** members (chat assign के लिए inbox permission वाले)।
हर बदलाव audit log में (`automation.created/updated/enabled/disabled/deleted`)।

## Database (नई tables — क्यों)
- `automations`: rule (trigger, conditions json, actions json), on/off, priority, cooldown, round-robin `state`,
  और भविष्य के visual builder के लिए `graph` + `definition_version`।
- `automation_runs`: हर run का log; `unique(automation_id, dedupe_key)` duplicate protection का आधार।
  `automation_id = null` = system (STOP / START)।

मौजूदा tables में बदलाव नहीं; `messages.sent_by_user_id = null` + `payload.automation` = automation ने भेजा।

## API
| Method | Path |
|---|---|
| GET | `/api/v1/automations` (list + builder options) |
| POST / PUT | `/api/v1/automations`, `/api/v1/automations/{id}` |
| PATCH | `/api/v1/automations/{id}/status` `{is_active}` |
| DELETE | `/api/v1/automations/{id}` (logs रहते हैं) |
| GET | `/api/v1/automations/logs?automation=&status=&trigger=` |

Placeholders (text, template variables, task title): `{{contact.name}}`, `{{contact.first_name}}`, `{{contact.phone}}`, `{{business.name}}`, `{{lead.name}}`।

## चलाना
```
php artisan queue:work          # RunAutomations + messages
php artisan schedule:work       # automations:follow-ups हर 5 मिनट (production: cron)
```

---

## Visual flow builder (Step 38 — बन गया)

**Automation → "New flow (visual)"** या किसी rule पर **"Open in flow builder"** (`/automation/flow/{id}`)।
Canvas (React Flow, `@xyflow/react`, MIT): ऊपर से + Action / + Check (yes / no) / + Wait; चुने हुए step के बाद नया step अपने-आप जुड़ता है;
नीचे के dot से दूसरे step के ऊपर तक drag करके जोड़ें; Delete से हटाएँ; दाएँ panel में settings (वही forms जो simple rules में)।

| Step | क्या | Ports |
|---|---|---|
| Trigger | वही 6 triggers + उनकी settings (top-level `trigger`, `conditions`) | next |
| Action | वही 6 actions — `AutomationActions::runOne`, वही policy guards | next |
| Check | `message_contains` (keywords), `business_hours`, `opted_in`, `window_open` | yes / no |
| Wait | 1 मिनट – 30 दिन; `automations:resume-waits` (हर मिनट) आगे चलाता है | next |

- Save: `POST/PUT /api/v1/automations` में `graph {nodes, edges}` → `definition_version = 2`; `actions` graph के action nodes से (enable पर template जाँच वही)।
  Server जाँच: एक trigger, हर step trigger से जुड़ा, कोई loop नहीं, हर output से एक ही रास्ता, max 50 steps / 20 actions, "Message contains" सिर्फ़ message वाले triggers पर।
  Errors `nodes.{id}[.field]` / `actions.{i}.*` → canvas पर वही step लाल।
- Run status नया: `waiting` (wait step पर रुका)। Resume पर: automation बंद / delete / plan में feature नहीं / customer ने STOP भेजा → आगे कुछ नहीं, log में कारण।
- Log results में `node` id; Check के नतीजे `info` ("… → Yes") — run status में गिने नहीं जाते।
- नई table `automation_flow_waits` (क्यों: run बीच में रुककर बाद में वहीं से चले — `automation_runs` एक-बार का log है)। unique `(automation_run_id, node_id)` — दोबारा resume नहीं।
- Simple form से save करने पर automation फिर v1 (graph हटता है)।

### मूल architecture (reference)

**लक्ष्य:** वही engine और वही policy guards; सिर्फ़ "rule" की जगह graph (flow)।

### Data model
`automations.graph` (json) + `definition_version = 2`:
```json
{
  "nodes": [
    {"id": "n1", "type": "trigger.keyword", "config": {"keywords": ["price"]}, "position": {"x": 0, "y": 0}},
    {"id": "n2", "type": "condition.business_hours", "config": {"days": {…}}},
    {"id": "n3", "type": "action.send_template", "config": {"template_id": "…"}},
    {"id": "n4", "type": "action.send_text", "config": {"text": "…"}},
    {"id": "n5", "type": "wait.reply", "config": {"timeout_minutes": 60}},
    {"id": "n6", "type": "action.create_task", "config": {…}}
  ],
  "edges": [
    {"from": "n1", "to": "n2"},
    {"from": "n2", "to": "n4", "port": "true"},
    {"from": "n2", "to": "n3", "port": "false"},
    {"from": "n4", "to": "n5"},
    {"from": "n5", "to": "n6", "port": "timeout"}
  ]
}
```
- एक trigger node; बाकी **node types = आज के actions + conditions** (registry से), ताकि v1 rule ↔ v2 graph अपने-आप बदला जा सके
  (v1 = trigger → condition → actions की सीधी लाइन)।
- Node registry (backend `App\Services\Automation\Nodes\*`, हर node: `validate(config)`, `run(ctx): NodeResult` + output ports);
  frontend वही registry API से (`GET /automations/node-types`) — form schema के साथ, ताकि UI hard-code न हो।

### Execution
- नई table `automation_flow_runs` (run_id, automation_id, contact, current_node, state json, status, resume_at)।
- **Wait nodes** (`wait.delay`, `wait.reply`, `wait.until_business_hours`): run `waiting` होकर रुकता है; scheduler
  `resume_at` पर या customer का reply आने पर (inbound hook) आगे बढ़ाता है।
- हर node का नतीजा `automation_runs.results` जैसा step log → UI में graph पर ही हर node की गिनती / errors।
- Guards वही (`AutomationActions` के policy checks: opt-out, window, approved template, opt-in, rate limit) — हर send node से पहले।
- Dedupe: `(automation_id, dedupe_key)` trigger स्तर पर; node स्तर पर `(flow_run_id, node_id)` unique — retry पर दोबारा send नहीं।
- Limits: max 50 nodes, cycles मना (save पर DAG जाँच), एक contact का एक समय में एक active run प्रति automation।

### Frontend
- React Flow (`@xyflow/react`, MIT) — canvas, drag से nodes, ports से जोड़ना; बाएँ palette (registry से), दाएँ node settings
  (आज के ActionEditor forms reuse)।
- Save से पहले client + server validation (हर node config, जुड़ाव, unreachable nodes); "Test run" = dry-run mode
  (sends नहीं, सिर्फ़ कौन-सा रास्ता चलता)।
- Versioning: publish पर graph snapshot (`automation_versions`), चलते runs अपने version पर पूरे होते हैं।

### Migration path
1. Node registry + v1 rules को graph में दिखाना (read-only)।
2. Graph executor (बिना wait nodes) — v1 rules उसी पर चलें, tests वही pass हों।
3. Wait / branch nodes + flow runs table।
4. Canvas editor, versions, dry-run।
