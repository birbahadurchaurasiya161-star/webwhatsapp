import {
  Suspense,
  lazy,
  useCallback,
  useEffect,
  useMemo,
  useState,
  type FormEvent,
} from "react";
import { useSearchParams } from "react-router";
import {
  AlertIcon,
  CheckIcon,
  DownloadIcon,
  SearchIcon,
  SpinnerIcon,
  TrashIcon,
  UploadIcon,
} from "@/components/icons";
import { ReasonModal } from "@/components/assets/ReasonModal";
import {
  TemplateEditor,
  TemplateThumb,
} from "@/components/assets/TemplateEditor";
import { ensureFonts } from "@/components/assets/templateCanvas";
import {
  Card,
  CardHeader,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { formatDate } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { assetService } from "@/services/assetService";
import type {
  AssetSource,
  AssetStatus,
  LibraryAsset,
  LibraryResponse,
  StockItem,
  TenantAsset,
} from "@/types/assets";

const IconLibrary = lazy(() =>
  import("@/components/assets/IconLibrary").then((m) => ({
    default: m.IconLibrary,
  })),
);

const TABS = [
  ["templates", "Templates"],
  ["stock", "Stock photos"],
  ["mine", "My assets"],
  ["fonts", "Fonts"],
  ["icons", "Icons"],
  ["licenses", "Licenses & sources"],
] as const;
type Tab = (typeof TABS)[number][0];

const TEMPLATE_GROUPS = [
  ["", "All"],
  ["banner_template", "Business banners"],
  ["social_template", "Social media posts"],
  ["whatsapp_template", "WhatsApp promotions"],
] as const;

const STATUS_STYLE: Record<AssetStatus, string> = {
  approved: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  pending: "bg-amber-50 text-amber-800 ring-amber-200",
  disabled: "bg-slate-100 text-slate-600 ring-slate-200",
};

function StatusPill({ status }: { status: AssetStatus }) {
  return (
    <span
      className={`rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ${STATUS_STYLE[status]}`}
    >
      {status}
    </span>
  );
}

/**
 * /library — free assets + templates।
 * हर asset के साथ उसका source और license दिखता है; stock source तभी जब platform admin ने license + API terms verify करके चालू किया हो।
 */
export function AssetLibraryPage() {
  const [params, setParams] = useSearchParams();
  const tab = (params.get("tab") as Tab | null) ?? "templates";
  const { data, error, reload } = useApiData(
    () => assetService.library(),
    "library",
  );
  const [notice, setNotice] = useState<string | null>(null);

  const setTab = (t: Tab) => {
    const next = new URLSearchParams(params);
    next.set("tab", t);
    setParams(next, { replace: true });
  };

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900">
          Asset library
        </h1>
        <p className="mt-1 text-sm text-slate-500">
          Free templates, photos, fonts and icons — every asset shows where it
          came from and its license.
        </p>
      </div>

      {notice && <Notice tone="success">{notice}</Notice>}

      {error && !data ? (
        <Card>
          <ErrorBlock message={error} onRetry={reload} />
        </Card>
      ) : !data ? (
        <LoadingBlock />
      ) : (
        <>
          <div
            className="flex gap-1 overflow-x-auto border-b border-slate-200"
            role="tablist"
          >
            {TABS.map(([key, label]) => (
              <button
                key={key}
                type="button"
                role="tab"
                aria-selected={tab === key}
                onClick={() => setTab(key)}
                className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium whitespace-nowrap ${
                  tab === key
                    ? "border-brand-600 text-brand-700"
                    : "border-transparent text-slate-500 hover:text-slate-800"
                }`}
              >
                {label}
              </button>
            ))}
          </div>
          {tab === "templates" && (
            <TemplatesTab data={data} onSaved={setNotice} />
          )}
          {tab === "stock" && <StockTab data={data} onSaved={setNotice} />}
          {tab === "mine" && <MineTab data={data} />}
          {tab === "fonts" && <FontsTab fonts={data.fonts} />}
          {tab === "icons" && (
            <Card className="p-5">
              <Suspense fallback={<LoadingBlock label="Loading icons…" />}>
                <IconLibrary />
              </Suspense>
            </Card>
          )}
          {tab === "licenses" && <LicensesTab sources={data.sources} />}
        </>
      )}
    </div>
  );
}

/* ---------------------------------------------------------------- templates */

function useApprovedPhotos() {
  const [photos, setPhotos] = useState<TenantAsset[]>([]);
  const load = useCallback(() => {
    assetService
      .mine({ status: "approved" })
      .then((r) =>
        setPhotos(r.data.filter((a) => a.has_file && a.type !== "design")),
      )
      .catch(() => setPhotos([]));
  }, []);
  useEffect(load, [load]);
  return photos;
}

function TemplatesTab({
  data,
  onSaved,
}: {
  data: LibraryResponse;
  onSaved: (m: string) => void;
}) {
  const [group, setGroup] = useState("");
  const [editing, setEditing] = useState<LibraryAsset | null>(null);
  const photos = useApprovedPhotos();
  const list = data.templates.filter((t) => !group || t.type === group);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        {TEMPLATE_GROUPS.map(([value, label]) => (
          <button
            key={value}
            type="button"
            onClick={() => setGroup(value)}
            className={`rounded-full px-3 py-1.5 text-sm font-medium ring-1 ${
              group === value
                ? "bg-brand-600 text-white ring-brand-600"
                : "bg-white text-slate-600 ring-slate-200 hover:bg-slate-50"
            }`}
          >
            {label}
          </button>
        ))}
      </div>
      {list.length === 0 ? (
        <Card className="p-6 text-sm text-slate-500">
          No templates available.
        </Card>
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
          {list.map((t) => (
            <button
              key={t.id}
              type="button"
              onClick={() => setEditing(t)}
              className="group overflow-hidden rounded-xl bg-white text-left shadow-sm ring-1 ring-slate-200 transition hover:ring-brand-400"
            >
              <div className="flex h-48 items-center justify-center bg-slate-100 p-3">
                <TemplateThumb template={t} />
              </div>
              <div className="p-3">
                <p className="font-medium text-slate-800 group-hover:text-brand-700">
                  {t.title}
                </p>
                <p className="mt-0.5 text-xs text-slate-500">
                  {t.width} × {t.height} px · {t.license_name}
                </p>
              </div>
            </button>
          ))}
        </div>
      )}
      <p className="text-xs text-slate-500">
        Templates were designed for this platform and may be used for your own
        business marketing, including commercially.
      </p>
      {editing && (
        <TemplateEditor
          template={editing}
          photos={photos}
          canSave={data.can.upload}
          onClose={() => setEditing(null)}
          onSaved={(m) => {
            setEditing(null);
            onSaved(m);
          }}
        />
      )}
    </div>
  );
}

/* ---------------------------------------------------------------- stock */

function StockTab({
  data,
  onSaved,
}: {
  data: LibraryResponse;
  onSaved: (m: string) => void;
}) {
  const stockSources = data.sources.filter((s) => s.kind === "stock_api");
  const available = stockSources.filter((s) => s.available);
  const [source, setSource] = useState(available[0]?.key ?? "");
  const [query, setQuery] = useState("");
  const [type, setType] = useState("image");
  const [result, setResult] = useState<{
    items: StockItem[];
    page: number;
    has_more: boolean;
    total: number;
    q: string;
  } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState<string | null>(null);
  const [saved, setSaved] = useState<Set<string>>(new Set());
  const current = stockSources.find((s) => s.key === source);

  async function search(page = 1, e?: FormEvent) {
    e?.preventDefault();
    if (query.trim().length < 2 || !source) return;
    setBusy(true);
    setError(null);
    try {
      const r = await assetService.stockSearch(
        source,
        query.trim(),
        type,
        page,
      );
      setResult((prev) => ({
        items: page > 1 && prev ? [...prev.items, ...r.items] : r.items,
        page: r.page,
        has_more: r.has_more,
        total: r.total,
        q: query.trim(),
      }));
    } catch (err) {
      setError(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  async function save(item: StockItem) {
    setSaving(item.id);
    setError(null);
    try {
      const r = await assetService.stockSave(source, item.id);
      setSaved((s) => new Set(s).add(`${source}:${item.id}`));
      onSaved(r.message);
    } catch (err) {
      setError(getErrorMessage(err));
    } finally {
      setSaving(null);
    }
  }

  if (available.length === 0) {
    return (
      <Card className="space-y-4 p-6">
        <div className="flex items-start gap-3 text-sm text-slate-700">
          <AlertIcon className="mt-0.5 size-5 shrink-0 text-amber-500" />
          <p>
            No stock photo source is enabled yet. A platform admin must verify
            each source’s current license and API terms and add its API key on
            the server before photos can be searched here.
          </p>
        </div>
        <ul className="divide-y divide-slate-100 rounded-lg text-sm ring-1 ring-slate-200">
          {stockSources.map((s) => (
            <li
              key={s.key}
              className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5"
            >
              <span className="font-medium text-slate-800">{s.name}</span>
              <span className="text-xs text-slate-500">
                {s.verified
                  ? "License and API terms verified · not enabled"
                  : "API terms not verified yet"}
              </span>
            </li>
          ))}
        </ul>
        <p className="text-xs text-slate-500">
          You can still upload your own images in “My assets”.
        </p>
      </Card>
    );
  }

  return (
    <div className="space-y-4">
      <Card className="p-4">
        <form
          className="flex flex-wrap items-end gap-3"
          onSubmit={(e) => search(1, e)}
        >
          <label className="text-sm">
            <span className="mb-1 block font-medium text-slate-700">
              Source
            </span>
            <select
              className={selectClass}
              value={source}
              onChange={(e) => {
                setSource(e.target.value);
                setResult(null);
                setType("image");
              }}
            >
              {available.map((s) => (
                <option key={s.key} value={s.key}>
                  {s.name}
                </option>
              ))}
            </select>
          </label>
          {current?.asset_types.includes("illustration") && (
            <label className="text-sm">
              <span className="mb-1 block font-medium text-slate-700">
                Type
              </span>
              <select
                className={selectClass}
                value={type}
                onChange={(e) => setType(e.target.value)}
              >
                <option value="image">Photos</option>
                <option value="illustration">Illustrations</option>
              </select>
            </label>
          )}
          <label className="min-w-56 flex-1 text-sm">
            <span className="mb-1 block font-medium text-slate-700">
              Search
            </span>
            <input
              className={`${selectClass} w-full`}
              value={query}
              maxLength={100}
              placeholder="e.g. grocery store, cafe, team meeting"
              onChange={(e) => setQuery(e.target.value)}
            />
          </label>
          <button
            type="submit"
            className={buttonClass()}
            disabled={busy || query.trim().length < 2}
          >
            {busy ? (
              <SpinnerIcon className="size-4 animate-spin" />
            ) : (
              <SearchIcon className="size-4" />
            )}{" "}
            Search
          </button>
        </form>
        {current && (
          <p className="mt-3 text-xs text-slate-500">
            {current.key === "pexels" ? (
              <>
                Photos provided by{" "}
                <a
                  href="https://www.pexels.com"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="font-medium text-slate-700 underline"
                >
                  Pexels
                </a>
                .{" "}
              </>
            ) : current.key === "unsplash" ? (
              <>
                Photos from{" "}
                <a
                  href="https://unsplash.com/?utm_source=webwhatsapp_crm&utm_medium=referral"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="font-medium text-slate-700 underline"
                >
                  Unsplash
                </a>
                .{" "}
              </>
            ) : null}
            {current.license_name}:{" "}
            <a
              href={current.license_url}
              target="_blank"
              rel="noopener noreferrer"
              className="underline"
            >
              read the license
            </a>{" "}
            · {current.restrictions[0]}
          </p>
        )}
      </Card>

      {error && (
        <p className="rounded-lg bg-rose-50 px-4 py-2 text-sm text-rose-700 ring-1 ring-rose-200">
          {error}
        </p>
      )}

      {result && result.items.length === 0 && (
        <Card className="p-6 text-sm text-slate-500">
          No results for “{result.q}”.
        </Card>
      )}

      {result && result.items.length > 0 && (
        <>
          <div className="columns-2 gap-4 md:columns-3 xl:columns-4">
            {result.items.map((item) => {
              const isSaved = saved.has(`${source}:${item.id}`);
              return (
                <figure
                  key={item.id}
                  className="mb-4 break-inside-avoid overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200"
                >
                  {item.thumb_url && (
                    <img
                      src={item.thumb_url}
                      alt={item.title}
                      loading="lazy"
                      className="w-full"
                    />
                  )}
                  <figcaption className="space-y-2 p-3 text-xs text-slate-600">
                    <p>
                      {item.attribution_text.replace(/ on .*| from .*/, "")} on{" "}
                      <a
                        href={item.source_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="font-medium text-slate-800 underline"
                      >
                        {current?.name}
                      </a>
                      {item.author_url && (
                        <>
                          {" · "}
                          <a
                            href={item.author_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="underline"
                          >
                            {item.author_name}
                          </a>
                        </>
                      )}
                    </p>
                    {data.can.upload && (
                      <button
                        type="button"
                        className={`${buttonClass(isSaved ? "secondary" : "primary")} w-full`}
                        disabled={saving === item.id || isSaved}
                        onClick={() => save(item)}
                      >
                        {saving === item.id ? (
                          <SpinnerIcon className="size-4 animate-spin" />
                        ) : isSaved ? (
                          <CheckIcon className="size-4" />
                        ) : null}
                        {isSaved ? "Saved" : "Save to my assets"}
                      </button>
                    )}
                  </figcaption>
                </figure>
              );
            })}
          </div>
          {result.has_more && (
            <div className="text-center">
              <button
                type="button"
                className={buttonClass("secondary")}
                disabled={busy}
                onClick={() => search(result.page + 1)}
              >
                {busy && <SpinnerIcon className="size-4 animate-spin" />} Load
                more
              </button>
            </div>
          )}
        </>
      )}
    </div>
  );
}

/* ---------------------------------------------------------------- my assets */

function assetImage(a: TenantAsset): string | null {
  if (a.external_url) return a.thumbnail_url ?? a.external_url;
  return a.has_file ? assetService.fileUrl(a) : null;
}

function MineTab({ data }: { data: LibraryResponse }) {
  const [status, setStatus] = useState<"" | AssetStatus>("");
  const [search, setSearch] = useState("");
  const [term, setTerm] = useState("");
  const key = `${status}|${term}`;
  const mine = useApiData(
    () => assetService.mine({ status, search: term }),
    key,
  );
  const [uploading, setUploading] = useState(false);
  const [disabling, setDisabling] = useState<TenantAsset | null>(null);
  const [message, setMessage] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);

  async function act(
    fn: () => Promise<{ message: string } | void>,
    ok: string,
  ) {
    setMessage(null);
    try {
      const r = await fn();
      setMessage({ tone: "success", text: (r && r.message) || ok });
      mine.reload();
    } catch (e) {
      setMessage({ tone: "error", text: getErrorMessage(e) });
    }
  }

  const counts = mine.data?.counts;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap gap-2">
          {(["", "approved", "pending", "disabled"] as const).map((s) => (
            <button
              key={s}
              type="button"
              onClick={() => setStatus(s)}
              className={`rounded-full px-3 py-1.5 text-sm font-medium capitalize ring-1 ${
                status === s
                  ? "bg-brand-600 text-white ring-brand-600"
                  : "bg-white text-slate-600 ring-slate-200 hover:bg-slate-50"
              }`}
            >
              {s || "All"}
              {s && counts ? ` (${counts[s]})` : ""}
            </button>
          ))}
        </div>
        <div className="flex gap-2">
          <form
            onSubmit={(e) => {
              e.preventDefault();
              setTerm(search.trim());
            }}
          >
            <input
              className={selectClass}
              placeholder="Search by title"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              aria-label="Search assets"
            />
          </form>
          {data.can.upload && (
            <button
              type="button"
              className={buttonClass()}
              onClick={() => setUploading(true)}
            >
              <UploadIcon className="size-4" /> Upload
            </button>
          )}
        </div>
      </div>

      {message && <Notice tone={message.tone}>{message.text}</Notice>}

      {mine.error && !mine.data ? (
        <Card>
          <ErrorBlock message={mine.error} onRetry={mine.reload} />
        </Card>
      ) : !mine.data ? (
        <LoadingBlock />
      ) : mine.data.data.length === 0 ? (
        <Card className="p-6 text-sm text-slate-500">
          No assets here yet. Upload your own images, save stock photos, or save
          a design from a template.
        </Card>
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
          {mine.data.data.map((a) => {
            const src = assetImage(a);
            return (
              <Card key={a.id} className="flex flex-col overflow-hidden">
                <div className="flex h-44 items-center justify-center bg-slate-100">
                  {src ? (
                    <img
                      src={src}
                      alt={a.title}
                      loading="lazy"
                      className="max-h-full max-w-full object-contain"
                    />
                  ) : (
                    <span className="text-xs text-slate-400">No preview</span>
                  )}
                </div>
                <div className="flex flex-1 flex-col gap-2 p-3 text-xs text-slate-600">
                  <div className="flex items-start justify-between gap-2">
                    <p className="text-sm font-medium text-slate-800">
                      {a.title}
                    </p>
                    <StatusPill status={a.status} />
                  </div>
                  <p>
                    <span className="font-medium text-slate-700">License:</span>{" "}
                    {a.license_url &&
                    !a.license_url.startsWith("platform://") ? (
                      <a
                        href={a.license_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="underline"
                      >
                        {a.license_name}
                      </a>
                    ) : (
                      a.license_name
                    )}
                  </p>
                  {a.attribution_text && <p>{a.attribution_text}</p>}
                  {a.source_url && !a.source_url.startsWith("platform://") && (
                    <a
                      href={a.source_url}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="truncate text-brand-700 hover:underline"
                    >
                      Source: {a.source_name ?? a.source_url}
                    </a>
                  )}
                  <p className="text-slate-400">
                    {a.origin === "upload"
                      ? "Uploaded"
                      : a.origin === "stock"
                        ? "Saved"
                        : "Designed"}{" "}
                    by {a.created_by ?? "—"} · {formatDate(a.created_at)}
                  </p>
                  {a.status_reason && (
                    <p className="text-rose-700">Disabled: {a.status_reason}</p>
                  )}
                  <div className="mt-auto flex flex-wrap gap-1.5 pt-1">
                    {a.has_file && (
                      <a
                        href={assetService.fileUrl(a)}
                        target="_blank"
                        rel="noopener noreferrer"
                        className={buttonClass("secondary")}
                        title="Open file"
                      >
                        <DownloadIcon className="size-4" />
                      </a>
                    )}
                    {a.can.approve && (
                      <button
                        type="button"
                        className={buttonClass()}
                        onClick={() =>
                          act(() => assetService.approve(a.id), "Approved.")
                        }
                      >
                        Approve
                      </button>
                    )}
                    {a.can.disable && (
                      <button
                        type="button"
                        className={buttonClass("secondary")}
                        onClick={() => setDisabling(a)}
                      >
                        Disable
                      </button>
                    )}
                    {a.can.delete && (
                      <button
                        type="button"
                        className={buttonClass("secondary")}
                        title="Delete"
                        onClick={() =>
                          window.confirm(
                            `Delete “${a.title}”? This cannot be undone.`,
                          ) && act(() => assetService.remove(a.id), "Deleted.")
                        }
                      >
                        <TrashIcon className="size-4" />
                      </button>
                    )}
                  </div>
                </div>
              </Card>
            );
          })}
        </div>
      )}

      {uploading && (
        <UploadModal
          licenseTypes={mine.data?.license_types ?? {}}
          onClose={() => setUploading(false)}
          onDone={(m) => {
            setUploading(false);
            setMessage({ tone: "success", text: m });
            mine.reload();
          }}
        />
      )}
      {disabling && (
        <ReasonModal
          title={`Disable “${disabling.title}”`}
          onClose={() => setDisabling(null)}
          onSubmit={async (reason) => {
            await assetService.disable(disabling.id, reason);
            setDisabling(null);
            setMessage({ tone: "success", text: "Asset disabled." });
            mine.reload();
          }}
        />
      )}
    </div>
  );
}

function UploadModal({
  licenseTypes,
  onClose,
  onDone,
}: {
  licenseTypes: Record<string, string>;
  onClose: () => void;
  onDone: (m: string) => void;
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
      onDone(r.message);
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
    <Modal title="Upload an image" open onClose={onClose}>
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

/* ---------------------------------------------------------------- fonts + licenses */

function FontsTab({ fonts }: { fonts: LibraryAsset[] }) {
  const [sample, setSample] = useState("Grand Opening Sale — नमस्ते 2026");
  useEffect(() => {
    ensureFonts(
      fonts.map((f) => ({
        family: f.content?.family ?? f.title,
        weights: f.content?.weights,
      })),
    );
  }, [fonts]);

  return (
    <Card>
      <CardHeader
        title="Fonts"
        description="Google Fonts under the SIL Open Font License 1.1 — free for commercial use, including logos and print. Fonts load from Google Fonts in your browser."
        actions={
          <input
            className={selectClass}
            value={sample}
            onChange={(e) => setSample(e.target.value)}
            aria-label="Sample text"
          />
        }
      />
      {fonts.length === 0 ? (
        <p className="p-5 text-sm text-slate-500">No fonts available.</p>
      ) : (
        <ul className="divide-y divide-slate-100">
          {fonts.map((f) => (
            <li
              key={f.id}
              className="flex flex-wrap items-center justify-between gap-3 px-5 py-4"
            >
              <div className="min-w-0">
                <p
                  className="truncate text-2xl text-slate-900"
                  style={{
                    fontFamily: `"${f.content?.family ?? f.title}", sans-serif`,
                  }}
                >
                  {sample || f.title}
                </p>
                <p className="mt-1 text-xs text-slate-500">
                  {f.title} · {f.content?.category} ·{" "}
                  <a
                    href={f.license_url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="underline"
                  >
                    {f.license_name}
                  </a>
                </p>
              </div>
              <a
                href={f.source_url}
                target="_blank"
                rel="noopener noreferrer"
                className={buttonClass("secondary")}
              >
                Get font
              </a>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}

function LicensesTab({ sources }: { sources: AssetSource[] }) {
  const sorted = useMemo(
    () =>
      [...sources].sort((a, b) => Number(b.available) - Number(a.available)),
    [sources],
  );
  return (
    <div className="space-y-4">
      <p className="text-sm text-slate-600">
        Nothing is labelled free or copyright-free unless its license was
        checked on the official page. Each source shows when that check
        happened. Content can still contain trademarks or recognisable people —
        follow the restrictions below.
      </p>
      <div className="grid gap-4 lg:grid-cols-2">
        {sorted.map((s) => (
          <Card key={s.key} className="space-y-3 p-5 text-sm">
            <div className="flex items-start justify-between gap-2">
              <div>
                <p className="font-semibold text-slate-900">{s.name}</p>
                <a
                  href={
                    s.license_url.startsWith("platform://")
                      ? undefined
                      : s.license_url
                  }
                  target="_blank"
                  rel="noopener noreferrer"
                  className="text-brand-700 hover:underline"
                >
                  {s.license_name}
                </a>
              </div>
              <span
                className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ${
                  s.available
                    ? "bg-emerald-50 text-emerald-700 ring-emerald-200"
                    : "bg-slate-100 text-slate-600 ring-slate-200"
                }`}
              >
                {s.available
                  ? "Available"
                  : s.verified
                    ? "Not enabled"
                    : "Not verified"}
              </span>
            </div>
            <p className="text-slate-600">{s.license_summary}</p>
            <p className="text-xs text-slate-500">
              License checked:{" "}
              {s.license_verified_at
                ? formatDate(s.license_verified_at)
                : "not yet"}
              {s.kind === "stock_api" && (
                <>
                  {" "}
                  · API terms checked:{" "}
                  {s.api_terms_verified_at
                    ? formatDate(s.api_terms_verified_at)
                    : "not yet"}
                </>
              )}
            </p>
            {s.restrictions.length > 0 && (
              <div>
                <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                  Not allowed
                </p>
                <ul className="mt-1 list-disc space-y-0.5 pl-5 text-slate-600">
                  {s.restrictions.map((r) => (
                    <li key={r}>{r}</li>
                  ))}
                </ul>
              </div>
            )}
            {s.api_rules.length > 0 && s.kind === "stock_api" && (
              <div>
                <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                  How we follow the API terms
                </p>
                <ul className="mt-1 list-disc space-y-0.5 pl-5 text-slate-600">
                  {s.api_rules.map((r) => (
                    <li key={r}>{r}</li>
                  ))}
                </ul>
              </div>
            )}
          </Card>
        ))}
      </div>
      <Card className="p-5 text-sm text-slate-600">
        <p className="font-medium text-slate-800">
          Sources we deliberately do not include
        </p>
        <ul className="mt-2 list-disc space-y-1 pl-5">
          <li>
            unDraw illustrations — their license forbids compiling the
            illustrations into another library or app.
          </li>
          <li>
            Openverse — its API terms could not be verified yet, and each item
            carries its own Creative Commons license.
          </li>
          <li>
            Google image search or scraped images — copyright status is unknown.
          </li>
        </ul>
      </Card>
    </div>
  );
}
