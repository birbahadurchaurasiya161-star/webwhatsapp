import { useState } from "react";
import { Link, useNavigate } from "react-router";
import { TemplateThumb } from "@/components/assets/TemplateEditor";
import {
  blankDocument,
  clampSize,
  fromTemplate,
  SIZE_PRESETS,
} from "@/components/designs/designModel";
import {
  CopyIcon,
  PencilIcon,
  PlusIcon,
  SearchIcon,
  SpinnerIcon,
  TrashIcon,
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
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { assetService } from "@/services/assetService";
import { designService } from "@/services/designService";
import type { LibraryAsset, TemplateContent } from "@/types/assets";
import type { DesignSummary } from "@/types/designs";

/** Image Template Editor — workspace के saved designs */
export function DesignsPage() {
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const list = useApiData(() => designService.list(query), query);
  const [creating, setCreating] = useState(false);
  const [message, setMessage] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [deleting, setDeleting] = useState<DesignSummary | null>(null);
  const navigate = useNavigate();

  async function duplicate(d: DesignSummary) {
    try {
      await designService.duplicate(d.id);
      setMessage({ tone: "success", text: `“${d.name}” duplicated.` });
      list.reload();
    } catch (e) {
      setMessage({ tone: "error", text: getErrorMessage(e) });
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Design editor"
        description="Create social posts, banners and WhatsApp promos from ready-made templates. Designs are private to this workspace."
        actions={
          list.data?.can.create && (
            <button className={buttonClass()} onClick={() => setCreating(true)}>
              <PlusIcon className="size-4" /> New design
            </button>
          )
        }
      />

      {message && <Notice tone={message.tone}>{message.text}</Notice>}

      <form
        className="flex max-w-md gap-2"
        onSubmit={(e) => {
          e.preventDefault();
          setQuery(search.trim());
        }}
      >
        <input
          className={`${selectClass} flex-1`}
          placeholder="Search designs by name"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          aria-label="Search designs"
        />
        <button className={buttonClass("secondary")} type="submit">
          <SearchIcon className="size-4" /> Search
        </button>
      </form>

      {list.error && <ErrorBlock message={list.error} onRetry={list.reload} />}
      {!list.data && list.loading && <LoadingBlock />}
      {list.data && list.data.data.length === 0 && (
        <Card>
          <EmptyBlock
            title={query ? "No designs match your search" : "No designs yet"}
            description={
              list.data.can.create
                ? "Click “New design” to start from a template or a blank canvas."
                : "Designs created by your team will appear here."
            }
          />
        </Card>
      )}

      {list.data && list.data.data.length > 0 && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
          {list.data.data.map((d) => (
            <Card key={d.id} className="overflow-hidden">
              <Link
                to={`/designs/${d.id}`}
                className="block bg-slate-100"
                aria-label={`Open ${d.name}`}
              >
                <div className="flex aspect-square items-center justify-center p-3">
                  {d.has_thumbnail ? (
                    <img
                      src={designService.thumbnailUrl(d)}
                      alt=""
                      className="max-h-full max-w-full rounded shadow-sm"
                      loading="lazy"
                    />
                  ) : (
                    <span className="text-xs text-slate-500">
                      Open and save to see a preview
                    </span>
                  )}
                </div>
              </Link>
              <div className="space-y-2 p-3">
                <div>
                  <Link
                    to={`/designs/${d.id}`}
                    className="block truncate text-sm font-semibold text-slate-900 hover:text-brand-700"
                  >
                    {d.name}
                  </Link>
                  <p className="text-xs text-slate-500">
                    {d.width} × {d.height}px
                    {d.template ? ` · from “${d.template.title}”` : ""}
                  </p>
                  <p className="text-xs text-slate-500">
                    Updated {formatDateTime(d.updated_at)}
                    {d.updated_by ? ` by ${d.updated_by}` : ""}
                  </p>
                </div>
                <div className="flex flex-wrap gap-1.5">
                  <Link
                    to={`/designs/${d.id}`}
                    className={buttonClass("secondary")}
                  >
                    <PencilIcon className="size-4" />{" "}
                    {d.can.edit ? "Edit" : "View"}
                  </Link>
                  {d.can.edit && (
                    <button
                      className={buttonClass("secondary")}
                      onClick={() => duplicate(d)}
                      title="Duplicate"
                    >
                      <CopyIcon className="size-4" />
                      <span className="sr-only">Duplicate {d.name}</span>
                    </button>
                  )}
                  {d.can.delete && (
                    <button
                      className={buttonClass("secondary")}
                      onClick={() => setDeleting(d)}
                      title="Delete"
                    >
                      <TrashIcon className="size-4 text-rose-600" />
                      <span className="sr-only">Delete {d.name}</span>
                    </button>
                  )}
                </div>
              </div>
            </Card>
          ))}
        </div>
      )}

      {creating && (
        <NewDesignModal
          onClose={() => setCreating(false)}
          onCreated={(id) => navigate(`/designs/${id}`)}
        />
      )}

      {deleting && (
        <Modal
          title={`Delete “${deleting.name}”?`}
          open
          onClose={() => setDeleting(null)}
        >
          <p className="text-sm text-slate-600">
            The design and its preview are deleted permanently. Images exported
            to “My assets” are kept.
          </p>
          <div className="mt-4 flex justify-end gap-2">
            <button
              className={buttonClass("secondary")}
              onClick={() => setDeleting(null)}
            >
              Cancel
            </button>
            <button
              className={buttonClass("danger")}
              onClick={async () => {
                try {
                  await designService.remove(deleting.id);
                  setMessage({
                    tone: "success",
                    text: `“${deleting.name}” deleted.`,
                  });
                  list.reload();
                } catch (e) {
                  setMessage({ tone: "error", text: getErrorMessage(e) });
                } finally {
                  setDeleting(null);
                }
              }}
            >
              Delete design
            </button>
          </div>
        </Modal>
      )}
    </div>
  );
}

/** Step 1: template या blank size चुनो */
function NewDesignModal({
  onClose,
  onCreated,
}: {
  onClose: () => void;
  onCreated: (id: string) => void;
}) {
  const library = useApiData(() => assetService.library(), "library");
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [custom, setCustom] = useState({ width: 1080, height: 1080 });

  async function create(
    key: string,
    name: string,
    document: ReturnType<typeof blankDocument>,
    template?: string,
  ) {
    setBusy(key);
    setError(null);
    try {
      const d = await designService.create(name, document, template);
      onCreated(d.id);
    } catch (e) {
      setError(getErrorMessage(e));
      setBusy(null);
    }
  }

  const templates: LibraryAsset[] = library.data?.templates ?? [];
  const groups = [
    ["whatsapp", "WhatsApp promotions"],
    ["social", "Social media posts"],
    ["banner", "Business banners"],
  ] as const;

  return (
    <Modal title="New design" open onClose={onClose} wide>
      <div className="space-y-6">
        {error && <Notice tone="error">{error}</Notice>}

        <section>
          <h3 className="text-sm font-semibold text-slate-900">Start blank</h3>
          <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3">
            {SIZE_PRESETS.map((p) => (
              <button
                key={p.key}
                type="button"
                disabled={!!busy}
                onClick={() =>
                  create(p.key, p.label, blankDocument(p.width, p.height))
                }
                className="rounded-lg border border-slate-200 p-3 text-left hover:border-brand-400 hover:bg-brand-50 disabled:opacity-60"
              >
                <span className="flex items-center gap-1.5 text-sm font-medium text-slate-900">
                  {busy === p.key && (
                    <SpinnerIcon className="size-4 animate-spin" />
                  )}
                  {p.label}
                </span>
                <span className="text-xs text-slate-500">
                  {p.width} × {p.height}px
                </span>
              </button>
            ))}
          </div>
          <form
            className="mt-3 flex flex-wrap items-end gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              const w = clampSize(custom.width);
              const h = clampSize(custom.height);
              create("custom", `Custom ${w}×${h}`, blankDocument(w, h));
            }}
          >
            <label className="text-xs text-slate-600">
              Width (px)
              <input
                type="number"
                min={100}
                max={4000}
                className={`${selectClass} mt-1 w-28`}
                value={custom.width}
                onChange={(e) =>
                  setCustom({ ...custom, width: Number(e.target.value) })
                }
              />
            </label>
            <label className="text-xs text-slate-600">
              Height (px)
              <input
                type="number"
                min={100}
                max={4000}
                className={`${selectClass} mt-1 w-28`}
                value={custom.height}
                onChange={(e) =>
                  setCustom({ ...custom, height: Number(e.target.value) })
                }
              />
            </label>
            <button
              type="submit"
              className={buttonClass("secondary")}
              disabled={!!busy}
            >
              {busy === "custom" && (
                <SpinnerIcon className="size-4 animate-spin" />
              )}{" "}
              Custom size
            </button>
          </form>
        </section>

        {library.error && (
          <ErrorBlock message={library.error} onRetry={library.reload} />
        )}
        {library.loading && !library.data && (
          <LoadingBlock label="Loading templates…" />
        )}
        {groups.map(([type, label]) => {
          const items = templates.filter((t) => t.type === `${type}_template`);
          if (items.length === 0) return null;
          return (
            <section key={type}>
              <h3 className="text-sm font-semibold text-slate-900">{label}</h3>
              <div className="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-3">
                {items.map((t) => (
                  <button
                    key={t.id}
                    type="button"
                    disabled={!!busy}
                    onClick={() =>
                      create(
                        t.id,
                        t.title,
                        fromTemplate(t.content as TemplateContent),
                        t.id,
                      )
                    }
                    className="group overflow-hidden rounded-lg border border-slate-200 text-left hover:border-brand-400 disabled:opacity-60"
                  >
                    <div className="flex aspect-square items-center justify-center bg-slate-100 p-2">
                      <TemplateThumb template={t} />
                    </div>
                    <div className="flex items-center gap-1.5 px-2 py-1.5 text-xs font-medium text-slate-800">
                      {busy === t.id && (
                        <SpinnerIcon className="size-3.5 animate-spin" />
                      )}
                      {t.title}
                    </div>
                  </button>
                ))}
              </div>
            </section>
          );
        })}
        <p className="text-xs text-slate-500">
          Templates are original designs made for this platform and may be used
          for your business marketing. Fonts are from Google Fonts (SIL Open
          Font License).
        </p>
      </div>
    </Modal>
  );
}
