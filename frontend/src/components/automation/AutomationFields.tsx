import { Link } from "react-router";
import { Field, TemplatePreview } from "@/components/whatsapp/TemplateParts";
import { ACTIONS, DAYS, DAY_LABEL, TRIGGERS } from "@/lib/automationRules";
import { inputClass } from "@/lib/formStyles";
import { fill } from "@/lib/templateText";
import { selectClass } from "@/lib/uiStyles";
import type {
  AutomationAction,
  AutomationActionType,
  AutomationConditions,
  AutomationListMeta,
  AutomationTrigger,
} from "@/types/automation";

export type Errors = Record<string, string>;

/** Trigger picker + its settings (keywords, hours, wait, sources, numbers) */
export function TriggerFields({
  trigger,
  conditions: c,
  meta,
  errors,
  onTrigger,
  setCond,
}: {
  trigger: AutomationTrigger;
  conditions: AutomationConditions;
  meta: AutomationListMeta;
  errors: Errors;
  onTrigger: (t: AutomationTrigger) => void;
  setCond: (patch: Partial<AutomationConditions>) => void;
}) {
  const inbound = ["keyword", "welcome", "outside_hours"].includes(trigger);

  return (
    <>
      <Field
        label="Trigger"
        hint={TRIGGERS[trigger].help}
        error={errors.trigger}
      >
        <select
          className={`${selectClass} w-full`}
          value={trigger}
          onChange={(e) => onTrigger(e.target.value as AutomationTrigger)}
        >
          {(Object.keys(TRIGGERS) as AutomationTrigger[]).map((t) => (
            <option key={t} value={t}>
              {TRIGGERS[t].label}
            </option>
          ))}
        </select>
      </Field>

      {trigger === "keyword" && (
        <KeywordFields
          conditions={c}
          meta={meta}
          errors={errors}
          setCond={setCond}
        />
      )}

      {trigger === "welcome" && (
        <Field
          label="Also welcome customers returning after (days)"
          hint="0 = only the very first message."
          error={errors["conditions.returning_after_days"]}
        >
          <input
            type="number"
            min={0}
            max={365}
            className={inputClass(!!errors["conditions.returning_after_days"])}
            value={c.returning_after_days ?? 0}
            onChange={(e) =>
              setCond({ returning_after_days: Number(e.target.value) })
            }
          />
        </Field>
      )}

      {trigger === "outside_hours" && (
        <HoursFields
          conditions={c}
          meta={meta}
          errors={errors}
          setCond={setCond}
        />
      )}

      {(trigger === "unanswered" || trigger === "no_customer_reply") && (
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
            onChange={(e) => setCond({ after_minutes: Number(e.target.value) })}
          />
        </Field>
      )}

      {trigger === "lead_created" && (meta.lead_sources ?? []).length > 0 && (
        <CheckList
          label="Only leads from these sources (none = all)"
          options={(meta.lead_sources ?? []).map((s) => ({
            id: String(s.id),
            name: s.name,
          }))}
          value={(c.lead_source_ids ?? []).map(String)}
          onChange={(ids) => setCond({ lead_source_ids: ids.map(Number) })}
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
    </>
  );
}

export function CheckList({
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

export function ActionEditor({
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
          className={`${selectClass} min-w-0 flex-1`}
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
            <div className="grid gap-3 @md:grid-cols-2">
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
        <div className="grid gap-3 @md:grid-cols-2">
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

/** Keywords + match mode (trigger settings and flow conditions) */
export function KeywordFields({
  conditions: c,
  meta,
  errors,
  setCond,
}: {
  conditions: Pick<
    AutomationConditions,
    "keywords" | "match" | "timezone" | "days"
  >;
  meta: AutomationListMeta;
  /** Keys like conditions.keywords / conditions.days.mon */
  errors: Errors;
  setCond: (patch: Partial<AutomationConditions>) => void;
}) {
  return (
    <div className="grid gap-3 @md:grid-cols-[1fr_12rem]">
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
              keywords: e.target.value.split(",").map((k) => k.trimStart()),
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
              match: e.target.value as "contains" | "exact" | "starts_with",
            })
          }
        >
          <option value="contains">Contains the word</option>
          <option value="exact">Is exactly</option>
          <option value="starts_with">Starts with</option>
        </select>
      </Field>
    </div>
  );
}

/** Weekly business hours (trigger settings and flow conditions) */
export function HoursFields({
  conditions: c,
  meta,
  errors,
  setCond,
}: {
  conditions: Pick<
    AutomationConditions,
    "keywords" | "match" | "timezone" | "days"
  >;
  meta: AutomationListMeta;
  /** Keys like conditions.keywords / conditions.days.mon */
  errors: Errors;
  setCond: (patch: Partial<AutomationConditions>) => void;
}) {
  return (
    <div className="space-y-2">
      <p className="text-xs text-slate-500">
        Business hours ({c.timezone || meta.timezone}). Days left empty count as
        closed.
      </p>
      {errors["conditions.days"] && (
        <p className="text-xs text-rose-600">{errors["conditions.days"]}</p>
      )}
      {DAYS.map((d) => {
        const v = c.days?.[d] ?? null;
        return (
          <div key={d} className="flex flex-wrap items-center gap-2 text-sm">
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
  );
}
