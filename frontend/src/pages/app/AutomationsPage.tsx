import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router";
import { AlertIcon, SpinnerIcon } from "@/components/icons";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { Field, TemplatePreview } from "@/components/whatsapp/TemplateParts";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { fill } from "@/lib/templateText";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { automationService } from "@/services/automationService";
import type {
  Automation,
  AutomationAction,
  AutomationActionType,
  AutomationDraft,
  AutomationListMeta,
  AutomationLogPage,
  AutomationTrigger,
} from "@/types/automation";

const TRIGGERS: Record<AutomationTrigger, { label: string; help: string }> = {
  keyword: {
    label: "Message contains a keyword",
    help: "When a customer's WhatsApp message matches one of your keywords.",
  },
  welcome: {
    label: "First message (welcome)",
    help: "When a customer writes to you for the first time (or returns after a while).",
  },
  outside_hours: {
    label: "Message outside business hours",
    help: "When a customer writes while your business is closed.",
  },
  unanswered: {
    label: "Team hasn't replied",
    help: "When a customer's message is still unanswered by your team after some time. Checked every 5 minutes.",
  },
  no_customer_reply: {
    label: "Customer hasn't replied",
    help: "When your team's last message got no reply after some time. Checked every 5 minutes.",
  },
  lead_created: {
    label: "New lead created",
    help: "When a lead is added — by your team, a form, Facebook Lead Ads or another automation.",
  },
};

const ACTIONS: Record<AutomationActionType, string> = {
  send_text: "Send a WhatsApp message",
  send_template: "Send an approved template",
  assign_conversation: "Assign the chat (round-robin)",
  create_lead: "Create a lead",
  assign_lead: "Assign the lead (round-robin)",
  create_task: "Create a follow-up reminder",
};

const DAYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"] as const;
const DAY_LABEL: Record<string, string> = {
  mon: "Mon",
  tue: "Tue",
  wed: "Wed",
  thu: "Thu",
  fri: "Fri",
  sat: "Sat",
  sun: "Sun",
};

const PRESETS: { label: string; draft: AutomationDraft }[] = [
  {
    label: "Welcome message",
    draft: {
      name: "Welcome new customers",
      description: null,
      trigger: "welcome",
      conditions: { returning_after_days: 0 },
      actions: [
        {
          type: "send_text",
          text: "Hi {{contact.first_name}}, thanks for contacting {{business.name}}! A team member will reply shortly.",
        },
      ],
      priority: 10,
      stop_processing: true,
      cooldown_minutes: 0,
    },
  },
  {
    label: "Keyword reply",
    draft: {
      name: "Price enquiry",
      description: null,
      trigger: "keyword",
      conditions: { keywords: ["price", "rate", "cost"], match: "contains" },
      actions: [
        {
          type: "send_text",
          text: "Hi {{contact.first_name}}, thanks for asking! Our team will share the latest prices with you shortly.",
        },
      ],
      priority: 50,
      stop_processing: true,
      cooldown_minutes: 60,
    },
  },
  {
    label: "Business hours reply",
    draft: {
      name: "Closed now",
      description: null,
      trigger: "outside_hours",
      conditions: {
        days: Object.fromEntries(
          DAYS.map((d) => [
            d,
            d === "sun" ? null : { from: "09:00", to: "18:00" },
          ]),
        ),
      },
      actions: [
        {
          type: "send_text",
          text: "Thanks for your message! We're closed right now and will reply when we open (Mon–Sat, 9 AM–6 PM).",
        },
      ],
      priority: 20,
      stop_processing: true,
      cooldown_minutes: 240,
    },
  },
  {
    label: "Lead assignment",
    draft: {
      name: "Assign new leads",
      description: null,
      trigger: "lead_created",
      conditions: { lead_source_ids: [] },
      actions: [
        { type: "assign_lead", user_ids: [], only_if_unassigned: true },
      ],
      priority: 100,
      stop_processing: true,
      cooldown_minutes: 0,
    },
  },
  {
    label: "Follow-up reminder",
    draft: {
      name: "Unanswered chat reminder",
      description: null,
      trigger: "unanswered",
      conditions: { after_minutes: 30 },
      actions: [
        {
          type: "create_task",
          title: "Reply to {{contact.name}} on WhatsApp",
          assign_to: "chat_assignee",
          due_in_minutes: 0,
          priority: "high",
        },
      ],
      priority: 100,
      stop_processing: false,
      cooldown_minutes: 0,
    },
  },
];

function blankAction(type: AutomationActionType): AutomationAction {
  switch (type) {
    case "send_text":
      return { type, text: "" };
    case "send_template":
      return { type, template_id: "", variables: { body: [], buttons: {} } };
    case "assign_conversation":
    case "assign_lead":
      return { type, user_ids: [], only_if_unassigned: true };
    case "create_lead":
      return { type, user_ids: [] };
    case "create_task":
      return {
        type,
        title: "Follow up with {{contact.name}}",
        assign_to: "chat_assignee",
        due_in_minutes: 60,
        priority: "medium",
      };
  }
}

