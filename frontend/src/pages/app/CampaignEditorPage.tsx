import { useEffect, useMemo, useState } from "react";
import { Link, useNavigate, useParams } from "react-router";
import { AlertIcon, SpinnerIcon } from "@/components/icons";
import {
  Card,
  ErrorBlock,
  LoadingBlock,
  PageHeader,
} from "@/components/ui/panel";
import { Field, TemplatePreview } from "@/components/whatsapp/TemplateParts";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { inputClass } from "@/lib/formStyles";
import { fill } from "@/lib/templateText";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { campaignService } from "@/services/campaignService";
import type {
  AudiencePreview,
  CampaignAudience,
  CampaignDraft,
  CampaignOptions,
} from "@/types/campaign";

const EMPTY: CampaignDraft = {
  name: "",
  whatsapp_number_id: null,
  template_id: "",
  variables: { header_text: null, body: [], buttons: {} },
  audience: {},
  rate_per_minute: 60,
};

function Chips({
  label,
  options,
  value,
  onChange,
}: {
  label: string;
  options: { id: string; name: string }[];
  value: string[];
  onChange: (v: string[]) => void;
}) {
  if (options.length === 0) return null;
  return (
    <fieldset className="text-sm">
      <legend className="mb-1 font-medium text-slate-700">{label}</legend>
      <div className="flex flex-wrap gap-2">
        {options.map((o) => {
          const on = value.includes(o.id);
          return (
            <label
              key={o.id}
              className={`cursor-pointer rounded-full border px-3 py-1 ${on ? "border-brand-300 bg-brand-50 text-brand-800" : "border-slate-200 text-slate-600 hover:bg-slate-50"}`}
            >
              <input
                type="checkbox"
                className="sr-only"
                checked={on}
                onChange={(e) =>
                  onChange(
                    e.target.checked
                      ? [...value, o.id]
                      : value.filter((x) => x !== o.id),
                  )
                }
              />
              {o.name}
            </label>
          );
        })}
      </div>
    </fieldset>
  );
}

