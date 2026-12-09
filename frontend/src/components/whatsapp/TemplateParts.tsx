import { useEffect, useMemo, useState, type FormEvent } from "react";
import { AlertIcon, SpinnerIcon } from "@/components/icons";
import { Modal, Notice } from "@/components/ui/panel";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { inputClass } from "@/lib/formStyles";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { fill } from "@/lib/templateText";
import { whatsappTemplateService } from "@/services/whatsappTemplateService";
import type {
  WhatsAppTemplate,
  WhatsAppTemplateValues,
} from "@/types/whatsapp";

/* Templates page और Inbox दोनों के साझा हिस्से: status badge, WhatsApp जैसा preview, भेजने वाला dialog */

const STATUS_STYLES: Record<string, string> = {
  APPROVED: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  PENDING: "bg-amber-50 text-amber-800 ring-amber-200",
  IN_APPEAL: "bg-amber-50 text-amber-800 ring-amber-200",
  REJECTED: "bg-rose-50 text-rose-700 ring-rose-200",
  PAUSED: "bg-slate-100 text-slate-700 ring-slate-300",
  DISABLED: "bg-slate-100 text-slate-700 ring-slate-300",
};

const STATUS_LABELS: Record<string, string> = {
  APPROVED: "Approved",
  PENDING: "Pending review",
  IN_APPEAL: "In appeal",
  REJECTED: "Rejected",
  PAUSED: "Paused",
  DISABLED: "Disabled",
};