function triggerSummary(a: Automation): string {
  const c = a.conditions;
  switch (a.trigger) {
    case "keyword":
      return `Message ${c.match === "exact" ? "is" : c.match === "starts_with" ? "starts with" : "contains"} ${(c.keywords ?? []).map((k) => `“${k}”`).join(", ")}`;
    case "welcome":
      return c.returning_after_days
        ? `First message, or back after ${c.returning_after_days} days`
        : "Customer's first message";
    case "outside_hours":
      return "Message while closed";
    case "unanswered":
      return `No team reply after ${c.after_minutes} min`;
    case "no_customer_reply":
      return `No customer reply after ${c.after_minutes} min`;
    case "lead_created":
      return "New lead created";
  }
}

const STATUS_TONE: Record<string, string> = {
  succeeded: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  partial: "bg-amber-50 text-amber-800 ring-amber-200",
  skipped: "bg-slate-100 text-slate-600 ring-slate-200",
  failed: "bg-rose-50 text-rose-700 ring-rose-200",
  done: "bg-emerald-50 text-emerald-700 ring-emerald-200",
};

function Pill({ status }: { status: string }) {
  return (
    <span
      className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ${STATUS_TONE[status] ?? STATUS_TONE.skipped}`}
    >
      {status}
    </span>
  );
}

/** WhatsApp Automation — simple rules: When (trigger) → If (conditions) → Do (actions) */
export function AutomationsPage() {
  const [tab, setTab] = useState<"rules" | "logs">("rules");
  const [list, setList] = useState<Automation[] | null>(null);
  const [meta, setMeta] = useState<AutomationListMeta | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [editing, setEditing] = useState<{
    id: string | null;
    draft: AutomationDraft;
  } | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [logFor, setLogFor] = useState("");

  const load = useCallback(async () => {
    try {
      const res = await automationService.list();
      setList(res.data);
      setMeta(res.meta);
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, []);

  useEffect(() => {
    const t = setTimeout(load, 0);
    return () => clearTimeout(t);
  }, [load]);

  async function toggle(a: Automation) {
    setBusy(a.id);
    setNotice(null);
    try {
      await automationService.setActive(a.id, !a.is_active);
      setNotice({
        tone: "success",
        text: `“${a.name}” ${a.is_active ? "disabled" : "enabled"}.`,
      });
      await load();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setBusy(null);
    }
  }

  async function remove(a: Automation) {
    if (!window.confirm(`Delete “${a.name}”? Its logs are kept.`)) return;
    setBusy(a.id);
    try {
      setNotice({
        tone: "success",
        text: await automationService.remove(a.id),
      });
      await load();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setBusy(null);
    }
  }

  const manage = meta?.abilities.manage ?? false;

  return (
    <div className="space-y-6">
      <PageHeader
        title="WhatsApp automation"
        description="Simple rules that reply, assign and remind for you — always within WhatsApp's messaging policies."
        actions={
          manage ? (
            <button
              type="button"
              className={buttonClass("primary")}
              onClick={() =>
                setEditing({
                  id: null,
                  draft: structuredClone(PRESETS[0].draft),
                })
              }
            >
              New automation
            </button>
          ) : undefined
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <div className="flex gap-1" role="tablist">
        {(
          [
            ["rules", "Automations"],
            ["logs", "Logs"],
          ] as const
        ).map(([value, label]) => (
          <button
            key={value}
            type="button"
            role="tab"
            aria-selected={tab === value}
            onClick={() => setTab(value)}
            className={`rounded-lg px-3 py-1.5 text-sm font-medium ${tab === value ? "bg-brand-50 text-brand-700" : "text-slate-600 hover:bg-slate-50"}`}
          >
            {label}
          </button>
        ))}
      </div>

      {tab === "logs" ? (
        <LogsPanel
          automations={list ?? []}
          selected={logFor}
          onSelect={setLogFor}
        />
      ) : error ? (
        <ErrorBlock message={error} onRetry={load} />
      ) : !list || !meta ? (
        <LoadingBlock />
      ) : (
        <>
          <PolicyCard meta={meta} />
          {list.length === 0 ? (
            <Card className="p-6">
              <EmptyBlock
                title="No automations yet"
                description={
                  manage
                    ? "Start from a ready-made rule below. New automations stay off until you enable them."
                    : "Your workspace has no automations yet."
                }
              />
              {manage && (
                <div className="mt-4 flex flex-wrap justify-center gap-2">
                  {PRESETS.map((p) => (
                    <button
                      key={p.label}
                      type="button"
                      className={buttonClass("secondary")}
                      onClick={() =>
                        setEditing({
                          id: null,
                          draft: structuredClone(p.draft),
                        })
                      }
                    >
                      {p.label}
                    </button>
                  ))}
                </div>
              )}
            </Card>
          ) : (
            <div className="space-y-3">
              {list.map((a) => (
                <Card key={a.id} className="p-4">
                  <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <h3 className="font-semibold text-slate-900">
                          {a.name}
                        </h3>
                        <span
                          className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ${a.is_active ? "bg-emerald-50 text-emerald-700 ring-emerald-200" : "bg-slate-100 text-slate-500 ring-slate-200"}`}
                        >
                          {a.is_active ? "On" : "Off"}
                        </span>
                      </div>
                      <p className="text-sm text-slate-600">
                        <span className="font-medium text-slate-500">
                          When:
                        </span>{" "}
                        {triggerSummary(a)}
                      </p>
                      <p className="text-sm text-slate-600">
                        <span className="font-medium text-slate-500">Do:</span>{" "}
                        {a.actions
                          .map((x) =>
                            x.type === "send_template"
                              ? `Send template “${x.template_name}”`
                              : ACTIONS[x.type],
                          )
                          .join(" → ")}
                      </p>
                      <p className="text-xs text-slate-400">
                        Ran {a.runs_count} times
                        {a.failures_count > 0 &&
                          ` · ${a.failures_count} failed`}
                        {a.last_run_at &&
                          ` · last ${formatDateTime(a.last_run_at)}`}
                      </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                      {manage && (
                        <button
                          type="button"
                          role="switch"
                          aria-checked={a.is_active}
                          aria-label={`${a.is_active ? "Disable" : "Enable"} ${a.name}`}
                          disabled={busy === a.id}
                          onClick={() => toggle(a)}
                          className={`relative h-6 w-11 rounded-full transition ${a.is_active ? "bg-brand-600" : "bg-slate-300"} disabled:opacity-60`}
                        >
                          <span
                            className={`absolute top-0.5 size-5 rounded-full bg-white shadow transition ${a.is_active ? "left-5.5" : "left-0.5"}`}
                          />
                        </button>
                      )}
                      <button
                        type="button"
                        className={buttonClass("secondary")}
                        onClick={() => {
                          setLogFor(a.id);
                          setTab("logs");
                        }}
                      >
                        Logs
                      </button>
                      {manage && (
                        <>
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() =>
                              setEditing({
                                id: a.id,
                                draft: {
                                  name: a.name,
                                  description: a.description,
                                  trigger: a.trigger,
                                  conditions: structuredClone(a.conditions),
                                  actions: structuredClone(a.actions),
                                  priority: a.priority,
                                  stop_processing: a.stop_processing,
                                  cooldown_minutes: a.cooldown_minutes,
                                },
                              })
                            }
                          >
                            Edit
                          </button>
                          <button
                            type="button"
                            className="rounded-lg px-2 py-2 text-sm text-rose-600 hover:bg-rose-50"
                            disabled={busy === a.id}
                            onClick={() => remove(a)}
                          >
                            Delete
                          </button>
                        </>
                      )}
                    </div>
                  </div>
                </Card>
              ))}
            </div>
          )}
        </>
      )}

      {editing && meta && (
        <EditorModal
          key={editing.id ?? "new"}
          id={editing.id}
          initial={editing.draft}
          meta={meta}
          onClose={() => setEditing(null)}
          onSaved={async (msg) => {
            setEditing(null);
            setNotice({ tone: "success", text: msg });
            await load();
          }}
        />
      )}
    </div>
  );
}

