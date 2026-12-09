import { useState, type FormEvent } from "react";
import { SpinnerIcon } from "@/components/icons";
import { Modal } from "@/components/ui/panel";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { assetService } from "@/services/assetService";
import type { TenantAsset } from "@/types/assets";

/** Image upload — license चुनना + rights confirm ज़रूरी; approval तक pending (Step 32 नियम) */
export function UploadModal({
  licenseTypes,
  onClose,
  onDone,
  heading = "Upload an image",
}: {
  licenseTypes: Record<string, string>;
  onClose: () => void;
  onDone: (message: string, asset: TenantAsset) => void;
  heading?: string;
}) {
  const [file, setFile] = useState<File | null>(null);
  const [title, setTitle] = useState("");
  const [type, setType] = useState("image");
  const [licenseType, setLicenseType] = useState("own");
  const [licenseName, setLicenseName] = useState("");
  const [licenseUrl, setLicenseUrl] = useState("");
  const [sourceUrl, setSourceUrl] = useState("");
  const [author, setAuthor] = useState("");
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const own = licenseType === "own";

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!file) return;
    setBusy(true);
    setErrors({});
    const form = new FormData();
    form.append("file", file);
    form.append("title", title);
    form.append("type", type);
    form.append("license_type", licenseType);
    if (!own) {
      form.append("license_name", licenseName);
      if (licenseUrl) form.append("license_url", licenseUrl);
      form.append("source_url", sourceUrl);
    }
    if (author) form.append("author_name", author);
    if (confirm) form.append("confirm_rights", "1");
    try {
      const r = await assetService.upload(form);
      onDone(r.message, r.data);
    } catch (err) {
      setErrors(getValidationErrors(err) ?? { form: getErrorMessage(err) });
    } finally {
      setBusy(false);
    }
  }

  const err = (k: string) =>
    errors[k] && (
      <span className="mt-1 block text-xs text-rose-700">{errors[k]}</span>
    );

  return (
    <Modal title={heading} open onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <label className="block text-sm">
          <span className="font-medium text-slate-700">
            Image (JPG, PNG, WebP or GIF, max 10 MB)
          </span>
          <input
            type="file"
            accept="image/jpeg,image/png,image/webp,image/gif"
            required
            className="mt-1 block w-full text-sm"
            onChange={(e) => {
              const f = e.target.files?.[0] ?? null;
              setFile(f);
              if (f && !title) setTitle(f.name.replace(/\.[^.]+$/, ""));
            }}
          />
          {err("file")}
        </label>
        <div className="grid gap-4 sm:grid-cols-2">
          <label className="block text-sm">
            <span className="font-medium text-slate-700">Title</span>
            <input
              className={`${selectClass} mt-1 w-full`}
              required
              maxLength={150}
              value={title}
              onChange={(e) => setTitle(e.target.value)}
            />
            {err("title")}
          </label>
          <label className="block text-sm">
            <span className="font-medium text-slate-700">Type</span>
            <select
              className={`${selectClass} mt-1 w-full`}
              value={type}
              onChange={(e) => setType(e.target.value)}
            >
              <option value="image">Photo / image</option>
              <option value="illustration">Illustration</option>
            </select>
          </label>
        </div>
        <label className="block text-sm">
          <span className="font-medium text-slate-700">
            Who holds the rights?
          </span>
          <select
            className={`${selectClass} mt-1 w-full`}
            value={licenseType}
            onChange={(e) => setLicenseType(e.target.value)}
          >
            {Object.entries(licenseTypes).map(([k, label]) => (
              <option key={k} value={k}>
                {label}
              </option>
            ))}
          </select>
          {err("license_type")}
        </label>
        {!own && (
          <div className="space-y-4 rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200">
            <label className="block text-sm">
              <span className="font-medium text-slate-700">License name</span>
              <input
                className={`${selectClass} mt-1 w-full`}
                placeholder="e.g. CC0 1.0, purchased license #123"
                value={licenseName}
                onChange={(e) => setLicenseName(e.target.value)}
              />
              {err("license_name")}
            </label>
            <label className="block text-sm">
              <span className="font-medium text-slate-700">
                Where it came from (source URL)
              </span>
              <input
                type="url"
                className={`${selectClass} mt-1 w-full`}
                placeholder="https://"
                value={sourceUrl}
                onChange={(e) => setSourceUrl(e.target.value)}
              />
              {err("source_url")}
            </label>
            <label className="block text-sm">
              <span className="font-medium text-slate-700">
                License URL{" "}
                {licenseType === "public_domain" ? "" : "(optional)"}
              </span>
              <input
                type="url"
                className={`${selectClass} mt-1 w-full`}
                placeholder="https://"
                value={licenseUrl}
                onChange={(e) => setLicenseUrl(e.target.value)}
              />
              {err("license_url")}
            </label>
          </div>
        )}
        <label className="block text-sm">
          <span className="font-medium text-slate-700">
            Author / creator (optional)
          </span>
          <input
            className={`${selectClass} mt-1 w-full`}
            maxLength={150}
            value={author}
            onChange={(e) => setAuthor(e.target.value)}
          />
        </label>
        <label className="flex items-start gap-2 text-sm text-slate-700">
          <input
            type="checkbox"
            className="mt-0.5"
            checked={confirm}
            onChange={(e) => setConfirm(e.target.checked)}
          />
          <span>
            I confirm this workspace owns this image or has permission to use it
            commercially. Copyright-protected content must not be uploaded
            without permission.
          </span>
        </label>
        {err("confirm_rights")}
        {errors.form && <p className="text-sm text-rose-700">{errors.form}</p>}
        <p className="text-xs text-slate-500">
          Uploads stay pending until someone with the “Approve assets”
          permission reviews them.
        </p>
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
