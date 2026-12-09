import { useState, type FormEvent } from "react";
import { SpinnerIcon, UploadIcon } from "@/components/icons";
import { ReasonModal } from "@/components/assets/ReasonModal";
import {
  Card,
  CardHeader,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { formatDate } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { adminAssetService } from "@/services/assetService";
import type {
  AdminAssetSource,
  AssetStatus,
  LibraryAsset,
} from "@/types/assets";

/** Official API terms / docs pages (verify करते समय पढ़ने के लिए) */
const API_DOCS: Record<string, string> = {
  pexels: "https://www.pexels.com/api/documentation/",
  unsplash: "https://unsplash.com/api-terms",
  pixabay: "https://pixabay.com/api/docs/",
};

const TYPE_LABELS: Record<string, string> = {
  image: "Image",
  illustration: "Illustration",
  font: "Font",
  banner_template: "Banner template",
  social_template: "Social template",
  whatsapp_template: "WhatsApp template",
};

/**
 * /admin/library — asset sources की license verification + enable, और platform library का approve / disable।
 * Verify करते समय admin को official page का URL + क्या पढ़ा, लिखना होता है (audit log में नाम के साथ)।
 */
export function AdminAssetLibraryPage() {
  const sources = useApiData(() => adminAssetService.sources(), "sources");
  const [status, setStatus] = useState<"" | AssetStatus>("");
  const [type, setType] = useState("");
  const assets = useApiData(
    () => adminAssetService.assets({ status, type }),
    `${status}|${type}`,
  );
  const [verifying, setVerifying] = useState<{
    source: AdminAssetSource;
    action: string;
  } | null>(null);
  const [disabling, setDisabling] = useState<LibraryAsset | null>(null);
  const [uploading, setUploading] = useState(false);
  const [message, setMessage] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);

  async function act(
    fn: () => Promise<unknown>,
    ok: string,
    reload: () => void,
  ) {
    setMessage(null);
    try {
      await fn();
      setMessage({ tone: "success", text: ok });
      reload();
    } catch (e) {
      setMessage({ tone: "error", text: getErrorMessage(e) });
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Asset library"
        description="Verify each source's license before enabling it, and approve or disable shared assets for all workspaces."
      />
      {message && <Notice tone={message.tone}>{message.text}</Notice>}

      <Card>
        <CardHeader
          title="Sources"
          description="A stock source can be enabled only after its license and API terms are verified and its API key is set in the server .env."
        />
        {sources.error && !sources.data ? (
          <ErrorBlock message={sources.error} onRetry={sources.reload} />
        ) : !sources.data ? (
          <LoadingBlock />
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-2">Source</th>
                  <th className="px-4 py-2">License</th>
                  <th className="px-4 py-2">API terms</th>
                  <th className="px-4 py-2">API key</th>
                  <th className="px-4 py-2">Status</th>
                  <th className="px-4 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 align-top">
                {sources.data.map((s) => (
                  <tr key={s.key}>
                    <td className="px-4 py-3">
                      <p className="font-medium text-slate-800">{s.name}</p>
                      <p className="text-xs text-slate-500">
                        {s.storage_mode === "hotlink"
                          ? "Hotlinked (API terms)"
                          : s.storage_mode === "download"
                            ? "Saved to workspace storage"
                            : "Bundled"}
                      </p>
                      {s.verification_notes && (
                        <p className="mt-1 max-w-md text-xs text-slate-500">
                          {s.verification_notes}
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <a
                        href={
                          s.license_url.startsWith("platform://")
                            ? undefined
                            : s.license_url
                        }
                        target="_blank"
                        rel="noopener noreferrer"
                        className="font-medium text-brand-700 hover:underline"
                      >
                        {s.license_name}
                      </a>
                      <p className="text-slate-500">
                        {s.license_verified_at
                          ? `Verified ${formatDate(s.license_verified_at)}`
                          : "Not verified"}
                      </p>
                      {s.verified_by && (
                        <p className="text-slate-400">by {s.verified_by}</p>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs text-slate-600">
                      {s.kind !== "stock_api" ? (
                        "—"
                      ) : s.api_terms_verified_at ? (
                        `Verified ${formatDate(s.api_terms_verified_at)}`
                      ) : (
                        <span className="font-medium text-amber-700">
                          Not verified
                        </span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs text-slate-600">
                      {s.kind !== "stock_api" ? (
                        "—"
                      ) : s.configured ? (
                        "Set"
                      ) : (
                        <span>
                          Missing{" "}
                          <code className="rounded bg-slate-100 px-1">
                            {s.env_key}
                          </code>
                        </span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <span
                        className={`rounded-full px-2 py-0.5 font-medium ring-1 ${s.available ? "bg-emerald-50 text-emerald-700 ring-emerald-200" : "bg-slate-100 text-slate-600 ring-slate-200"}`}
                      >
                        {s.available ? "Enabled" : "Off"}
                      </span>
                      {!s.available && s.blockers.length > 0 && (
                        <p className="mt-1 text-slate-500">
                          {s.blockers.join(" · ")}
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-3">
                      <div className="flex flex-wrap justify-end gap-1.5">
                        <button
                          type="button"
                          className={buttonClass("secondary")}
                          onClick={() =>
                            setVerifying({
                              source: s,
                              action: "verify_license",
                            })
                          }
                        >
                          Verify license
                        </button>
                        {s.kind === "stock_api" && (
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() =>
                              setVerifying({
                                source: s,
                                action: "verify_api_terms",
                              })
                            }
                          >
                            Verify API terms
                          </button>
                        )}
                        {s.is_enabled ? (
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() =>
                              act(
                                () =>
                                  adminAssetService.updateSource(
                                    s.key,
                                    "disable",
                                  ),
                                `${s.name} disabled.`,
                                sources.reload,
                              )
                            }
                          >
                            Disable
                          </button>
                        ) : (
                          <button
                            type="button"
                            className={buttonClass()}
                            disabled={s.blockers.length > 0}
                            title={s.blockers.join(", ")}
                            onClick={() =>
                              act(
                                () =>
                                  adminAssetService.updateSource(
                                    s.key,
                                    "enable",
                                  ),
                                `${s.name} enabled.`,
                                sources.reload,
                              )
                            }
                          >
                            Enable
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card>
        <CardHeader
          title="Platform library"
          description="Shared with every workspace once approved. Every item needs a source URL and license."
          actions={
            <div className="flex flex-wrap gap-2">
              <select
                className={selectClass}
                value={status}
                onChange={(e) => setStatus(e.target.value as AssetStatus | "")}
                aria-label="Status"
              >
                <option value="">All statuses</option>
                <option value="pending">Pending</option>
                <option value="approved">Approved</option>
                <option value="disabled">Disabled</option>
              </select>
              <select
                className={selectClass}
                value={type}
                onChange={(e) => setType(e.target.value)}
                aria-label="Type"
              >
                <option value="">All types</option>
                {Object.entries(TYPE_LABELS).map(([k, v]) => (
                  <option key={k} value={k}>
                    {v}
                  </option>
                ))}
              </select>
              <button
                type="button"
                className={buttonClass()}
                onClick={() => setUploading(true)}
              >
                <UploadIcon className="size-4" /> Upload
              </button>
            </div>
          }
        />
        {assets.error && !assets.data ? (
          <ErrorBlock message={assets.error} onRetry={assets.reload} />
        ) : !assets.data ? (
          <LoadingBlock />
        ) : assets.data.data.length === 0 ? (
          <p className="p-5 text-sm text-slate-500">
            No assets match these filters.
          </p>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-2">Asset</th>
                  <th className="px-4 py-2">Type</th>
                  <th className="px-4 py-2">Source & license</th>
                  <th className="px-4 py-2">Status</th>
                  <th className="px-4 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 align-top">
                {assets.data.data.map((a) => (
                  <tr key={a.id}>
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-3">
                        {a.has_file && (
                          <img
                            src={adminAssetService.fileUrl(a.id)}
                            alt=""
                            className="size-12 rounded object-cover ring-1 ring-slate-200"
                          />
                        )}
                        <div>
                          <p className="font-medium text-slate-800">
                            {a.title}
                          </p>
                          {a.author_name && (
                            <p className="text-xs text-slate-500">
                              by {a.author_name}
                            </p>
                          )}
                        </div>
                      </div>
                    </td>
                    <td className="px-4 py-3 text-slate-600">
                      {TYPE_LABELS[a.type] ?? a.type}
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <p className="text-slate-700">{a.source_name}</p>
                      {!a.source_url.startsWith("platform://") && (
                        <a
                          href={a.source_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="block max-w-xs truncate text-brand-700 hover:underline"
                        >
                          {a.source_url}
                        </a>
                      )}
                      {a.license_url.startsWith("platform://") ? (
                        <span className="text-slate-500">{a.license_name}</span>
                      ) : (
                        <a
                          href={a.license_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="text-slate-500 underline"
                        >
                          {a.license_name}
                        </a>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <span className="font-medium capitalize text-slate-700">
                        {a.status}
                      </span>
                      {a.status_reason && (
                        <p className="text-slate-500">{a.status_reason}</p>
                      )}
                      {a.reviewed_by && (
                        <p className="text-slate-400">by {a.reviewed_by}</p>
                      )}
                    </td>
                    <td className="px-4 py-3">
                      <div className="flex flex-wrap justify-end gap-1.5">
                        {a.status !== "approved" && (
                          <button
                            type="button"
                            className={buttonClass()}
                            onClick={() =>
                              act(
                                () => adminAssetService.approve(a.id),
                                "Approved.",
                                assets.reload,
                              )
                            }
                          >
                            Approve
                          </button>
                        )}
                        {a.status !== "disabled" && (
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() => setDisabling(a)}
                          >
                            Disable
                          </button>
                        )}
                        {a.has_file && (
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() =>
                              window.confirm(
                                `Delete “${a.title}” permanently?`,
                              ) &&
                              act(
                                () => adminAssetService.remove(a.id),
                                "Deleted.",
                                assets.reload,
                              )
                            }
                          >
                            Delete
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {verifying && (
        <VerifyModal
          source={verifying.source}
          action={verifying.action}
          onClose={() => setVerifying(null)}
          onDone={(m) => {
            setVerifying(null);
            setMessage({ tone: "success", text: m });
            sources.reload();
          }}
        />
      )}
      {disabling && (
        <ReasonModal
          title={`Disable “${disabling.title}”`}
          onClose={() => setDisabling(null)}
          onSubmit={async (reason) => {
            await adminAssetService.disable(disabling.id, reason);
            setDisabling(null);
            setMessage({
              tone: "success",
              text: "Asset disabled for all workspaces.",
            });
            assets.reload();
          }}
        />
      )}
      {uploading && (
        <AdminUploadModal
          onClose={() => setUploading(false)}
          onDone={(m) => {
            setUploading(false);
            setMessage({ tone: "success", text: m });
            assets.reload();
          }}
        />
      )}
    </div>
  );
}

function VerifyModal({
  source,
  action,
  onClose,
  onDone,
}: {
  source: AdminAssetSource;
  action: string;
  onClose: () => void;
  onDone: (m: string) => void;
}) {
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const what = action === "verify_license" ? "license" : "API terms";
  const page =
    action === "verify_license"
      ? source.license_url
      : (API_DOCS[source.key] ?? source.website_url);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onDone(await adminAssetService.updateSource(source.key, action, notes));
    } catch (err) {
      const v = getValidationErrors(err);
      setError(v ? Object.values(v).join(" ") : getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal title={`Verify ${source.name} ${what}`} open onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <p className="text-sm text-slate-600">
          Open the official {what} page, read the current conditions, and record
          what you checked. This is saved with your name and today’s date.
        </p>
        <a
          href={page}
          target="_blank"
          rel="noopener noreferrer"
          className="text-sm font-medium text-brand-700 hover:underline"
        >
          {page}
        </a>
        <label className="block text-sm">
          <span className="font-medium text-slate-700">
            What you checked (include the URL)
          </span>
          <textarea
            className={`${selectClass} mt-1 w-full`}
            rows={4}
            maxLength={2000}
            required
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            placeholder="Read https://… on (date): commercial use allowed, attribution required in API apps, …"
          />
        </label>
        {error && <p className="text-sm text-rose-700">{error}</p>}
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
            className={buttonClass()}
            disabled={busy || notes.trim().length < 10}
          >
            {busy && <SpinnerIcon className="size-4 animate-spin" />} Mark as
            verified
          </button>
        </div>
      </form>
    </Modal>
  );
}

function AdminUploadModal({
  onClose,
  onDone,
}: {
  onClose: () => void;
  onDone: (m: string) => void;
}) {
  const [fields, setFields] = useState({
    title: "",
    type: "image",
    source_url: "",
    license_name: "",
    license_url: "",
    author_name: "",
    attribution_text: "",
  });
  const [file, setFile] = useState<File | null>(null);
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const set = (k: keyof typeof fields) => (e: { target: { value: string } }) =>
    setFields((f) => ({ ...f, [k]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!file) return;
    setBusy(true);
    setErrors({});
    const form = new FormData();
    form.append("file", file);
    Object.entries(fields).forEach(([k, v]) => v && form.append(k, v));
    if (confirm) form.append("confirm_license", "1");
    try {
      onDone(await adminAssetService.upload(form));
    } catch (err) {
      setErrors(getValidationErrors(err) ?? { form: getErrorMessage(err) });
    } finally {
      setBusy(false);
    }
  }

  const input = (
    k: keyof typeof fields,
    label: string,
    type = "text",
    required = false,
  ) => (
    <label className="block text-sm">
      <span className="font-medium text-slate-700">{label}</span>
      <input
        type={type}
        required={required}
        className={`${selectClass} mt-1 w-full`}
        value={fields[k]}
        onChange={set(k)}
      />
      {errors[k] && (
        <span className="mt-1 block text-xs text-rose-700">{errors[k]}</span>
      )}
    </label>
  );

  return (
    <Modal title="Upload to the platform library" open onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <label className="block text-sm">
          <span className="font-medium text-slate-700">
            Image (JPG, PNG, WebP or GIF)
          </span>
          <input
            type="file"
            accept="image/jpeg,image/png,image/webp,image/gif"
            required
            className="mt-1 block w-full text-sm"
            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          />
          {errors.file && (
            <span className="mt-1 block text-xs text-rose-700">
              {errors.file}
            </span>
          )}
        </label>
        <div className="grid gap-4 sm:grid-cols-2">
          {input("title", "Title", "text", true)}
          <label className="block text-sm">
            <span className="font-medium text-slate-700">Type</span>
            <select
              className={`${selectClass} mt-1 w-full`}
              value={fields.type}
              onChange={set("type")}
            >
              <option value="image">Image</option>
              <option value="illustration">Illustration</option>
            </select>
          </label>
        </div>
        {input("source_url", "Source URL (page it came from)", "url", true)}
        <div className="grid gap-4 sm:grid-cols-2">
          {input("license_name", "License name", "text", true)}
          {input("license_url", "License URL", "url", true)}
        </div>
        <div className="grid gap-4 sm:grid-cols-2">
          {input("author_name", "Author (optional)")}
          {input("attribution_text", "Credit line (optional)")}
        </div>
        <label className="flex items-start gap-2 text-sm text-slate-700">
          <input
            type="checkbox"
            className="mt-0.5"
            checked={confirm}
            onChange={(e) => setConfirm(e.target.checked)}
          />
          <span>
            I checked the license on the source page: it allows commercial use
            and sharing in this library.
          </span>
        </label>
        {errors.confirm_license && (
          <p className="text-xs text-rose-700">{errors.confirm_license}</p>
        )}
        {errors.form && <p className="text-sm text-rose-700">{errors.form}</p>}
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
            className={buttonClass()}
            disabled={busy || !file || !confirm}
          >
            {busy && <SpinnerIcon className="size-4 animate-spin" />} Upload
          </button>
        </div>
      </form>
    </Modal>
  );
}
