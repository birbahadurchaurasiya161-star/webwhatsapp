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
import {
  ActionEditor,
  TriggerFields,
  type Errors,
} from "@/components/automation/AutomationFields";
import { Field } from "@/components/whatsapp/TemplateParts";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import {
  ACTIONS,
  PRESETS,
  TRIGGERS,
  blankAction,
  defaultConditions,
  triggerSummary,
} from "@/lib/automationRules";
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

const STATUS_TONE: Record<string, string> = {
  succeeded: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  partial: "bg-amber-50 text-amber-800 ring-amber-200",
  skipped: "bg-slate-100 text-slate-600 ring-slate-200",
  failed: "bg-rose-50 text-rose-700 ring-rose-200",
  done: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  waiting: "bg-violet-50 text-violet-700 ring-violet-200",
  info: "bg-sky-50 text-sky-700 ring-sky-200",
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
            <div className="flex gap-2">
              <Link
                to="/automation/flow/new"
                className={buttonClass("secondary")}
              >
                New flow (visual)
              </Link>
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
            </div>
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
                        {a.definition_version >= 2 && a.graph
                          ? `Visual flow · ${a.graph.nodes.length - 1} steps · `
                          : ""}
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
                          <Link
                            to={`/automation/flow/${a.id}`}
                            className={buttonClass("secondary")}
                          >
                            {a.definition_version >= 2
                              ? "Edit flow"
                              : "Open in flow builder"}
                          </Link>
                          {a.definition_version < 2 && (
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
                          )}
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
    const ok = meta.actions_by_trigger[t];
    setDraft((d) => ({
      ...d,
      trigger: t,
      conditions: defaultConditions(t),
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

  return (
    <Modal
      title={id ? "Edit automation" : "New automation"}
      open
      onClose={onClose}
      wide
    >
      <form onSubmit={submit} className="@container space-y-5" noValidate>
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
          <TriggerFields
            trigger={draft.trigger}
            conditions={draft.conditions}
            meta={meta}
            errors={errors}
            onTrigger={changeTrigger}
            setCond={setCond}
          />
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
          <option value="waiting">Waiting</option>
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
                            {x.type === "condition"
                              ? "Check"
                              : x.type === "wait"
                                ? "Wait"
                                : (ACTIONS[x.type as AutomationActionType] ??
                                  x.type)}
                            :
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
