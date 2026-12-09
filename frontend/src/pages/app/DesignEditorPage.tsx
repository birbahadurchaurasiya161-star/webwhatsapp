import axios from "axios";
import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useParams } from "react-router";
import { UploadModal } from "@/components/assets/UploadModal";
import {
  duplicateElement,
  moveLayer,
  removeElement,
  TOOL_TABS,
  updateElement,
  usedAssets,
  usedFonts,
  type ToolTab,
} from "@/components/designs/designModel";
import { loadFonts, renderBlob } from "@/components/designs/designRenderer";
import { EditorStage } from "@/components/designs/EditorStage";
import { PropertiesPanel } from "@/components/designs/PropertiesPanel";
import { ToolPanel, type ImageTarget } from "@/components/designs/ToolPanel";
import { useDesignImages } from "@/components/designs/useDesignImages";
import { useHistory } from "@/components/designs/useHistory";
import {
  ArrowLeftIcon,
  CheckIcon,
  DownloadIcon,
  EyeIcon,
  SpinnerIcon,
} from "@/components/icons";
import { ErrorBlock, LoadingBlock, Modal } from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { useMediaQuery } from "@/hooks/useMediaQuery";
import { getErrorMessage } from "@/lib/api";
import { buttonClass } from "@/lib/uiStyles";
import { assetService } from "@/services/assetService";
import { designService } from "@/services/designService";
import type { TenantAsset } from "@/types/assets";
import type {
  DesignDetail,
  DesignDocument,
  DesignElement,
} from "@/types/designs";

/** /designs/:id — design load होने के बाद editor (history उसी document से शुरू) */
export function DesignEditorPage() {
  const { id = "" } = useParams();
  const design = useApiData(() => designService.get(id), id);

  if (design.error) {
    return (
      <div className="space-y-4 p-6">
        <Link
          to="/designs"
          className="inline-flex items-center gap-1 text-sm text-slate-600 hover:text-slate-900"
        >
          <ArrowLeftIcon className="size-4" /> All designs
        </Link>
        <ErrorBlock message={design.error} onRetry={design.reload} />
      </div>
    );
  }
  if (!design.data || design.data.id !== id)
    return <LoadingBlock label="Opening design…" />;
  return (
    <Editor
      key={`${design.data.id}:${design.data.version}`}
      detail={design.data}
      onReload={design.reload}
    />
  );
}

function slug(text: string) {
  return (
    text
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, "-")
      .replace(/(^-|-$)/g, "")
      .slice(0, 60) || "design"
  );
}