/** Status सिर्फ़ वही जो Meta ने बताया */
export function TemplateStatusBadge({ status }: { status: string }) {
  return (
    <span
      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ${STATUS_STYLES[status] ?? "bg-slate-100 text-slate-700 ring-slate-300"}`}
    >
      {STATUS_LABELS[status] ??
        status.charAt(0) + status.slice(1).toLowerCase().replace(/_/g, " ")}
    </span>
  );
}

/** WhatsApp chat जैसा preview (variables भरे / खाली {{n}}) */
export function TemplatePreview({
  headerFormat,
  headerText,
  body,
  footer,
  buttons,
  headerFileName,
}: {
  headerFormat: string | null;
  headerText: string | null;
  body: string;
  footer: string | null;
  buttons: string[];
  headerFileName?: string | null;
}) {
  return (
    <div className="rounded-xl bg-[#e5ddd5] p-4">
      <div className="max-w-xs rounded-lg rounded-tl-none bg-white p-2 text-sm shadow-sm">
        {headerFormat && headerFormat !== "TEXT" && (
          <div className="mb-2 flex h-24 items-center justify-center rounded-md bg-slate-100 px-2 text-center text-xs text-slate-500">
            {headerFileName ??
              `${headerFormat.charAt(0)}${headerFormat.slice(1).toLowerCase()} header`}
          </div>
        )}
        {headerFormat === "TEXT" && headerText && (
          <p className="mb-1 font-semibold text-slate-900">{headerText}</p>
        )}
        <p className="break-words whitespace-pre-wrap text-slate-800">
          {body || (
            <span className="text-slate-400">
              Your message body appears here
            </span>
          )}
        </p>
        {footer && <p className="mt-1 text-xs text-slate-400">{footer}</p>}
      </div>
      {buttons.length > 0 && (
        <div className="mt-1 max-w-xs space-y-1">
          {buttons.map((b, i) => (
            <div
              key={i}
              className="rounded-lg bg-white py-1.5 text-center text-sm font-medium text-sky-600 shadow-sm"
            >
              {b || "Button"}
            </div>
          ))}
        </div>
      )}
    </div>
  );
}

/**
 * Approved template चुनो → variables भरो → preview → भेजो।
 * conversationId हो तो उस chat में; नहीं तो onSubmit (नई chat) बुलाया जाता है।
 */
export function SendTemplateModal({
  open,
  onClose,
  numberId,
  conversationId,
  onSent,
  submit,
  title = "Send a template message",
  intro,
}: {
  open: boolean;
  onClose: () => void;
  numberId: number | null;
  conversationId?: string;
  onSent: (result: unknown) => void;
  submit?: (
    templateId: string,
    values: WhatsAppTemplateValues,
  ) => Promise<unknown>;
  title?: string;
  intro?: string;
}) {
  const [templates, setTemplates] = useState<WhatsAppTemplate[] | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [selected, setSelected] = useState("");
  const [headerText, setHeaderText] = useState("");
  const [body, setBody] = useState<string[]>([]);
  const [buttons, setButtons] = useState<Record<string, string>>({});
  const [file, setFile] = useState<File | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    if (!open || !numberId) return;
    let alive = true;
    // API से data लाना (external system)
    // oxlint-disable-next-line react/set-state-in-effect
    setTemplates(null);
    setLoadError(null);
    whatsappTemplateService
      .sendable(numberId)
      .then((list) => alive && setTemplates(list))
      .catch((e) => alive && setLoadError(getErrorMessage(e)));
    return () => {
      alive = false;
    };
  }, [open, numberId]);

  const template = useMemo(
    () => templates?.find((t) => t.id === selected) ?? null,
    [templates, selected],
  );

  function choose(id: string) {
    const t = templates?.find((x) => x.id === id);
    setSelected(id);
    setHeaderText("");
    setBody(Array.from({ length: t?.body_variables ?? 0 }, () => ""));
    setButtons({});
    setFile(null);
    setErrors({});
    setError(null);
  }

  async function send(e: FormEvent) {
    e.preventDefault();
    if (!template) return;
    setSending(true);
    setErrors({});
    setError(null);
    const values: WhatsAppTemplateValues = {
      header_text: headerText || undefined,
      body,
      buttons,
      header_file: file,
    };
    try {
      const result = submit
        ? await submit(template.id, values)
        : await whatsappTemplateService.send(
            conversationId as string,
            template.id,
            values,
          );
      onSent(result);
      choose("");
      onClose();
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      setError(getErrorMessage(err));
    } finally {
      setSending(false);
    }
  }

  const headerPreview =
    template?.header_format === "TEXT"
      ? fill(template.header_text ?? "", [headerText])
      : null;

  return (
    <Modal title={title} open={open} onClose={onClose} wide>
      <form onSubmit={send} className="space-y-4">
        {intro && <p className="text-sm text-slate-600">{intro}</p>}
        {loadError && <Notice tone="error">{loadError}</Notice>}
        {templates === null && !loadError ? (
          <p className="flex items-center gap-2 text-sm text-slate-500">
            <SpinnerIcon className="size-4 animate-spin" /> Loading approved
            templates…
          </p>
        ) : templates && templates.length === 0 ? (
          <p className="flex gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
            <AlertIcon className="mt-0.5 size-4 shrink-0" />
            No Meta-approved templates for this number’s WhatsApp Business
            Account yet. Create one on the Templates page and wait for Meta to
            approve it.
          </p>
        ) : (
          templates && (
            <div className="grid gap-5 md:grid-cols-2">
              <div className="space-y-3">
                <label className="block text-sm">
                  <span className="mb-1 block font-medium text-slate-700">
                    Approved template
                  </span>
                  <select
                    className={`${selectClass} w-full`}
                    value={selected}
                    onChange={(e) => choose(e.target.value)}
                    required
                  >
                    <option value="">Choose a template…</option>
                    {templates.map((t) => (
                      <option key={t.id} value={t.id}>
                        {t.name} · {t.language_label} ·{" "}
                        {t.category.toLowerCase()}
                      </option>
                    ))}
                  </select>
                </label>

                {template?.header_format === "TEXT" &&
                  template.header_variables > 0 && (
                    <Field label="Header {{1}}" error={errors.header_text}>
                      <input
                        className={inputClass(!!errors.header_text)}
                        value={headerText}
                        maxLength={60}
                        onChange={(e) => setHeaderText(e.target.value)}
                        required
                      />
                    </Field>
                  )}

                {template &&
                  ["IMAGE", "VIDEO", "DOCUMENT"].includes(
                    template.header_format ?? "",
                  ) && (
                    <Field
                      label={`Header ${template.header_format?.toLowerCase()}`}
                      error={errors.header_file}
                    >
                      <input
                        type="file"
                        required
                        accept={
                          template.header_format === "IMAGE"
                            ? "image/jpeg,image/png"
                            : template.header_format === "VIDEO"
                              ? "video/mp4,video/3gpp"
                              : ".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt"
                        }
                        onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-slate-600 file:mr-3 file:rounded-md file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-sm"
                      />
                    </Field>
                  )}

                {body.map((v, i) => (
                  <Field
                    key={i}
                    label={`Body {{${i + 1}}}`}
                    error={errors[`body.${i + 1}`]}
                  >
                    <input
                      className={inputClass(!!errors[`body.${i + 1}`])}
                      value={v}
                      required
                      onChange={(e) =>
                        setBody((b) =>
                          b.map((x, j) => (j === i ? e.target.value : x)),
                        )
                      }
                    />
                  </Field>
                ))}

                {template?.buttons.map((b, i) =>
                  b.needs_value ? (
                    <Field
                      key={i}
                      label={`“${b.text}” button ${b.type === "URL" ? "link ending" : "code"}`}
                      error={errors[`buttons.${i}`]}
                      hint={b.url ? b.url : undefined}
                    >
                      <input
                        className={inputClass(!!errors[`buttons.${i}`])}
                        value={buttons[i] ?? ""}
                        required
                        onChange={(e) =>
                          setButtons((x) => ({ ...x, [i]: e.target.value }))
                        }
                      />
                    </Field>
                  ) : null,
                )}
              </div>

              <div>
                <p className="mb-1 text-sm font-medium text-slate-700">
                  Preview
                </p>
                {template ? (
                  <TemplatePreview
                    headerFormat={template.header_format}
                    headerText={headerPreview}
                    body={fill(template.body, body)}
                    footer={template.footer}
                    buttons={template.buttons.map((b) => b.text)}
                    headerFileName={file?.name}
                  />
                ) : (
                  <p className="rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-400">
                    Choose a template to see how the customer will receive it.
                  </p>
                )}
              </div>
            </div>
          )
        )}

        {error && <Notice tone="error">{error}</Notice>}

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
            disabled={!template || sending}
          >
            {sending && <SpinnerIcon className="size-4 animate-spin" />}
            Send template
          </button>
        </div>
      </form>
    </Modal>
  );
}

export function Field({
  label,
  error,
  hint,
  children,
}: {
  label: string;
  error?: string;
  hint?: string;
  children: React.ReactNode;
}) {
  return (
    <label className="block text-sm">
      <span className="mb-1 block font-medium text-slate-700">{label}</span>
      {children}
      {hint && !error && (
        <span className="mt-1 block text-xs break-all text-slate-400">
          {hint}
        </span>
      )}
      {error && (
        <span className="mt-1 block text-xs text-rose-600">{error}</span>
      )}
    </label>
  );
}