/** New / edit campaign (draft) → send now or schedule */
export function CampaignEditorPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [options, setOptions] = useState<CampaignOptions | null>(null);
  const [draft, setDraft] = useState<CampaignDraft>(EMPTY);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [preview, setPreview] = useState<AudiencePreview | null>(null);
  const [previewing, setPreviewing] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState<"draft" | "send" | null>(null);
  // पहली save के बाद id याद रखो — schedule fail हो तो दोबारा click पर नया draft न बने
  const [savedId, setSavedId] = useState<string | null>(id ?? null);
  const [when, setWhen] = useState<"now" | "later">("now");
  const [sendAt, setSendAt] = useState("");

  useEffect(() => {
    let alive = true;
    (async () => {
      try {
        const opts = await campaignService.options();
        if (!alive) return;
        setOptions(opts);
        if (id) {
          const c = await campaignService.get(id);
          if (!alive) return;
          if (c.status !== "draft") {
            navigate(`/campaigns/${id}`, { replace: true });
            return;
          }
          setDraft({
            name: c.name,
            whatsapp_number_id: c.number?.id ?? null,
            template_id: c.template.id ?? "",
            variables: {
              header_text: c.template_variables.header_text ?? null,
              body: c.template_variables.body ?? [],
              buttons: c.template_variables.buttons ?? {},
            },
            audience: c.audience_filter,
            rate_per_minute: c.rate_per_minute,
          });
        } else if (opts.numbers[0]) {
          setDraft((d) => ({ ...d, whatsapp_number_id: opts.numbers[0].id }));
        }
      } catch (e) {
        if (alive) setLoadError(getErrorMessage(e));
      }
    })();
    return () => {
      alive = false;
    };
  }, [id, navigate]);

  const number = options?.numbers.find(
    (n) => n.id === draft.whatsapp_number_id,
  );
  const templates = useMemo(
    () =>
      (options?.templates ?? []).filter(
        (t) => !number || t.account_id === number.account_id,
      ),
    [options, number],
  );
  const template = templates.find((t) => t.id === draft.template_id);

  // Audience preview (debounced)
  const audienceKey = JSON.stringify([draft.audience, draft.template_id]);
  useEffect(() => {
    if (!options) return;
    const t = setTimeout(async () => {
      setPreviewing(true);
      try {
        setPreview(
          await campaignService.preview(draft.audience, draft.template_id),
        );
      } catch {
        setPreview(null);
      } finally {
        setPreviewing(false);
      }
    }, 400);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [audienceKey, options]);

  const setAud = (patch: Partial<CampaignAudience>) =>
    setDraft((d) => ({ ...d, audience: { ...d.audience, ...patch } }));

  async function save(mode: "draft" | "send") {
    setSaving(mode);
    setErrors({});
    setFormError(null);
    try {
      const saved = await campaignService.save(savedId, draft);
      setSavedId(saved.id);
      if (mode === "send") {
        await campaignService.schedule(
          saved.id,
          when === "later" && sendAt ? new Date(sendAt).toISOString() : null,
        );
      }
      navigate(`/campaigns/${saved.id}`);
    } catch (e) {
      const v = getValidationErrors(e);
      if (v) setErrors(v);
      setFormError(getErrorMessage(e));
    } finally {
      setSaving(null);
    }
  }

  if (loadError) return <ErrorBlock message={loadError} />;
  if (!options) return <LoadingBlock />;

  if (options.numbers.length === 0) {
    return (
      <Card className="p-6 text-center text-sm text-slate-600">
        Connect a WhatsApp number in{" "}
        <Link
          to="/integrations"
          className="font-medium text-brand-700 underline"
        >
          Integrations
        </Link>{" "}
        before creating a campaign.
      </Card>
    );
  }

  const a = draft.audience;
  const reasons = options.reasons;

  return (
    <div className="space-y-6">
      <PageHeader
        title={id ? "Edit campaign" : "New campaign"}
        description="Only Meta-approved templates, only to contacts who opted in."
        actions={
          <Link to="/campaigns" className={buttonClass("secondary")}>
            Back to campaigns
          </Link>
        }
      />

      <div className="grid gap-6 lg:grid-cols-[1fr_20rem]">
        <div className="space-y-6">
          {/* 1. Message */}
          <Card className="space-y-4 p-5">
            <h2 className="font-semibold text-slate-900">1. Message</h2>
            <Field label="Campaign name" error={errors.name}>
              <input
                className={inputClass(!!errors.name)}
                maxLength={150}
                value={draft.name}
                placeholder="e.g. Diwali offer 2026"
                onChange={(e) => setDraft({ ...draft, name: e.target.value })}
              />
            </Field>
            <div className="grid gap-4 sm:grid-cols-2">
              <Field
                label="Send from"
                error={errors.whatsapp_number_id}
                hint={
                  number
                    ? `${number.limit_known ? "" : "Limit not reported yet — assuming "}${number.daily_limit ?? "Unlimited"} customers / 24h · ${number.remaining_today >= 10_000_000 ? "no limit" : `${number.remaining_today} left`}${number.quality ? ` · quality ${number.quality}` : ""}`
                    : undefined
                }
              >
                <select
                  className={`${selectClass} w-full`}
                  value={draft.whatsapp_number_id ?? ""}
                  onChange={(e) =>
                    setDraft({
                      ...draft,
                      whatsapp_number_id: Number(e.target.value),
                      template_id: "",
                    })
                  }
                >
                  {options.numbers.map((n) => (
                    <option key={n.id} value={n.id}>
                      {n.name} ({n.phone})
                    </option>
                  ))}
                </select>
              </Field>
              <Field label="Approved template" error={errors.template_id}>
                <select
                  className={`${selectClass} w-full`}
                  value={draft.template_id}
                  onChange={(e) => {
                    const t = templates.find((x) => x.id === e.target.value);
                    setDraft({
                      ...draft,
                      template_id: e.target.value,
                      variables: {
                        header_text: t?.header_variables ? "" : null,
                        body: Array.from(
                          { length: t?.body_variables ?? 0 },
                          (_, i) => (i === 0 ? "{{contact.first_name}}" : ""),
                        ),
                        buttons: {},
                      },
                    });
                  }}
                >
                  <option value="">Choose…</option>
                  {templates.map((t) => (
                    <option key={t.id} value={t.id} disabled={!t.usable}>
                      {t.name} ({t.language}, {t.category.toLowerCase()})
                      {!t.usable ? " — not supported" : ""}
                    </option>
                  ))}
                </select>
              </Field>
            </div>
            {templates.length === 0 && (
              <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
                No Meta-approved templates for this number’s account.{" "}
                <Link to="/templates" className="font-medium underline">
                  Create or sync templates
                </Link>
                .
              </p>
            )}
            {template && (
              <div className="grid gap-4 sm:grid-cols-2">
                <div className="space-y-3">
                  {template.header_variables > 0 && (
                    <Field
                      label="Header {{1}}"
                      error={errors["variables.header_text"]}
                    >
                      <input
                        className={inputClass(
                          !!errors["variables.header_text"],
                        )}
                        value={draft.variables.header_text ?? ""}
                        onChange={(e) =>
                          setDraft({
                            ...draft,
                            variables: {
                              ...draft.variables,
                              header_text: e.target.value,
                            },
                          })
                        }
                      />
                    </Field>
                  )}
                  {Array.from({ length: template.body_variables }, (_, i) => (
                    <Field
                      key={i}
                      label={`Body {{${i + 1}}}`}
                      error={i === 0 ? errors["variables.body"] : undefined}
                    >
                      <input
                        className={inputClass(false)}
                        value={draft.variables.body[i] ?? ""}
                        onChange={(e) => {
                          const body = [...draft.variables.body];
                          body[i] = e.target.value;
                          setDraft({
                            ...draft,
                            variables: { ...draft.variables, body },
                          });
                        }}
                      />
                    </Field>
                  ))}
                  {template.buttons.map((b, i) =>
                    b.needs_value ? (
                      <Field
                        key={i}
                        label={`Button “${b.text}” value`}
                        error={errors[`variables.buttons.${i}`]}
                      >
                        <input
                          className={inputClass(
                            !!errors[`variables.buttons.${i}`],
                          )}
                          value={draft.variables.buttons[i] ?? ""}
                          onChange={(e) =>
                            setDraft({
                              ...draft,
                              variables: {
                                ...draft.variables,
                                buttons: {
                                  ...draft.variables.buttons,
                                  [i]: e.target.value,
                                },
                              },
                            })
                          }
                        />
                      </Field>
                    ) : null,
                  )}
                  <p className="text-xs text-slate-400">
                    Personalise with {"{{contact.name}}"},{" "}
                    {"{{contact.first_name}}"}, {"{{business.name}}"}.
                  </p>
                </div>
                <TemplatePreview
                  headerFormat={template.header_text ? "TEXT" : null}
                  headerText={
                    template.header_text
                      ? fill(template.header_text, [
                          draft.variables.header_text ?? "",
                        ])
                      : null
                  }
                  body={fill(template.body, draft.variables.body)}
                  footer={template.footer}
                  buttons={template.buttons.map((b) => b.text)}
                />
              </div>
            )}
          </Card>

          {/* 2. Audience */}
          <Card className="space-y-4 p-5">
            <div>
              <h2 className="font-semibold text-slate-900">2. Audience</h2>
              <p className="text-sm text-slate-500">
                No list chosen = all contacts. Filters narrow it down.{" "}
                <Link
                  to="/contacts/lists"
                  className="text-brand-700 hover:underline"
                >
                  Manage lists
                </Link>
              </p>
            </div>
            {errors["audience.list_ids"] && (
              <p className="text-xs text-rose-600">
                {errors["audience.list_ids"]}
              </p>
            )}
            <Chips
              label="Send to these lists"
              options={options.lists}
              value={a.list_ids ?? []}
              onChange={(v) => setAud({ list_ids: v })}
            />
            <Chips
              label="Leave out these lists"
              options={options.lists}
              value={a.exclude_list_ids ?? []}
              onChange={(v) => setAud({ exclude_list_ids: v })}
            />
            <Chips
              label="Contact source"
              options={options.sources.map((s) => ({ id: s, name: s }))}
              value={a.sources ?? []}
              onChange={(v) => setAud({ sources: v })}
            />
            <Chips
              label="Country"
              options={options.country_codes.map((s) => ({ id: s, name: s }))}
              value={a.country_codes ?? []}
              onChange={(v) => setAud({ country_codes: v })}
            />
            <Chips
              label="Contact owner"
              options={options.owners}
              value={a.owner_ids ?? []}
              onChange={(v) => setAud({ owner_ids: v })}
            />
            <Chips
              label="Has a lead with status"
              options={options.lead_statuses.map((s) => ({
                id: s,
                name: s.replace("_", " "),
              }))}
              value={a.lead_statuses ?? []}
              onChange={(v) => setAud({ lead_statuses: v })}
            />
            <div className="grid gap-3 sm:grid-cols-3">
              <Field
                label="Chatted in the last (days)"
                error={errors["audience.active_within_days"]}
              >
                <input
                  type="number"
                  min={1}
                  className={inputClass(false)}
                  value={a.active_within_days ?? ""}
                  placeholder="Any time"
                  onChange={(e) =>
                    setAud({
                      active_within_days: e.target.value
                        ? Number(e.target.value)
                        : undefined,
                    })
                  }
                />
              </Field>
              <Field label="Added from" error={errors["audience.created_from"]}>
                <input
                  type="date"
                  className={inputClass(false)}
                  value={a.created_from ?? ""}
                  onChange={(e) =>
                    setAud({ created_from: e.target.value || undefined })
                  }
                />
              </Field>
              <Field label="Added to" error={errors["audience.created_to"]}>
                <input
                  type="date"
                  className={inputClass(false)}
                  value={a.created_to ?? ""}
                  onChange={(e) =>
                    setAud({ created_to: e.target.value || undefined })
                  }
                />
              </Field>
            </div>
          </Card>

          {/* 3. Sending */}
          <Card className="space-y-4 p-5">
            <h2 className="font-semibold text-slate-900">3. Sending</h2>
            <div className="flex flex-wrap gap-4 text-sm">
              <label className="flex items-center gap-2">
                <input
                  type="radio"
                  checked={when === "now"}
                  onChange={() => setWhen("now")}
                />
                Send now
              </label>
              <label className="flex items-center gap-2">
                <input
                  type="radio"
                  checked={when === "later"}
                  onChange={() => setWhen("later")}
                />
                Schedule for later
              </label>
            </div>
            {when === "later" && (
              <Field label="Send at (your local time)" error={errors.send_at}>
                <input
                  type="datetime-local"
                  className={`${inputClass(!!errors.send_at)} max-w-xs`}
                  value={sendAt}
                  onChange={(e) => setSendAt(e.target.value)}
                />
              </Field>
            )}
            <Field
              label="Sending speed"
              hint="Messages go out gradually. Slower sending is gentler on your number’s quality rating."
              error={errors.rate_per_minute}
            >
              <select
                className={`${selectClass} max-w-xs`}
                value={draft.rate_per_minute}
                onChange={(e) =>
                  setDraft({
                    ...draft,
                    rate_per_minute: Number(e.target.value),
                  })
                }
              >
                {[10, 30, 60, 120, 300, 600].map((r) => (
                  <option key={r} value={r}>
                    {r} messages / minute
                  </option>
                ))}
              </select>
            </Field>
          </Card>

          {formError && (
            <p className="flex items-start gap-2 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
              <AlertIcon className="mt-0.5 size-4 shrink-0" />
              {formError}
            </p>
          )}
          <div className="flex flex-wrap justify-end gap-2">
            <button
              type="button"
              className={buttonClass("secondary")}
              disabled={!!saving}
              onClick={() => save("draft")}
            >
              {saving === "draft" && (
                <SpinnerIcon className="size-4 animate-spin" />
              )}
              Save draft
            </button>
            <button
              type="button"
              className={buttonClass("primary")}
              disabled={
                !!saving ||
                !preview ||
                preview.eligible === 0 ||
                (when === "later" && !sendAt)
              }
              onClick={() => save("send")}
            >
              {saving === "send" && (
                <SpinnerIcon className="size-4 animate-spin" />
              )}
              {when === "now"
                ? `Send to ${preview?.eligible ?? 0} contacts`
                : "Schedule campaign"}
            </button>
          </div>
        </div>

        {/* Audience summary */}
        <aside className="lg:sticky lg:top-4 lg:self-start">
          <Card className="space-y-3 p-5 text-sm">
            <h2 className="flex items-center gap-2 font-semibold text-slate-900">
              Who will receive it
              {previewing && (
                <SpinnerIcon className="size-4 animate-spin text-slate-400" />
              )}
            </h2>
            {!preview ? (
              <p className="text-slate-500">Calculating…</p>
            ) : (
              <>
                <p className="text-3xl font-semibold text-brand-700">
                  {preview.eligible}
                </p>
                <p className="text-slate-500">
                  eligible of {preview.matched} matching contacts
                </p>
                {Object.keys(preview.excluded).length > 0 && (
                  <div className="space-y-1 border-t border-slate-100 pt-3">
                    <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                      Left out
                    </p>
                    {Object.entries(preview.excluded).map(([k, n]) => (
                      <p
                        key={k}
                        className="flex justify-between gap-2 text-slate-600"
                      >
                        <span>{reasons[k] ?? k}</span>
                        <span className="font-medium">{n}</span>
                      </p>
                    ))}
                  </div>
                )}
                {preview.excluded.no_opt_in > 0 && (
                  <p className="rounded-lg bg-slate-50 p-2 text-xs text-slate-500">
                    WhatsApp requires opt-in before you message customers first.
                    Record consent on a{" "}
                    <Link
                      to="/contacts/lists"
                      className="text-brand-700 underline"
                    >
                      contact list
                    </Link>{" "}
                    once customers have agreed.
                  </p>
                )}
                {number && preview.eligible > number.remaining_today && (
                  <p className="rounded-lg bg-amber-50 p-2 text-xs text-amber-900 ring-1 ring-amber-200">
                    This is more than the {number.remaining_today} new customers
                    this number can message in the next 24 hours. The rest are
                    sent automatically as the limit frees up.
                  </p>
                )}
                {preview.marketing && (
                  <p className="text-xs text-slate-400">
                    Marketing template: contacts who stopped marketing messages,
                    US numbers, and anyone who got a marketing campaign in the
                    last {options.frequency_cap_hours} hours are left out.
                  </p>
                )}
              </>
            )}
          </Card>
        </aside>
      </div>
    </div>
  );
}