function download(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

type Notice = {
  tone: "success" | "error" | "info";
  text: string;
  action?: { label: string; run: () => void };
};

function Editor({
  detail,
  onReload,
}: {
  detail: DesignDetail;
  onReload: () => void;
}) {
  const canEdit = detail.can.edit;
  const history = useHistory<DesignDocument>(detail.document);
  const [draft, setDraft] = useState<DesignDocument | null>(null);
  const doc = draft ?? history.value;
  const [saved, setSaved] = useState<{ doc: DesignDocument; name: string }>({
    doc: detail.document,
    name: detail.name,
  });
  const [version, setVersion] = useState(detail.version);
  const [name, setName] = useState(detail.name);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [tab, setTab] = useState<ToolTab>("text");
  const [target, setTarget] = useState<ImageTarget>(null);
  const [zoom, setZoom] = useState(1);
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [conflict, setConflict] = useState(false);
  const [focusText, setFocusText] = useState(0);
  const [preview, setPreview] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [uploadRole, setUploadRole] = useState<"photo" | "logo" | null>(null);
  const [fontsVersion, setFontsVersion] = useState(0);
  const wide = useMediaQuery("(min-width: 1280px)");
  const small = !useMediaQuery("(min-width: 768px)");
  const [toolsOpen, setToolsOpen] = useState(false);

  const fonts = useApiData(() => designService.fonts(), "design-fonts");
  const library = useApiData(() => assetService.library(), "library");
  const mine = useApiData(
    () => assetService.mine({ status: "approved" }),
    "mine-approved",
  );
  const { images, failed } = useDesignImages(usedAssets(doc));

  const dirty = doc !== saved.doc || name !== saved.name;
  const selected = useMemo(
    () => doc.elements.find((e) => e.id === selectedId) ?? null,
    [doc, selectedId],
  );
  const unavailable = detail.assets.filter((a) => !a.usable).map((a) => a.id);
  const missing = usedAssets(doc).filter(
    (a) => failed.has(a) || unavailable.includes(a),
  );

  // Fonts (Google Fonts, OFL) — load होने पर canvas दोबारा
  const fontKey = usedFonts(doc).sort().join("|");
  useEffect(() => {
    let alive = true;
    const weights = Object.fromEntries(
      (fonts.data ?? []).map((f) => [f.family, f.weights]),
    );
    loadFonts(doc, weights).then(() => alive && setFontsVersion((v) => v + 1));
    return () => {
      alive = false;
    };
    // doc सिर्फ़ font list के लिए; fontKey बदले तभी
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [fontKey, fonts.data]);

  // कोई भी font देर से load हो तो canvas दोबारा बनाओ
  useEffect(() => {
    const bump = () => setFontsVersion((v) => v + 1);
    document.fonts.addEventListener("loadingdone", bump);
    return () => document.fonts.removeEventListener("loadingdone", bump);
  }, []);

  // बिना save किए tab बंद करने पर चेतावनी
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => e.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  const commit = history.commit;
  const change = useCallback(
    (patch: Partial<DesignElement>) => {
      if (!selectedId) return;
      commit(
        (d) => updateElement(d, selectedId, patch),
        `${selectedId}:${Object.keys(patch).sort().join(",")}`,
      );
    },
    [commit, selectedId],
  );

  const save = useCallback(async (): Promise<boolean> => {
    if (!canEdit || saving) return false;
    setSaving(true);
    try {
      const scale = Math.min(1, 480 / Math.max(doc.width, doc.height));
      const thumb = await renderBlob(doc, images, "image/jpeg", {
        scale,
        quality: 0.8,
      }).catch(() => null);
      const result = await designService.save(
        detail.id,
        name.trim() || "Untitled design",
        doc,
        version,
        thumb,
      );
      setVersion(result.version);
      setSaved({ doc, name });
      setNotice({ tone: "success", text: "Design saved." });
      return true;
    } catch (e) {
      if (axios.isAxiosError(e) && e.response?.status === 409) {
        setConflict(true);
      } else {
        setNotice({ tone: "error", text: getErrorMessage(e) });
      }
      return false;
    } finally {
      setSaving(false);
    }
  }, [canEdit, saving, doc, images, detail.id, name, version]);

  async function exportImage(format: "png" | "jpg", scale: number) {
    setExporting(true);
    try {
      const blob = await renderBlob(
        doc,
        images,
        format === "png" ? "image/png" : "image/jpeg",
        { scale, quality: 0.92 },
      );
      download(
        blob,
        `${slug(name)}-${doc.width * scale}x${doc.height * scale}.${format}`,
      );
      setNotice({
        tone: missing.length ? "info" : "success",
        text: missing.length
          ? `Downloaded ${format.toUpperCase()}. ${missing.length} unavailable image(s) were left out.`
          : `Downloaded ${format.toUpperCase()} (${doc.width * scale} × ${doc.height * scale}px).`,
      });
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setExporting(false);
    }
  }

  async function saveToAssets() {
    setExporting(true);
    try {
      if (dirty && !(await save())) return;
      const blob = await renderBlob(doc, images, "image/png");
      const message = await designService.exportToAssets(
        detail.id,
        blob,
        "png",
      );
      mine.reload();
      setNotice({
        tone: "success",
        text: usedAssets(doc).length
          ? `${message} It keeps the credits and licenses of the images used.`
          : message,
      });
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setExporting(false);
    }
  }

  function deleteSelected() {
    if (!selectedId) return;
    commit((d) => removeElement(d, selectedId));
    setSelectedId(null);
  }

  function duplicateSelected() {
    if (!selectedId) return;
    const r = duplicateElement(doc, selectedId);
    if (r.id) {
      commit(r.doc);
      setSelectedId(r.id);
    }
  }

  // Keyboard shortcuts (input में टाइप करते समय नहीं)
  useEffect(() => {
    function onKey(e: KeyboardEvent) {
      const t = e.target as HTMLElement;
      const typing = t.closest(
        "input, textarea, select, [contenteditable=true]",
      );
      const mod = e.ctrlKey || e.metaKey;
      if (mod && e.key.toLowerCase() === "s") {
        e.preventDefault();
        void save();
        return;
      }
      if (typing || !canEdit) return;
      if (mod && e.key.toLowerCase() === "z") {
        e.preventDefault();
        if (e.shiftKey) history.redo();
        else history.undo();
      } else if (mod && e.key.toLowerCase() === "y") {
        e.preventDefault();
        history.redo();
      } else if (mod && e.key.toLowerCase() === "d" && selectedId) {
        e.preventDefault();
        duplicateSelected();
      } else if ((e.key === "Delete" || e.key === "Backspace") && selectedId) {
        e.preventDefault();
        deleteSelected();
      } else if (e.key === "Escape") {
        setSelectedId(null);
      } else if (selected && e.key.startsWith("Arrow")) {
        e.preventDefault();
        const step = e.shiftKey ? 10 : 1;
        const dx =
          e.key === "ArrowLeft" ? -step : e.key === "ArrowRight" ? step : 0;
        const dy =
          e.key === "ArrowUp" ? -step : e.key === "ArrowDown" ? step : 0;
        commit(
          (d) =>
            updateElement(d, selected.id, {
              x: selected.x + dx,
              y: selected.y + dy,
            }),
          `${selected.id}:nudge`,
        );
      }
    }
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  });

  async function afterUpload(
    message: string,
    asset: TenantAsset,
    role: "photo" | "logo",
  ) {
    setUploadRole(null);
    mine.reload();
    if (asset.status === "approved") {
      setNotice({ tone: "success", text: message });
      return;
    }
    setNotice({
      tone: "info",
      text: asset.can.approve
        ? "Uploaded and waiting for approval. You have approve permission — approve it to use it in this design."
        : "Uploaded. It will appear here once someone with “Approve assets” permission approves it.",
      action: asset.can.approve
        ? {
            label: "Approve now",
            run: async () => {
              try {
                await assetService.approve(asset.id);
                mine.reload();
                setTab(role === "logo" ? "logo" : "images");
                setNotice({
                  tone: "success",
                  text: `“${asset.title}” approved — click it in the list to add it.`,
                });
              } catch (err) {
                setNotice({ tone: "error", text: getErrorMessage(err) });
              }
            },
          }
        : undefined,
    });
  }

  const zoomLevels = [0.5, 0.75, 1, 1.5, 2, 3];

  const propsContent = (
    <>
      {selected ? (
        <>
          <h2 className="mb-3 text-sm font-semibold capitalize text-slate-900">
            {selected.type === "image"
              ? selected.role === "logo"
                ? "Logo"
                : "Image"
              : selected.type === "text"
                ? "Text"
                : "Shape"}
          </h2>
          <PropertiesPanel
            element={selected}
            fonts={fonts.data ?? []}
            focusText={focusText}
            onChange={change}
            onDuplicate={duplicateSelected}
            onDelete={deleteSelected}
            onLayer={(to) => commit((d) => moveLayer(d, selected.id, to))}
            onReplaceImage={(el) => {
              setTarget({ kind: "element", id: el.id });
              setTab(el.role === "logo" ? "logo" : "images");
            }}
          />
        </>
      ) : (
        <div className="space-y-3 text-sm text-slate-600">
          <h2 className="text-sm font-semibold text-slate-900">
            Getting started
          </h2>
          <ol className="list-decimal space-y-1.5 pl-4 text-xs">
            <li>
              Click any text, picture or shape on the canvas to change it.
            </li>
            <li>Drag to move. Drag the small squares to resize.</li>
            <li>
              Use the tools on the left to add text, images, your logo or change
              the background.
            </li>
            <li>Click Save, then Export to download a PNG or JPG.</li>
          </ol>
          <div className="rounded-lg bg-slate-50 p-2 text-[11px] text-slate-600">
            <p className="font-medium text-slate-700">Shortcuts</p>
            <p>Ctrl+Z undo · Ctrl+Y redo · Ctrl+S save</p>
            <p>Ctrl+D duplicate · Delete remove</p>
            <p>Arrow keys nudge (Shift = 10px)</p>
          </div>
        </div>
      )}
    </>
  );

  return (
    <div className="flex h-[calc(100vh-4rem)] flex-col bg-white">
      {/* Top bar */}
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 px-3 py-2">
        <Link
          to="/designs"
          className="inline-flex items-center gap-1 rounded-md px-2 py-1.5 text-sm text-slate-600 hover:bg-slate-100"
          onClick={(e) =>
            dirty &&
            !window.confirm(
              "You have unsaved changes. Leave without saving?",
            ) &&
            e.preventDefault()
          }
        >
          <ArrowLeftIcon className="size-4" /> Designs
        </Link>
        <input
          className="min-w-0 flex-1 rounded-md border border-transparent px-2 py-1.5 text-sm font-semibold text-slate-900 hover:border-slate-300 focus:border-brand-500 focus:outline-none sm:max-w-xs"
          value={name}
          maxLength={150}
          onChange={(e) => setName(e.target.value)}
          readOnly={!canEdit}
          aria-label="Design name"
        />
        <span className="text-xs text-slate-500">
          {doc.width} × {doc.height}px
        </span>
        {canEdit && (
          <span className="text-xs text-slate-500" aria-live="polite">
            {saving
              ? "Saving…"
              : dirty
                ? "Unsaved changes"
                : "All changes saved"}
          </span>
        )}
        <div className="ml-auto flex flex-wrap items-center gap-1.5">
          {canEdit && small && (
            <button
              className={buttonClass(toolsOpen ? "primary" : "secondary")}
              onClick={() => setToolsOpen((o) => !o)}
              aria-expanded={toolsOpen}
            >
              {selected ? "Edit" : "Tools"}
            </button>
          )}
          {canEdit && (
            <>
              <button
                className={buttonClass("secondary")}
                onClick={history.undo}
                disabled={!history.canUndo}
                title="Undo (Ctrl+Z)"
              >
                ↶ <span className="hidden sm:inline">Undo</span>
              </button>
              <button
                className={buttonClass("secondary")}
                onClick={history.redo}
                disabled={!history.canRedo}
                title="Redo (Ctrl+Y)"
              >
                ↷ <span className="hidden sm:inline">Redo</span>
              </button>
            </>
          )}
          <select
            className="rounded-md border border-slate-300 px-2 py-2 text-sm"
            value={zoom}
            onChange={(e) => setZoom(Number(e.target.value))}
            aria-label="Zoom"
          >
            {zoomLevels.map((z) => (
              <option key={z} value={z}>
                {z === 1 ? "Fit" : `${Math.round(z * 100)}% of fit`}
              </option>
            ))}
          </select>
          <button
            className={buttonClass("secondary")}
            onClick={() => setPreview(true)}
          >
            <EyeIcon className="size-4" /> Preview
          </button>
          <ExportMenu
            busy={exporting}
            canSaveToAssets={canEdit}
            onExport={exportImage}
            onSaveToAssets={saveToAssets}
            maxSide={Math.max(doc.width, doc.height)}
          />
          {canEdit && (
            <button
              className={buttonClass()}
              onClick={() => void save()}
              disabled={saving || !dirty}
              title="Save (Ctrl+S)"
            >
              {saving ? (
                <SpinnerIcon className="size-4 animate-spin" />
              ) : (
                <CheckIcon className="size-4" />
              )}{" "}
              Save
            </button>
          )}
        </div>
      </div>

      {notice && (
        <div
          role="status"
          className={`flex items-center gap-3 border-b px-4 py-2 text-sm ${
            notice.tone === "error"
              ? "border-rose-200 bg-rose-50 text-rose-800"
              : notice.tone === "info"
                ? "border-amber-200 bg-amber-50 text-amber-900"
                : "border-emerald-200 bg-emerald-50 text-emerald-800"
          }`}
        >
          <span className="flex-1">{notice.text}</span>
          {notice.action && (
            <button
              className="rounded-md bg-white px-2.5 py-1 text-xs font-medium shadow-sm ring-1 ring-slate-300 hover:bg-slate-50"
              onClick={notice.action.run}
            >
              {notice.action.label}
            </button>
          )}
          <button className="text-xs underline" onClick={() => setNotice(null)}>
            Dismiss
          </button>
        </div>
      )}
      {missing.length > 0 && (
        <div className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
          {missing.length} image(s) in this design are no longer available
          (disabled or deleted). Replace or remove them before saving — they are
          left out of exports.
        </div>
      )}
      {!canEdit && (
        <div className="border-b border-slate-200 bg-slate-50 px-4 py-2 text-sm text-slate-700">
          You can view and download this design. Ask a manager for “Upload
          assets” permission to edit it.
        </div>
      )}

      <div className="relative flex min-h-0 flex-1">
        {/* Left: tools (छोटी screen पर drawer) */}
        {canEdit && (!small || toolsOpen) && (
          <aside
            className={`flex w-80 shrink-0 border-r border-slate-200 bg-white ${small ? "absolute inset-y-0 left-0 z-20 shadow-xl" : ""}`}
          >
            <nav
              className="flex w-20 shrink-0 flex-col gap-0.5 border-r border-slate-100 bg-slate-50 p-1"
              aria-label="Editor tools"
            >
              {TOOL_TABS.map(([key, label]) => (
                <button
                  key={key}
                  type="button"
                  onClick={() => {
                    setTab(key);
                    if (key !== "images" && key !== "logo") setTarget(null);
                  }}
                  aria-pressed={tab === key}
                  className={`rounded-md px-1 py-2 text-[11px] font-medium ${tab === key ? "bg-white text-brand-700 shadow-sm ring-1 ring-slate-200" : "text-slate-600 hover:bg-white"}`}
                >
                  {label}
                </button>
              ))}
            </nav>
            <div className="min-w-0 flex-1 overflow-y-auto p-3">
              {!wide && selected && !target ? (
                <>
                  <button
                    type="button"
                    className="mb-2 text-xs font-medium text-brand-700 hover:underline"
                    onClick={() => setSelectedId(null)}
                  >
                    ← Back to tools
                  </button>
                  {propsContent}
                </>
              ) : (
                <>
                  <h2 className="mb-3 text-sm font-semibold text-slate-900">
                    {TOOL_TABS.find(([k]) => k === tab)?.[1]}
                  </h2>
                  <ToolPanel
                    tab={tab}
                    doc={doc}
                    templates={library.data?.templates ?? []}
                    images={mine.data?.data ?? []}
                    imagesLoading={mine.loading}
                    canUpload={canEdit}
                    selected={selected}
                    target={target}
                    onTarget={(t) => {
                      setTarget(t);
                      if (t?.kind === "background") setTab("images");
                    }}
                    commit={commit}
                    onSelect={setSelectedId}
                    onUpload={setUploadRole}
                    onNotice={(text) => setNotice({ tone: "info", text })}
                  />
                </>
              )}
            </div>
          </aside>
        )}

        {/* Center: canvas */}
        <main className="min-w-0 flex-1">
          <EditorStage
            doc={doc}
            images={images}
            fontsVersion={fontsVersion}
            selectedId={selectedId}
            readOnly={!canEdit}
            zoom={zoom}
            onSelect={setSelectedId}
            onPreview={setDraft}
            onCommit={(d) => commit(d)}
            onEditText={(id) => {
              setSelectedId(id);
              setFocusText((n) => n + 1);
            }}
          />
        </main>

        {/* Right: properties (बड़ी screen) */}
        {canEdit && wide && (
          <aside className="w-72 shrink-0 overflow-y-auto border-l border-slate-200 p-3">
            {propsContent}
          </aside>
        )}
      </div>

      {preview && (
        <PreviewModal
          doc={doc}
          images={images}
          name={name}
          onClose={() => setPreview(false)}
        />
      )}

      {uploadRole && (
        <UploadModal
          heading={
            uploadRole === "logo" ? "Upload your logo" : "Upload an image"
          }
          licenseTypes={mine.data?.license_types ?? {}}
          onClose={() => setUploadRole(null)}
          onDone={(m, asset) => afterUpload(m, asset, uploadRole)}
        />
      )}

      {conflict && (
        <Modal
          title="This design was changed elsewhere"
          open
          onClose={() => setConflict(false)}
        >
          <p className="text-sm text-slate-600">
            Someone saved this design in another tab or browser after you opened
            it. To avoid overwriting their work, reload to get the latest
            version. Your unsaved changes here will be lost — export a PNG first
            if you want to keep them.
          </p>
          <div className="mt-4 flex justify-end gap-2">
            <button
              className={buttonClass("secondary")}
              onClick={() => setConflict(false)}
            >
              Keep editing
            </button>
            <button className={buttonClass()} onClick={onReload}>
              Reload latest
            </button>
          </div>
        </Modal>
      )}
    </div>
  );
}

function ExportMenu({
  busy,
  canSaveToAssets,
  maxSide,
  onExport,
  onSaveToAssets,
}: {
  busy: boolean;
  canSaveToAssets: boolean;
  maxSide: number;
  onExport: (format: "png" | "jpg", scale: number) => void;
  onSaveToAssets: () => void;
}) {
  const [open, setOpen] = useState(false);
  const [format, setFormat] = useState<"png" | "jpg">("png");
  const [scale, setScale] = useState(1);
  const canDouble = maxSide * 2 <= 8000;

  return (
    <div className="relative">
      <button
        className={buttonClass("secondary")}
        onClick={() => setOpen((o) => !o)}
        aria-expanded={open}
        disabled={busy}
      >
        {busy ? (
          <SpinnerIcon className="size-4 animate-spin" />
        ) : (
          <DownloadIcon className="size-4" />
        )}{" "}
        Export
      </button>
      {open && (
        <div className="absolute right-0 z-30 mt-1 w-64 space-y-3 rounded-lg border border-slate-200 bg-white p-3 shadow-lg">
          <div>
            <p className="text-xs font-medium text-slate-600">File type</p>
            <div className="mt-1 grid grid-cols-2 gap-1.5">
              {(
                [
                  ["png", "PNG", "Best quality"],
                  ["jpg", "JPG", "Smaller file"],
                ] as const
              ).map(([f, label, hint]) => (
                <button
                  key={f}
                  type="button"
                  onClick={() => setFormat(f)}
                  aria-pressed={format === f}
                  className={`rounded-md border px-2 py-1.5 text-left text-xs ${format === f ? "border-brand-500 bg-brand-50" : "border-slate-300"}`}
                >
                  <span className="block font-semibold">{label}</span>
                  <span className="text-slate-500">{hint}</span>
                </button>
              ))}
            </div>
          </div>
          <label className="block text-xs font-medium text-slate-600">
            Size
            <select
              className="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm"
              value={scale}
              onChange={(e) => setScale(Number(e.target.value))}
            >
              <option value={1}>Original (1×)</option>
              {canDouble && (
                <option value={2}>Double (2×) — sharper on phones</option>
              )}
            </select>
          </label>
          <button
            type="button"
            className={`${buttonClass()} w-full`}
            onClick={() => {
              setOpen(false);
              onExport(format, scale);
            }}
          >
            <DownloadIcon className="size-4" /> Download {format.toUpperCase()}
          </button>
          {canSaveToAssets && (
            <button
              type="button"
              className={`${buttonClass("secondary")} w-full`}
              onClick={() => {
                setOpen(false);
                onSaveToAssets();
              }}
            >
              Save PNG to My assets
            </button>
          )}
        </div>
      )}
    </div>
  );
}

/** Design Preview — असली export जैसा image + WhatsApp chat में कैसा दिखेगा */
function PreviewModal({
  doc,
  images,
  name,
  onClose,
}: {
  doc: DesignDocument;
  images: Parameters<typeof renderBlob>[1];
  name: string;
  onClose: () => void;
}) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [mode, setMode] = useState<"image" | "chat">("image");

  useEffect(() => {
    let created: string | null = null;
    let alive = true;
    renderBlob(doc, images, "image/png").then(
      (blob) => {
        if (!alive) return;
        created = URL.createObjectURL(blob);
        setUrl(created);
      },
      (e: unknown) => alive && setError(getErrorMessage(e)),
    );
    return () => {
      alive = false;
      if (created) URL.revokeObjectURL(created);
    };
  }, [doc, images]);

  return (
    <Modal title={`Preview — ${name}`} open onClose={onClose} wide>
      <div className="mb-3 flex gap-1.5" role="group" aria-label="Preview mode">
        {(
          [
            ["image", "Actual image"],
            ["chat", "In a WhatsApp chat"],
          ] as const
        ).map(([m, label]) => (
          <button
            key={m}
            type="button"
            onClick={() => setMode(m)}
            aria-pressed={mode === m}
            className={`rounded-md border px-3 py-1.5 text-xs font-medium ${mode === m ? "border-brand-500 bg-brand-50 text-brand-800" : "border-slate-300"}`}
          >
            {label}
          </button>
        ))}
      </div>
      {error && <p className="text-sm text-rose-700">{error}</p>}
      {!url && !error && <LoadingBlock label="Rendering preview…" />}
      {url && mode === "image" && (
        <div className="flex max-h-[70vh] justify-center overflow-auto rounded-lg bg-[repeating-conic-gradient(#f1f5f9_0_25%,#fff_0_50%)] bg-[length:20px_20px] p-4">
          <img
            src={url}
            alt={`Preview of ${name}`}
            className="max-h-[65vh] max-w-full object-contain shadow-md"
          />
        </div>
      )}
      {url && mode === "chat" && (
        <div className="mx-auto max-w-sm rounded-xl bg-[#efeae2] p-4">
          <div className="ml-auto w-fit max-w-[85%] rounded-lg rounded-tr-none bg-[#d9fdd3] p-1 shadow-sm">
            <img
              src={url}
              alt=""
              className="max-h-80 rounded-md object-contain"
            />
          </div>
          <p className="mt-3 text-center text-[11px] text-slate-500">
            Illustration only — WhatsApp may crop or compress images.
          </p>
        </div>
      )}
      <p className="mt-3 text-xs text-slate-500">
        {doc.width} × {doc.height}px. The downloaded file looks exactly like
        this preview.
      </p>
    </Modal>
  );
}
