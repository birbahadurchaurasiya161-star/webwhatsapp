import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router";
import {
  AlertIcon,
  CloseIcon,
  RefreshIcon,
  SearchIcon,
  SpinnerIcon,
} from "@/components/icons";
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
  Field,
  TemplatePreview,
  TemplateStatusBadge,
} from "@/components/whatsapp/TemplateParts";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { REJECTION_HINTS, fill } from "@/lib/templateText";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { whatsappTemplateService } from "@/services/whatsappTemplateService";
import type {
  WhatsAppTemplate,
  WhatsAppTemplateDraft,
  WhatsAppTemplateDraftButton,
  WhatsAppTemplateList,
} from "@/types/whatsapp";

const STATUS_TABS = [
  { value: "", label: "All" },
  { value: "APPROVED", label: "Approved" },
  { value: "PENDING", label: "Pending" },
  { value: "REJECTED", label: "Rejected" },
];

/** WhatsApp message templates — status हमेशा Meta से (sync / webhook) */
export function WhatsAppTemplatesPage() {
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [search, setSearch] = useState("");
  const [result, setResult] = useState<WhatsAppTemplateList | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [syncing, setSyncing] = useState(false);
  const [creating, setCreating] = useState(false);
  const [viewing, setViewing] = useState<WhatsAppTemplate | null>(null);

  const load = useCallback(async () => {
    try {
      setError(null);
      setResult(
        await whatsappTemplateService.list({
          status: status || undefined,
          category: category || undefined,
          search: search.trim() || undefined,
        }),
      );
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [status, category, search]);

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  async function sync() {
    setSyncing(true);
    setNotice(null);
    try {
      setNotice({
        tone: "success",
        text: await whatsappTemplateService.sync(),
      });
      await load();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setSyncing(false);
    }
  }

  async function remove(t: WhatsAppTemplate) {
    if (
      !window.confirm(
        `Delete “${t.name}” (${t.language_label}) from Meta? This cannot be undone, and the same name cannot be reused for 30 days.`,
      )
    )
      return;
    try {
      setNotice({
        tone: "success",
        text: await whatsappTemplateService.remove(t.id),
      });
      setViewing(null);
      await load();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    }
  }

  const manage = result?.meta.abilities.manage ?? false;
  const noAccount = result && result.meta.accounts.length === 0;
  const counts = result?.meta.counts ?? {};

  return (
    <div className="space-y-6">
      <PageHeader
        title="Message templates"
        description="Templates are reviewed by Meta. Only approved templates can be sent — for example to start a chat or reply after the 24-hour window."
        actions={
          manage && !noAccount ? (
            <>
              <button
                type="button"
                className={buttonClass("secondary")}
                onClick={sync}
                disabled={syncing}
              >
                {syncing ? (
                  <SpinnerIcon className="size-4 animate-spin" />
                ) : (
                  <RefreshIcon className="size-4" />
                )}
                Sync from Meta
              </button>
              <button
                type="button"
                className={buttonClass("primary")}
                onClick={() => setCreating(true)}
              >
                New template
              </button>
            </>
          ) : undefined
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {noAccount ? (
        <Card className="p-6">
          <EmptyBlock
            title="Connect WhatsApp first"
            description="Templates belong to a WhatsApp Business Account. Connect one in Integrations, then sync or create templates here."
          />
          <div className="mt-4 text-center">
            <Link to="/integrations" className={buttonClass("primary")}>
              Go to Integrations
            </Link>
          </div>
        </Card>
      ) : (
        <Card>
          <div className="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center lg:justify-between">
            <div className="flex flex-wrap gap-1" role="tablist">
              {STATUS_TABS.map((t) => (
                <button
                  key={t.value}
                  type="button"
                  role="tab"
                  aria-selected={status === t.value}
                  onClick={() => setStatus(t.value)}
                  className={`rounded-lg px-3 py-1.5 text-sm font-medium ${status === t.value ? "bg-brand-50 text-brand-700" : "text-slate-600 hover:bg-slate-50"}`}
                >
                  {t.label}
                  {t.value && counts[t.value] !== undefined && (
                    <span className="ml-1 text-xs text-slate-400">
                      {counts[t.value]}
                    </span>
                  )}
                </button>
              ))}
            </div>
            <div className="flex flex-wrap gap-2">
              <select
                className={selectClass}
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                aria-label="Category"
              >
                <option value="">All categories</option>
                <option value="MARKETING">Marketing</option>
                <option value="UTILITY">Utility</option>
                <option value="AUTHENTICATION">Authentication</option>
              </select>
              <label className="relative">
                <span className="sr-only">Search templates</span>
                <SearchIcon className="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                <input
                  className={`${inputClass(false)} !py-2 pl-9`}
                  placeholder="Search by name"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                />
              </label>
            </div>
          </div>

          {error ? (
            <ErrorBlock message={error} onRetry={load} />
          ) : !result ? (
            <LoadingBlock />
          ) : result.data.length === 0 ? (
            <EmptyBlock
              title="No templates here"
              description={
                manage
                  ? "Click “Sync from Meta” to load templates from WhatsApp Manager, or create a new one."
                  : "Ask an admin to sync or create templates."
              }
            />
          ) : (
            <div className="overflow-x-auto">
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <th className="px-4 py-3">Name</th>
                    <th className="px-4 py-3">Category</th>
                    <th className="px-4 py-3">Language</th>
                    <th className="px-4 py-3">Status (from Meta)</th>
                    <th className="px-4 py-3">Content</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {result.data.map((t) => (
                    <tr
                      key={t.id}
                      className="cursor-pointer align-top hover:bg-slate-50"
                      onClick={() => setViewing(t)}
                    >
                      <td className="px-4 py-3">
                        <button
                          type="button"
                          className="font-medium text-slate-900 hover:text-brand-700"
                        >
                          {t.name}
                        </button>
                        {t.account && result.meta.accounts.length > 1 && (
                          <div className="text-xs text-slate-400">
                            {t.account.name}
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3 text-slate-600 capitalize">
                        {t.category.toLowerCase()}
                      </td>
                      <td className="px-4 py-3 text-slate-600">
                        {t.language_label}
                      </td>
                      <td className="px-4 py-3">
                        <TemplateStatusBadge status={t.status} />
                        {t.status === "REJECTED" && (
                          <div className="mt-1 max-w-56 text-xs text-rose-700">
                            {t.rejected_reason
                              ? (REJECTION_HINTS[t.rejected_reason] ??
                                t.rejected_reason)
                              : "Meta did not give a reason."}
                          </div>
                        )}
                      </td>
                      <td className="max-w-md px-4 py-3 text-slate-600">
                        <p className="line-clamp-2">{t.body}</p>
                        <p className="mt-0.5 text-xs text-slate-400">
                          {[
                            t.header_format &&
                              `${t.header_format.toLowerCase()} header`,
                            t.body_variables > 0 &&
                              `${t.body_variables} variable${t.body_variables > 1 ? "s" : ""}`,
                            t.footer && "footer",
                            t.buttons.length > 0 &&
                              `${t.buttons.length} button${t.buttons.length > 1 ? "s" : ""}`,
                          ]
                            .filter(Boolean)
                            .join(" · ")}
                        </p>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {result.meta.last_synced_at && (
                <p className="px-4 py-3 text-xs text-slate-400">
                  Last synced with Meta{" "}
                  {formatDateTime(result.meta.last_synced_at)}. Status changes
                  also arrive automatically from Meta webhooks.
                </p>
              )}
            </div>
          )}
        </Card>
      )}

      {viewing && (
        <TemplateDetails
          t={viewing}
          canDelete={manage}
          onDelete={() => remove(viewing)}
          onClose={() => setViewing(null)}
        />
      )}

      {creating && result && (
        <CreateTemplateModal
          accounts={result.meta.accounts}
          languages={result.meta.languages}
          onClose={() => setCreating(false)}
          onCreated={async (message) => {
            setCreating(false);
            setNotice({ tone: "success", text: message });
            await load();
          }}
        />
      )}
    </div>
  );
}

function TemplateDetails({
  t,
  canDelete,
  onDelete,
  onClose,
}: {
  t: WhatsAppTemplate;
  canDelete: boolean;
  onDelete: () => void;
  onClose: () => void;
}) {
  return (
    <Modal title={t.name} open onClose={onClose} wide>
      <div className="grid gap-5 md:grid-cols-2">
        <dl className="space-y-3 text-sm">
          <div>
            <dt className="text-slate-500">Status (from Meta)</dt>
            <dd className="mt-1">
              <TemplateStatusBadge status={t.status} />
            </dd>
          </div>
          {t.status === "REJECTED" && (
            <div className="rounded-lg bg-rose-50 p-3 text-rose-800 ring-1 ring-rose-200">
              <p className="font-medium">Why Meta rejected it</p>
              <p className="mt-1">
                {t.rejected_reason
                  ? (REJECTION_HINTS[t.rejected_reason] ?? t.rejected_reason)
                  : "Meta did not give a reason."}
                {t.rejected_reason && (
                  <span className="text-rose-500"> ({t.rejected_reason})</span>
                )}
              </p>
              <p className="mt-1 text-xs">
                Fix the content and submit it again with a new name, or appeal
                in WhatsApp Manager.
              </p>
            </div>
          )}
          {t.status === "PENDING" && (
            <p className="rounded-lg bg-amber-50 p-3 text-amber-900 ring-1 ring-amber-200">
              Meta is reviewing this template (usually minutes, sometimes up to
              24 hours). It can be sent once Meta approves it.
            </p>
          )}
          <div className="grid grid-cols-2 gap-3">
            <div>
              <dt className="text-slate-500">Category</dt>
              <dd className="capitalize">{t.category.toLowerCase()}</dd>
            </div>
            <div>
              <dt className="text-slate-500">Language</dt>
              <dd>
                {t.language_label}{" "}
                <span className="text-slate-400">({t.language})</span>
              </dd>
            </div>
            {t.quality_score && (
              <div>
                <dt className="text-slate-500">Quality</dt>
                <dd className="capitalize">{t.quality_score.toLowerCase()}</dd>
              </div>
            )}
            <div>
              <dt className="text-slate-500">Variables</dt>
              <dd>{t.body_variables + t.header_variables}</dd>
            </div>
          </div>
          {t.unsupported_reason && (
            <p className="flex gap-2 text-xs text-slate-500">
              <AlertIcon className="size-4 shrink-0" />
              {t.unsupported_reason}
            </p>
          )}
        </dl>
        <div>
          <p className="mb-1 text-sm font-medium text-slate-700">Preview</p>
          <TemplatePreview
            headerFormat={t.header_format}
            headerText={t.header_text}
            body={t.body}
            footer={t.footer}
            buttons={t.buttons.map((b) => b.text)}
          />
        </div>
      </div>
      <div className="mt-5 flex justify-end gap-2">
        {canDelete && (
          <button
            type="button"
            className={buttonClass("danger")}
            onClick={onDelete}
          >
            Delete from Meta
          </button>
        )}
        <button
          type="button"
          className={buttonClass("secondary")}
          onClick={onClose}
        >
          Close
        </button>
      </div>
    </Modal>
  );
}

function countVars(text: string): number {
  const nums = [...text.matchAll(/\{\{\s*(\d+)\s*\}\}/g)].map((m) =>
    Number(m[1]),
  );
  return nums.length ? Math.max(...nums) : 0;
}

function CreateTemplateModal({
  accounts,
  languages,
  onClose,
  onCreated,
}: {
  accounts: { id: number; name: string }[];
  languages: Record<string, string>;
  onClose: () => void;
  onCreated: (message: string) => void;
}) {
  const [draft, setDraft] = useState<WhatsAppTemplateDraft>({
    whatsapp_account_id: accounts[0]?.id ?? 0,
    name: "",
    language: "en",
    category: "UTILITY",
    header: { format: "NONE", text: "", example: "" },
    body: { text: "", examples: [] },
    footer: { text: "" },
    buttons: [],
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const bodyVars = countVars(draft.body.text);
  const examples = Array.from(
    { length: bodyVars },
    (_, i) => draft.body.examples[i] ?? "",
  );

  function set<K extends keyof WhatsAppTemplateDraft>(
    key: K,
    value: WhatsAppTemplateDraft[K],
  ) {
    setDraft((d) => ({ ...d, [key]: value }));
  }

  function setButton(i: number, patch: Partial<WhatsAppTemplateDraftButton>) {
    set(
      "buttons",
      draft.buttons.map((b, j) => (j === i ? { ...b, ...patch } : b)),
    );
  }

  function addVariable() {
    set("body", {
      ...draft.body,
      text: `${draft.body.text}{{${bodyVars + 1}}}`,
    });
  }

  async function save(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    setError(null);
    try {
      const res = await whatsappTemplateService.create({
        ...draft,
        body: { text: draft.body.text, examples },
        buttons: draft.buttons.map((b) =>
          b.type === "QUICK_REPLY"
            ? { type: b.type, text: b.text }
            : b.type === "URL"
              ? { type: b.type, text: b.text, url: b.url, example: b.example }
              : { type: b.type, text: b.text, phone_number: b.phone_number },
        ),
      });
      onCreated(res.message);
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      setError(getErrorMessage(err));
    } finally {
      setSaving(false);
    }
  }

  const headerExample =
    draft.header.format === "TEXT"
      ? fill(draft.header.text ?? "", [draft.header.example ?? ""])
      : null;

  return (
    <Modal title="New message template" open onClose={onClose} wide>
      <form onSubmit={save} className="grid gap-6 lg:grid-cols-[1fr_18rem]">
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            {accounts.length > 1 && (
              <Field label="WhatsApp Business Account">
                <select
                  className={`${selectClass} w-full`}
                  value={draft.whatsapp_account_id}
                  onChange={(e) =>
                    set("whatsapp_account_id", Number(e.target.value))
                  }
                >
                  {accounts.map((a) => (
                    <option key={a.id} value={a.id}>
                      {a.name}
                    </option>
                  ))}
                </select>
              </Field>
            )}
            <Field
              label="Name"
              error={errors.name}
              hint="Lowercase letters, numbers and underscores, e.g. order_update"
            >
              <input
                className={inputClass(!!errors.name)}
                value={draft.name}
                maxLength={512}
                required
                onChange={(e) =>
                  set(
                    "name",
                    e.target.value.toLowerCase().replace(/[\s-]+/g, "_"),
                  )
                }
              />
            </Field>
            <Field label="Category" error={errors.category}>
              <select
                className={`${selectClass} w-full`}
                value={draft.category}
                onChange={(e) =>
                  set("category", e.target.value as "MARKETING" | "UTILITY")
                }
              >
                <option value="UTILITY">
                  Utility — order, account or appointment updates
                </option>
                <option value="MARKETING">
                  Marketing — offers, news, promotions
                </option>
              </select>
            </Field>
            <Field label="Language" error={errors.language}>
              <select
                className={`${selectClass} w-full`}
                value={draft.language}
                onChange={(e) => set("language", e.target.value)}
              >
                {Object.entries(languages).map(([code, label]) => (
                  <option key={code} value={code}>
                    {label} ({code})
                  </option>
                ))}
              </select>
            </Field>
          </div>

          <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
            <legend className="px-1 text-sm font-medium text-slate-700">
              Header <span className="text-slate-400">(optional)</span>
            </legend>
            <select
              className={selectClass}
              value={draft.header.format}
              onChange={(e) =>
                set("header", {
                  ...draft.header,
                  format: e.target.value as "NONE" | "TEXT",
                })
              }
              aria-label="Header type"
            >
              <option value="NONE">No header</option>
              <option value="TEXT">Text</option>
            </select>
            {draft.header.format === "TEXT" && (
              <div className="grid gap-2 sm:grid-cols-2">
                <Field
                  label="Header text (max 60, one {{1}} allowed)"
                  error={errors["header.text"]}
                >
                  <input
                    className={inputClass(!!errors["header.text"])}
                    value={draft.header.text}
                    maxLength={60}
                    onChange={(e) =>
                      set("header", { ...draft.header, text: e.target.value })
                    }
                  />
                </Field>
                {countVars(draft.header.text ?? "") > 0 && (
                  <Field
                    label="Example for {{1}}"
                    error={errors["header.example"]}
                  >
                    <input
                      className={inputClass(!!errors["header.example"])}
                      value={draft.header.example}
                      maxLength={60}
                      onChange={(e) =>
                        set("header", {
                          ...draft.header,
                          example: e.target.value,
                        })
                      }
                    />
                  </Field>
                )}
              </div>
            )}
            <p className="text-xs text-slate-400">
              Image, video and document headers can be created in WhatsApp
              Manager and then synced here.
            </p>
          </fieldset>

          <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
            <legend className="px-1 text-sm font-medium text-slate-700">
              Body
            </legend>
            <Field
              label="Message (max 1,024 characters)"
              error={errors["body.text"]}
            >
              <textarea
                rows={5}
                className={inputClass(!!errors["body.text"])}
                value={draft.body.text}
                maxLength={1024}
                required
                placeholder="Hi {{1}}, your order {{2}} has been shipped. Thank you for shopping with us!"
                onChange={(e) =>
                  set("body", { ...draft.body, text: e.target.value })
                }
              />
            </Field>
            <button
              type="button"
              className="text-xs font-medium text-brand-700 hover:underline"
              onClick={addVariable}
            >
              + Add variable {`{{${bodyVars + 1}}}`}
            </button>
            {bodyVars > 0 && (
              <div className="grid gap-2 sm:grid-cols-2">
                {examples.map((v, i) => (
                  <Field key={i} label={`Example for {{${i + 1}}}`}>
                    <input
                      className={inputClass(!!errors["body.examples"])}
                      value={v}
                      required
                      onChange={(e) =>
                        set("body", {
                          ...draft.body,
                          examples: examples.map((x, j) =>
                            j === i ? e.target.value : x,
                          ),
                        })
                      }
                    />
                  </Field>
                ))}
              </div>
            )}
            {errors["body.examples"] && (
              <p className="text-xs text-rose-600">{errors["body.examples"]}</p>
            )}
            <p className="text-xs text-slate-400">
              Meta needs an example for every variable to review the template.
              Variables cannot be at the very start or end of the message.
            </p>
          </fieldset>

          <Field
            label="Footer (optional, max 60, no variables)"
            error={errors["footer.text"]}
          >
            <input
              className={inputClass(!!errors["footer.text"])}
              value={draft.footer.text}
              maxLength={60}
              onChange={(e) => set("footer", { text: e.target.value })}
            />
          </Field>

          <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
            <legend className="px-1 text-sm font-medium text-slate-700">
              Buttons <span className="text-slate-400">(optional)</span>
            </legend>
            {draft.buttons.map((b, i) => (
              <div
                key={i}
                className="grid gap-2 rounded-lg bg-slate-50 p-2 sm:grid-cols-[9rem_1fr_1fr_auto]"
              >
                <select
                  className={selectClass}
                  value={b.type}
                  aria-label="Button type"
                  onChange={(e) =>
                    setButton(i, {
                      type: e.target
                        .value as WhatsAppTemplateDraftButton["type"],
                    })
                  }
                >
                  <option value="QUICK_REPLY">Quick reply</option>
                  <option value="URL">Visit website</option>
                  <option value="PHONE_NUMBER">Call phone</option>
                </select>
                <input
                  className={inputClass(!!errors[`buttons.${i}.text`])}
                  placeholder="Button text (max 25)"
                  maxLength={25}
                  value={b.text}
                  required
                  onChange={(e) => setButton(i, { text: e.target.value })}
                />
                {b.type === "URL" ? (
                  <div className="space-y-1">
                    <input
                      className={inputClass(!!errors[`buttons.${i}.url`])}
                      placeholder="https://example.com/track/{{1}}"
                      value={b.url ?? ""}
                      required
                      onChange={(e) => setButton(i, { url: e.target.value })}
                    />
                    {(b.url ?? "").includes("{{1}}") && (
                      <input
                        className={inputClass(!!errors[`buttons.${i}.example`])}
                        placeholder="Example for {{1}}"
                        value={b.example ?? ""}
                        required
                        onChange={(e) =>
                          setButton(i, { example: e.target.value })
                        }
                      />
                    )}
                  </div>
                ) : b.type === "PHONE_NUMBER" ? (
                  <input
                    className={inputClass(
                      !!errors[`buttons.${i}.phone_number`],
                    )}
                    placeholder="+919876543210"
                    value={b.phone_number ?? ""}
                    required
                    onChange={(e) =>
                      setButton(i, { phone_number: e.target.value })
                    }
                  />
                ) : (
                  <span />
                )}
                <button
                  type="button"
                  aria-label="Remove button"
                  className="self-center text-slate-400 hover:text-slate-600"
                  onClick={() =>
                    set(
                      "buttons",
                      draft.buttons.filter((_, j) => j !== i),
                    )
                  }
                >
                  <CloseIcon className="size-4" />
                </button>
                {[
                  errors[`buttons.${i}.text`],
                  errors[`buttons.${i}.url`],
                  errors[`buttons.${i}.example`],
                  errors[`buttons.${i}.phone_number`],
                ]
                  .filter(Boolean)
                  .map((m) => (
                    <p key={m} className="text-xs text-rose-600 sm:col-span-4">
                      {m}
                    </p>
                  ))}
              </div>
            ))}
            {errors.buttons && (
              <p className="text-xs text-rose-600">{errors.buttons}</p>
            )}
            {draft.buttons.length < 10 && (
              <button
                type="button"
                className="text-xs font-medium text-brand-700 hover:underline"
                onClick={() =>
                  set("buttons", [
                    ...draft.buttons,
                    { type: "QUICK_REPLY", text: "" },
                  ])
                }
              >
                + Add button
              </button>
            )}
            <p className="text-xs text-slate-400">
              Up to 10 buttons: quick replies, at most 2 website buttons and 1
              phone button.
            </p>
          </fieldset>

          {error && <Notice tone="error">{error}</Notice>}
        </div>

        <div className="space-y-3">
          <p className="text-sm font-medium text-slate-700">
            Preview (with examples)
          </p>
          <TemplatePreview
            headerFormat={draft.header.format === "TEXT" ? "TEXT" : null}
            headerText={headerExample}
            body={fill(draft.body.text, examples)}
            footer={draft.footer.text || null}
            buttons={draft.buttons.map((b) => b.text)}
          />
          <p className="text-xs text-slate-500">
            After you submit, Meta reviews the template. It shows as{" "}
            <strong>Pending</strong> until Meta approves or rejects it.
          </p>
          <div className="flex gap-2">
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
              Submit to Meta
            </button>
          </div>
        </div>
      </form>
    </Modal>
  );
}