function PolicyCard({ meta }: { meta: AutomationListMeta }) {
  return (
    <Card className="p-4 text-sm text-slate-600">
      <p className="mb-2 font-medium text-slate-800">
        Built-in WhatsApp safeguards
      </p>
      <ul className="list-disc space-y-1 pl-5">
        <li>
          Customers who send{" "}
          {meta.stop_words.slice(0, 3).map((w, i) => (
            <span key={w}>
              {i > 0 && ", "}
              <b>{w.toUpperCase()}</b>
            </span>
          ))}{" "}
          are opted out instantly and never receive automated or business
          messages. <b>START</b> opts them back in.
        </li>
        <li>
          Free-form messages only go out within the 24-hour customer service
          window. Outside it, only Meta-approved templates — and only to
          customers who opted in.
        </li>
        <li>
          Each automation runs once per event (duplicate webhooks are ignored),
          and at most {meta.max_per_hour} automated messages go to one chat per
          hour.
        </li>
      </ul>
    </Card>
  );
}

// ───────────────────────── Editor ─────────────────────────

type Errors = Record<string, string>;

function EditorModal({
  id,
  initial,
  meta,
  onClose,
  onSaved,
}: {
  id: string | null;
  initial: AutomationDraft;
  meta: AutomationListMeta;
  onClose: () => void;
  onSaved: (message: string) => void | Promise<void>;
}) {
  const [draft, setDraft] = useState<AutomationDraft>(initial);
  const [errors, setErrors] = useState<Errors>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const allowed = meta.actions_by_trigger[draft.trigger] ?? [];

  const set = <K extends keyof AutomationDraft>(k: K, v: AutomationDraft[K]) =>
    setDraft((d) => ({ ...d, [k]: v }));
  const setCond = (patch: Partial<AutomationDraft["conditions"]>) =>
    setDraft((d) => ({ ...d, conditions: { ...d.conditions, ...patch } }));
  const setAction = (i: number, patch: Partial<AutomationAction>) =>
    setDraft((d) => ({
      ...d,
      actions: d.actions.map((a, j) => (j === i ? { ...a, ...patch } : a)),
    }));

  function changeTrigger(t: AutomationTrigger) {
    const conditions: AutomationDraft["conditions"] =
      t === "keyword"
        ? { keywords: [], match: "contains" }
        : t === "welcome"
          ? { returning_after_days: 0 }
          : t === "outside_hours"
            ? (PRESETS[2].draft.conditions as AutomationDraft["conditions"])
            : t === "lead_created"
              ? { lead_source_ids: [] }
              : { after_minutes: 60 };
    const ok = meta.actions_by_trigger[t];
    setDraft((d) => ({
      ...d,
      trigger: t,
      conditions: structuredClone(conditions),
      actions: d.actions.filter((a) => ok.includes(a.type)).length
        ? d.actions.filter((a) => ok.includes(a.type))
        : [blankAction(ok[0])],
    }));
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    setFormError(null);
    try {
      if (id) {
        await automationService.update(id, draft);
        await onSaved("Automation saved.");
      } else {
        await automationService.create(draft);
        await onSaved(
          "Automation created. It is off — review it, then switch it on.",
        );
      }
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      setFormError(getErrorMessage(err));
    } finally {
      setSaving(false);
    }
  }

  const inbound = ["keyword", "welcome", "outside_hours"].includes(
    draft.trigger,
  );
  const c = draft.conditions;

  return (
    <Modal
      title={id ? "Edit automation" : "New automation"}
      open
      onClose={onClose}
      wide
    >
      <form onSubmit={submit} className="space-y-5" noValidate>
        {!id && (
          <div className="flex flex-wrap gap-2">
            <span className="self-center text-xs text-slate-500">
              Start from:
            </span>
            {PRESETS.map((p) => (
              <button
                key={p.label}
                type="button"
                className="rounded-full border border-slate-200 px-3 py-1 text-xs text-slate-600 hover:bg-slate-50"
                onClick={() => {
                  setDraft(structuredClone(p.draft));
                  setErrors({});
                }}
              >
                {p.label}
              </button>
            ))}
          </div>
        )}

        <Field label="Name" error={errors.name}>
          <input
            className={inputClass(!!errors.name)}
            value={draft.name}
            maxLength={120}
            onChange={(e) => set("name", e.target.value)}
          />
        </Field>

        {/* WHEN */}
        <section className="space-y-3 rounded-lg border border-slate-200 p-4">
          <h3 className="text-sm font-semibold text-slate-800">When</h3>
          <Field
            label="Trigger"
            hint={TRIGGERS[draft.trigger].help}
            error={errors.trigger}
          >
            <select
              className={`${selectClass} w-full`}
              value={draft.trigger}
              onChange={(e) =>
                changeTrigger(e.target.value as AutomationTrigger)
              }
            >
              {(Object.keys(TRIGGERS) as AutomationTrigger[]).map((t) => (
                <option key={t} value={t}>
                  {TRIGGERS[t].label}
                </option>
              ))}
            </select>
          </Field>

          {draft.trigger === "keyword" && (
            <div className="grid gap-3 sm:grid-cols-[1fr_12rem]">
              <Field
                label="Keywords (comma separated)"
                hint={`Not case-sensitive. ${meta.stop_words[0].toUpperCase()} / ${meta.start_words[0].toUpperCase()} are handled automatically.`}
                error={errors["conditions.keywords"]}
              >
                <input
                  className={inputClass(!!errors["conditions.keywords"])}
                  value={(c.keywords ?? []).join(", ")}
                  placeholder="price, rate, cost"
                  onChange={(e) =>
                    setCond({
                      keywords: e.target.value
                        .split(",")
                        .map((k) => k.trimStart()),
                    })
                  }
                />
              </Field>
              <Field label="Match" error={errors["conditions.match"]}>
                <select
                  className={`${selectClass} w-full`}
                  value={c.match ?? "contains"}
                  onChange={(e) =>
                    setCond({
                      match: e.target.value as
                        "contains" | "exact" | "starts_with",
                    })
                  }
                >
                  <option value="contains">Contains the word</option>
                  <option value="exact">Is exactly</option>
                  <option value="starts_with">Starts with</option>
                </select>
              </Field>
            </div>
          )}

          {draft.trigger === "welcome" && (
            <Field
              label="Also welcome customers returning after (days)"
              hint="0 = only the very first message."
              error={errors["conditions.returning_after_days"]}
            >
              <input
                type="number"
                min={0}
                max={365}
                className={inputClass(
                  !!errors["conditions.returning_after_days"],
                )}
                value={c.returning_after_days ?? 0}
                onChange={(e) =>
                  setCond({ returning_after_days: Number(e.target.value) })
                }
              />
            </Field>
          )}

          {draft.trigger === "outside_hours" && (
            <div className="space-y-2">
              <p className="text-xs text-slate-500">
                Business hours ({c.timezone || meta.timezone}). Days left empty
                count as closed.
              </p>
              {errors["conditions.days"] && (
                <p className="text-xs text-rose-600">
                  {errors["conditions.days"]}
                </p>
              )}
              {DAYS.map((d) => {
                const v = c.days?.[d] ?? null;
                return (
                  <div
                    key={d}
                    className="flex flex-wrap items-center gap-2 text-sm"
                  >
                    <label className="flex w-20 items-center gap-2">
                      <input
                        type="checkbox"
                        checked={!!v}
                        onChange={(e) =>
                          setCond({
                            days: {
                              ...c.days,
                              [d]: e.target.checked
                                ? { from: "09:00", to: "18:00" }
                                : null,
                            },
                          })
                        }
                      />
                      {DAY_LABEL[d]}
                    </label>
                    {v ? (
                      <>
                        <input
                          type="time"
                          aria-label={`${DAY_LABEL[d]} opens`}
                          className={`${inputClass(false)} w-32!`}
                          value={v.from}
                          onChange={(e) =>
                            setCond({
                              days: {
                                ...c.days,
                                [d]: { ...v, from: e.target.value },
                              },
                            })
                          }
                        />
                        <span className="text-slate-400">to</span>
                        <input
                          type="time"
                          aria-label={`${DAY_LABEL[d]} closes`}
                          className={`${inputClass(false)} w-32!`}
                          value={v.to}
                          onChange={(e) =>
                            setCond({
                              days: {
                                ...c.days,
                                [d]: { ...v, to: e.target.value },
                              },
                            })
                          }
                        />
                      </>
                    ) : (
                      <span className="text-slate-400">Closed</span>
                    )}
                    {errors[`conditions.days.${d}`] && (
                      <span className="text-xs text-rose-600">
                        {errors[`conditions.days.${d}`]}
                      </span>
                    )}
                  </div>
                );
              })}
            </div>
          )}

          {(draft.trigger === "unanswered" ||
            draft.trigger === "no_customer_reply") && (
            <Field
              label="Wait (minutes)"
              hint="5 minutes to 7 days. Only chats active after the automation was switched on are checked."
              error={errors["conditions.after_minutes"]}
            >
              <input
                type="number"
                min={5}
                max={10080}
                className={inputClass(!!errors["conditions.after_minutes"])}
                value={c.after_minutes ?? 60}
                onChange={(e) =>
                  setCond({ after_minutes: Number(e.target.value) })
                }
              />
            </Field>
          )}

          {draft.trigger === "lead_created" &&
            (meta.lead_sources ?? []).length > 0 && (
              <CheckList
                label="Only leads from these sources (none = all)"
                options={(meta.lead_sources ?? []).map((s) => ({
                  id: String(s.id),
                  name: s.name,
                }))}
                value={(c.lead_source_ids ?? []).map(String)}
                onChange={(ids) =>
                  setCond({ lead_source_ids: ids.map(Number) })
                }
                error={errors["conditions.lead_source_ids"]}
              />
            )}

          {inbound && (meta.numbers ?? []).length > 1 && (
            <CheckList
              label="Only on these WhatsApp numbers (none = all)"
              options={(meta.numbers ?? []).map((n) => ({
                id: String(n.id),
                name: `${n.name} (${n.phone})`,
              }))}
              value={(c.number_ids ?? []).map(String)}
              onChange={(ids) => setCond({ number_ids: ids.map(Number) })}
              error={errors["conditions.number_ids"]}
            />
          )}
        </section>

        {/* DO */}
        <section className="space-y-3 rounded-lg border border-slate-200 p-4">
          <h3 className="text-sm font-semibold text-slate-800">
            Do (in order)
          </h3>
          {draft.actions.map((a, i) => (
            <ActionEditor
              key={i}
              index={i}
              action={a}
              allowed={allowed}
              meta={meta}
              errors={errors}
              onChange={(patch) => setAction(i, patch)}
              onReplace={(type) =>
                setDraft((d) => ({
                  ...d,
                  actions: d.actions.map((x, j) =>
                    j === i ? blankAction(type) : x,
                  ),
                }))
              }
              onRemove={
                draft.actions.length > 1
                  ? () =>
                      setDraft((d) => ({
                        ...d,
                        actions: d.actions.filter((_, j) => j !== i),
                      }))
                  : undefined
              }
            />
          ))}
          {draft.actions.length < 10 && (
            <button
              type="button"
              className="text-sm font-medium text-brand-700 hover:underline"
              onClick={() =>
                setDraft((d) => ({
                  ...d,
                  actions: [...d.actions, blankAction(allowed[0])],
                }))
              }
            >
              + Add another action
            </button>
          )}
          <p className="text-xs text-slate-400">
            Placeholders: {"{{contact.name}}"}, {"{{contact.first_name}}"},{" "}
            {"{{contact.phone}}"}, {"{{business.name}}"}, {"{{lead.name}}"}
          </p>
        </section>

        {/* Advanced */}
        <details className="rounded-lg border border-slate-200 p-4 text-sm">
          <summary className="cursor-pointer font-semibold text-slate-800">
            Advanced
          </summary>
          <div className="mt-3 grid gap-3 sm:grid-cols-2">
            <Field
              label="Priority"
              hint="Lower runs first (1–1000)."
              error={errors.priority}
            >
              <input
                type="number"
                min={1}
                max={1000}
                className={inputClass(!!errors.priority)}
                value={draft.priority}
                onChange={(e) => set("priority", Number(e.target.value))}
              />
            </Field>
            <Field
              label="Cooldown per customer (minutes)"
              hint="Don't run again for the same customer within this time. 0 = no limit."
              error={errors.cooldown_minutes}
            >
              <input
                type="number"
                min={0}
                max={43200}
                className={inputClass(!!errors.cooldown_minutes)}
                value={draft.cooldown_minutes}
                onChange={(e) =>
                  set("cooldown_minutes", Number(e.target.value))
                }
              />
            </Field>
            <label className="flex items-start gap-2 sm:col-span-2">
              <input
                type="checkbox"
                className="mt-0.5"
                checked={draft.stop_processing}
                onChange={(e) => set("stop_processing", e.target.checked)}
              />
              <span>
                Stop other automations after this one runs
                <span className="block text-xs text-slate-400">
                  Prevents a customer getting several automatic replies to one
                  message.
                </span>
              </span>
            </label>
          </div>
        </details>

        {formError && (
          <p className="flex items-start gap-2 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
            <AlertIcon className="mt-0.5 size-4 shrink-0" />
            {formError}
          </p>
        )}

        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Cancel
          </button>
          <button
            type="submit"
            className={buttonClass("primary")}
            disabled={saving}
          >
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {id ? "Save" : "Create (off)"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

function CheckList({
  label,
  options,
  value,
  onChange,
  error,
}: {
  label: string;
  options: { id: string; name: string; note?: string }[];
  value: string[];
  onChange: (ids: string[]) => void;
  error?: string;
}) {
  return (
    <fieldset className="text-sm">
      <legend className="mb-1 font-medium text-slate-700">{label}</legend>
      <div className="flex flex-wrap gap-2">
        {options.map((o) => (
          <label
            key={o.id}
            className={`flex items-center gap-1.5 rounded-full border px-3 py-1 ${value.includes(o.id) ? "border-brand-300 bg-brand-50 text-brand-800" : "border-slate-200 text-slate-600"}`}
          >
            <input
              type="checkbox"
              className="sr-only"
              checked={value.includes(o.id)}
              onChange={(e) =>
                onChange(
                  e.target.checked
                    ? [...value, o.id]
                    : value.filter((x) => x !== o.id),
                )
              }
            />
            {o.name}
            {o.note && <span className="text-xs text-slate-400">{o.note}</span>}
          </label>
        ))}
        {options.length === 0 && (
          <span className="text-slate-400">No options available.</span>
        )}
      </div>
      {error && (
        <span className="mt-1 block text-xs text-rose-600">{error}</span>
      )}
    </fieldset>
  );
}

function ActionEditor({
  index,
  action,
  allowed,
  meta,
  errors,
  onChange,
  onReplace,
  onRemove,
}: {
  index: number;
  action: AutomationAction;
  allowed: AutomationActionType[];
  meta: AutomationListMeta;
  errors: Errors;
  onChange: (patch: Partial<AutomationAction>) => void;
  onReplace: (type: AutomationActionType) => void;
  onRemove?: () => void;
}) {
  const k = `actions.${index}`;
  const members = meta.members ?? [];
  const templates = meta.templates ?? [];
  const template = templates.find((t) => t.id === action.template_id);

  return (
    <div className="space-y-3 rounded-lg bg-slate-50 p-3">
      <div className="flex items-center gap-2">
        <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-white text-xs font-semibold text-slate-500 ring-1 ring-slate-200">
          {index + 1}
        </span>
        <select
          aria-label={`Action ${index + 1}`}
          className={`${selectClass} flex-1`}
          value={action.type}
          onChange={(e) => onReplace(e.target.value as AutomationActionType)}
        >
          {allowed.map((t) => (
            <option key={t} value={t}>
              {ACTIONS[t]}
            </option>
          ))}
        </select>
        {onRemove && (
          <button
            type="button"
            className="rounded-md px-2 py-1 text-sm text-rose-600 hover:bg-rose-50"
            onClick={onRemove}
          >
            Remove
          </button>
        )}
      </div>
      {errors[`${k}.type`] && (
        <p className="text-xs text-rose-600">{errors[`${k}.type`]}</p>
      )}

      {action.type === "send_text" && (
        <Field
          label="Message"
          hint="Sent only if the customer wrote in the last 24 hours."
          error={errors[`${k}.text`]}
        >
          <textarea
            rows={3}
            maxLength={1000}
            className={inputClass(!!errors[`${k}.text`])}
            value={action.text ?? ""}
            onChange={(e) => onChange({ text: e.target.value })}
          />
        </Field>
      )}

      {action.type === "send_template" && (
        <div className="space-y-3">
          {templates.length === 0 ? (
            <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
              No Meta-approved templates yet.{" "}
              <Link to="/templates" className="font-medium underline">
                Create or sync templates
              </Link>{" "}
              first.
            </p>
          ) : (
            <Field
              label="Approved template"
              hint="Can be sent outside the 24-hour window — only to customers who opted in."
              error={errors[`${k}.template_id`]}
            >
              <select
                className={`${selectClass} w-full`}
                value={action.template_id ?? ""}
                onChange={(e) => {
                  const t = templates.find((x) => x.id === e.target.value);
                  onChange({
                    template_id: e.target.value,
                    variables: {
                      header_text: t?.header_variables ? "" : null,
                      body: Array.from(
                        { length: t?.body_variables ?? 0 },
                        () => "",
                      ),
                      buttons: {},
                    },
                  });
                }}
              >
                <option value="">Choose…</option>
                {templates.map((t) => (
                  <option key={t.id} value={t.id} disabled={!t.usable}>
                    {t.name} ({t.language}){!t.usable ? " — not supported" : ""}
                  </option>
                ))}
              </select>
            </Field>
          )}
          {template && (
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-2">
                {template.header_variables > 0 && (
                  <Field
                    label="Header {{1}}"
                    error={errors[`${k}.variables.header_text`]}
                  >
                    <input
                      className={inputClass(
                        !!errors[`${k}.variables.header_text`],
                      )}
                      value={action.variables?.header_text ?? ""}
                      onChange={(e) =>
                        onChange({
                          variables: {
                            ...action.variables,
                            header_text: e.target.value,
                          },
                        })
                      }
                    />
                  </Field>
                )}
                {Array.from({ length: template.body_variables }, (_, vi) => (
                  <Field
                    key={vi}
                    label={`Body {{${vi + 1}}}`}
                    error={vi === 0 ? errors[`${k}.variables.body`] : undefined}
                  >
                    <input
                      className={inputClass(false)}
                      placeholder="e.g. {{contact.first_name}}"
                      value={action.variables?.body?.[vi] ?? ""}
                      onChange={(e) => {
                        const body = [...(action.variables?.body ?? [])];
                        body[vi] = e.target.value;
                        onChange({ variables: { ...action.variables, body } });
                      }}
                    />
                  </Field>
                ))}
                {template.buttons.map((b, bi) =>
                  b.needs_value ? (
                    <Field
                      key={bi}
                      label={`Button “${b.text}” value`}
                      error={errors[`${k}.variables.buttons.${bi}`]}
                    >
                      <input
                        className={inputClass(
                          !!errors[`${k}.variables.buttons.${bi}`],
                        )}
                        value={action.variables?.buttons?.[bi] ?? ""}
                        onChange={(e) =>
                          onChange({
                            variables: {
                              ...action.variables,
                              buttons: {
                                ...action.variables?.buttons,
                                [bi]: e.target.value,
                              },
                            },
                          })
                        }
                      />
                    </Field>
                  ) : null,
                )}
              </div>
              <TemplatePreview
                headerFormat={template.header_text ? "TEXT" : null}
                headerText={
                  template.header_text
                    ? fill(template.header_text, [
                        action.variables?.header_text ?? "",
                      ])
                    : null
                }
                body={fill(template.body, action.variables?.body ?? [])}
                footer={template.footer}
                buttons={template.buttons.map((b) => b.text)}
              />
            </div>
          )}
        </div>
      )}

      {(action.type === "assign_conversation" ||
        action.type === "assign_lead" ||
        action.type === "create_lead") && (
        <>
          <CheckList
            label={
              action.type === "create_lead"
                ? "Assign the new lead to (optional, round-robin)"
                : "Teammates (takes turns, round-robin)"
            }
            options={members
              .filter((m) => action.type !== "assign_conversation" || m.inbox)
              .map((m) => ({ id: m.id, name: m.name }))}
            value={action.user_ids ?? []}
            onChange={(ids) => onChange({ user_ids: ids })}
            error={errors[`${k}.user_ids`]}
          />
          {action.type !== "create_lead" && (
            <label className="flex items-center gap-2 text-sm text-slate-600">
              <input
                type="checkbox"
                checked={action.only_if_unassigned ?? true}
                onChange={(e) =>
                  onChange({ only_if_unassigned: e.target.checked })
                }
              />
              Only if not assigned yet
            </label>
          )}
        </>
      )}

      {action.type === "create_task" && (
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Reminder title" error={errors[`${k}.title`]}>
            <input
              className={inputClass(!!errors[`${k}.title`])}
              maxLength={200}
              value={action.title ?? ""}
              onChange={(e) => onChange({ title: e.target.value })}
            />
          </Field>
          <Field
            label="For"
            error={errors[`${k}.assign_to`] ?? errors[`${k}.user_id`]}
          >
            <div className="flex gap-2">
              <select
                className={`${selectClass} flex-1`}
                value={action.assign_to ?? "chat_assignee"}
                onChange={(e) =>
                  onChange({
                    assign_to: e.target.value as AutomationAction["assign_to"],
                  })
                }
              >
                <option value="chat_assignee">Chat's assigned agent</option>
                <option value="lead_owner">Lead owner</option>
                <option value="user">A specific teammate</option>
              </select>
              {action.assign_to === "user" && (
                <select
                  aria-label="Teammate"
                  className={`${selectClass} flex-1`}
                  value={action.user_id ?? ""}
                  onChange={(e) => onChange({ user_id: e.target.value })}
                >
                  <option value="">Choose…</option>
                  {members.map((m) => (
                    <option key={m.id} value={m.id}>
                      {m.name}
                    </option>
                  ))}
                </select>
              )}
            </div>
          </Field>
          <Field label="Due in (minutes)" error={errors[`${k}.due_in_minutes`]}>
            <input
              type="number"
              min={0}
              max={43200}
              className={inputClass(!!errors[`${k}.due_in_minutes`])}
              value={action.due_in_minutes ?? 60}
              onChange={(e) =>
                onChange({ due_in_minutes: Number(e.target.value) })
              }
            />
          </Field>
          <Field label="Priority">
            <select
              className={`${selectClass} w-full`}
              value={action.priority ?? "medium"}
              onChange={(e) =>
                onChange({
                  priority: e.target.value as AutomationAction["priority"],
                })
              }
            >
              <option value="low">Low</option>
              <option value="medium">Medium</option>
              <option value="high">High</option>
              <option value="urgent">Urgent</option>
            </select>
          </Field>
        </div>
      )}
    </div>
  );
}

// ───────────────────────── Logs ─────────────────────────

const TRIGGER_LABEL: Record<string, string> = {
  ...Object.fromEntries(Object.entries(TRIGGERS).map(([k, v]) => [k, v.label])),
  opt_out: "Customer opted out (STOP)",
  opt_in: "Customer opted in (START)",
};

function LogsPanel({
  automations,
  selected,
  onSelect,
}: {
  automations: Automation[];
  selected: string;
  onSelect: (id: string) => void;
}) {
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<AutomationLogPage | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      setResult(
        await automationService.logs({
          automation: selected || undefined,
          status: status || undefined,
          page,
        }),
      );
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [selected, status, page]);

  useEffect(() => {
    const t = setTimeout(load, 0);
    return () => clearTimeout(t);
  }, [load]);

  return (
    <Card>
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 p-4">
        <select
          aria-label="Automation"
          className={selectClass}
          value={selected}
          onChange={(e) => {
            onSelect(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All automations</option>
          {automations.map((a) => (
            <option key={a.id} value={a.id}>
              {a.name}
            </option>
          ))}
        </select>
        <select
          aria-label="Status"
          className={selectClass}
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">Any status</option>
          <option value="succeeded">Succeeded</option>
          <option value="partial">Partial</option>
          <option value="skipped">Skipped</option>
          <option value="failed">Failed</option>
        </select>
        <button
          type="button"
          className={buttonClass("secondary")}
          onClick={() => void load()}
        >
          Refresh
        </button>
      </div>

      {error ? (
        <div className="p-4">
          <ErrorBlock message={error} onRetry={load} />
        </div>
      ) : !result ? (
        <LoadingBlock />
      ) : result.data.length === 0 ? (
        <div className="p-6">
          <EmptyBlock
            title="No runs yet"
            description="Every time an automation runs — or is skipped for a policy reason — it shows up here."
          />
        </div>
      ) : (
        <>
          <ul className="divide-y divide-slate-100">
            {result.data.map((r) => (
              <li key={r.id} className="p-4 text-sm">
                <button
                  type="button"
                  className="flex w-full flex-col gap-1 text-left sm:flex-row sm:items-center sm:gap-4"
                  onClick={() => setOpen(open === r.id ? null : r.id)}
                  aria-expanded={open === r.id}
                >
                  <span className="w-40 shrink-0 text-xs text-slate-400">
                    {formatDateTime(r.created_at)}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="font-medium text-slate-800">
                      {r.automation
                        ? `${r.automation.name}${r.automation.deleted ? " (deleted)" : ""}`
                        : "System"}
                    </span>
                    <span className="text-slate-400">
                      {" "}
                      · {TRIGGER_LABEL[r.trigger] ?? r.trigger}
                    </span>
                    {r.contact && (
                      <span className="block truncate text-slate-500">
                        {r.contact.name || r.contact.phone}
                      </span>
                    )}
                    {r.reason && (
                      <span className="block text-xs text-slate-500">
                        {r.reason}
                      </span>
                    )}
                  </span>
                  <Pill status={r.status} />
                </button>
                {open === r.id && (
                  <div className="mt-3 space-y-1 rounded-lg bg-slate-50 p-3 sm:ml-44">
                    {r.results.length === 0 && (
                      <p className="text-xs text-slate-500">No actions ran.</p>
                    )}
                    {r.results.map((x, i) => (
                      <p key={i} className="flex items-start gap-2 text-xs">
                        <Pill status={x.status} />
                        <span className="text-slate-600">
                          <b>
                            {ACTIONS[x.type as AutomationActionType] ?? x.type}:
                          </b>{" "}
                          {x.detail}
                        </span>
                      </p>
                    ))}
                    {r.conversation_id && (
                      <Link
                        to="/inbox"
                        className="inline-block pt-1 text-xs font-medium text-brand-700 hover:underline"
                      >
                        Open inbox
                      </Link>
                    )}
                  </div>
                )}
              </li>
            ))}
          </ul>
          {result.meta.last_page > 1 && (
            <div className="flex items-center justify-between border-t border-slate-100 p-4 text-sm text-slate-500">
              <span>
                Page {result.meta.current_page} of {result.meta.last_page} ·{" "}
                {result.meta.total} runs
              </span>
              <div className="flex gap-2">
                <button
                  type="button"
                  className={buttonClass("secondary")}
                  disabled={page <= 1}
                  onClick={() => setPage((p) => p - 1)}
                >
                  Previous
                </button>
                <button
                  type="button"
                  className={buttonClass("secondary")}
                  disabled={page >= result.meta.last_page}
                  onClick={() => setPage((p) => p + 1)}
                >
                  Next
                </button>
              </div>
            </div>
          )}
        </>
      )}
    </Card>
  );
}
