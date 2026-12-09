import { useState } from "react";
import { TemplateThumb } from "@/components/assets/TemplateEditor";
import { UploadIcon } from "@/components/icons";
import { assetService } from "@/services/assetService";
import type {
  LibraryAsset,
  TemplateContent,
  TenantAsset,
} from "@/types/assets";
import type { DesignDocument, DesignElement } from "@/types/designs";
import {
  addElement,
  clampSize,
  elementLabel,
  fromTemplate,
  MAX_ELEMENTS,
  moveLayer,
  newImage,
  newShape,
  newText,
  removeElement,
  resizeDocument,
  SIZE_PRESETS,
  updateElement,
} from "./designModel";
import { ColorInput, Field } from "./PropertiesPanel";
import type { ToolTab } from "./designModel";

/** "Replace image" से आया target — अगली picked image उसी frame में जाती है */
export type ImageTarget =
  { kind: "element"; id: string } | { kind: "background" } | null;

const GRADIENTS: [string, string][] = [
  ["#065f46", "#10b981"],
  ["#0f172a", "#155e75"],
  ["#9a3412", "#f59e0b"],
  ["#4c1d95", "#db2777"],
  ["#1e3a8a", "#3b82f6"],
  ["#f8fafc", "#e2e8f0"],
];
const COLORS = [
  "#ffffff",
  "#f8fafc",
  "#fef3c7",
  "#dcfce7",
  "#e0f2fe",
  "#fce7f3",
  "#111827",
  "#065f46",
  "#1e3a8a",
  "#7c2d12",
];

export function ToolPanel({
  tab,
  doc,
  templates,
  images,
  imagesLoading,
  canUpload,
  selected,
  target,
  onTarget,
  commit,
  onSelect,
  onUpload,
  onNotice,
}: {
  tab: ToolTab;
  doc: DesignDocument;
  templates: LibraryAsset[];
  images: TenantAsset[];
  imagesLoading: boolean;
  canUpload: boolean;
  selected: DesignElement | null;
  target: ImageTarget;
  onTarget: (t: ImageTarget) => void;
  commit: (
    next: DesignDocument | ((d: DesignDocument) => DesignDocument),
    merge?: string,
  ) => void;
  onSelect: (id: string | null) => void;
  onUpload: (role: "photo" | "logo") => void;
  onNotice: (text: string) => void;
}) {
  const full = doc.elements.length >= MAX_ELEMENTS;

  function add(el: DesignElement) {
    if (full) {
      onNotice(`A design can have at most ${MAX_ELEMENTS} elements.`);
      return;
    }
    commit((d) => addElement(d, el));
    onSelect(el.id);
  }

  /** Image चुनी: target frame में, या नई image element (aspect ratio के साथ) */
  function pickImage(asset: TenantAsset, role: "photo" | "logo") {
    if (target?.kind === "background") {
      commit((d) => ({
        ...d,
        background: { ...d.background, image: asset.id },
      }));
      onTarget(null);
      return;
    }
    const current =
      target?.kind === "element"
        ? doc.elements.find((e) => e.id === target.id)
        : selected;
    if (current?.type === "image" && (target || current.role === role)) {
      commit((d) => updateElement(d, current.id, { asset: asset.id }));
      onSelect(current.id);
      onTarget(null);
      return;
    }
    const ratio =
      asset.width && asset.height ? asset.height / asset.width : 0.75;
    const w = role === "logo" ? doc.width * 0.22 : doc.width * 0.5;
    const h = w * ratio;
    const x = role === "logo" ? doc.width * 0.05 : (doc.width - w) / 2;
    const y = role === "logo" ? doc.height * 0.05 : (doc.height - h) / 2;
    add(
      newImage({
        x,
        y,
        w,
        h,
        asset: asset.id,
        role,
        fit: role === "logo" ? "contain" : "cover",
      }),
    );
  }

  if (tab === "templates") {
    return (
      <div className="space-y-3">
        <p className="text-xs text-slate-500">
          Click a template to replace the current design. You can press Undo to
          go back.
        </p>
        <div className="grid grid-cols-2 gap-2">
          {templates.map((t) => (
            <button
              key={t.id}
              type="button"
              className="overflow-hidden rounded-lg border border-slate-200 text-left hover:border-brand-400"
              onClick={() => {
                commit(fromTemplate(t.content as TemplateContent));
                onSelect(null);
                onNotice(
                  `Template “${t.title}” applied — press Undo to go back.`,
                );
              }}
            >
              <div className="flex aspect-square items-center justify-center bg-slate-100 p-1">
                <TemplateThumb template={t} />
              </div>
              <p className="truncate px-1.5 py-1 text-[11px] font-medium text-slate-700">
                {t.title}
              </p>
            </button>
          ))}
        </div>
      </div>
    );
  }

  if (tab === "text") {
    const w = doc.width * 0.8;
    const x = doc.width * 0.1;
    return (
      <div className="space-y-2">
        <p className="text-xs text-slate-500">
          Add text, then type in the panel on the right. Double-click text on
          the canvas to edit it.
        </p>
        <button
          type="button"
          className="w-full rounded-lg border border-slate-200 px-3 py-3 text-left text-xl font-bold hover:border-brand-400 hover:bg-brand-50"
          onClick={() =>
            add(
              newText({
                text: "Add a heading",
                x,
                y: doc.height * 0.1,
                w,
                size: Math.round(doc.width / 12),
                weight: 700,
                align: "center",
              }),
            )
          }
        >
          Add a heading
        </button>
        <button
          type="button"
          className="w-full rounded-lg border border-slate-200 px-3 py-2.5 text-left text-base font-semibold hover:border-brand-400 hover:bg-brand-50"
          onClick={() =>
            add(
              newText({
                text: "Add a subheading",
                x,
                y: doc.height * 0.3,
                w,
                size: Math.round(doc.width / 22),
                weight: 600,
                align: "center",
              }),
            )
          }
        >
          Add a subheading
        </button>
        <button
          type="button"
          className="w-full rounded-lg border border-slate-200 px-3 py-2 text-left text-sm hover:border-brand-400 hover:bg-brand-50"
          onClick={() =>
            add(
              newText({
                text: "Add a little body text",
                x,
                y: doc.height * 0.45,
                w,
                size: Math.round(doc.width / 34),
                weight: 400,
                align: "center",
                color: "#374151",
              }),
            )
          }
        >
          Add body text
        </button>
      </div>
    );
  }

  if (tab === "images" || tab === "logo") {
    const role = tab === "logo" ? "logo" : "photo";
    const usable = images.filter((a) => a.has_file && a.status === "approved");
    return (
      <div className="space-y-3">
        {target && (
          <div className="flex items-center justify-between rounded-md bg-amber-50 px-2 py-1.5 text-xs text-amber-900">
            <span>
              {target.kind === "background"
                ? "Pick a background image"
                : "Pick a picture to put in the selected frame"}
            </span>
            <button
              type="button"
              className="font-medium underline"
              onClick={() => onTarget(null)}
            >
              Cancel
            </button>
          </div>
        )}
        {tab === "logo" ? (
          <p className="text-xs text-slate-500">
            Upload your business logo (a PNG with a transparent background works
            best), then click it to add it to the design.
          </p>
        ) : (
          <p className="text-xs text-slate-500">
            Your workspace’s approved images. Save free stock photos from the
            Asset library, or upload your own.
          </p>
        )}
        {canUpload && (
          <button
            type="button"
            className="flex w-full items-center justify-center gap-1.5 rounded-lg border border-dashed border-brand-400 px-3 py-2.5 text-sm font-medium text-brand-700 hover:bg-brand-50"
            onClick={() => onUpload(role)}
          >
            <UploadIcon className="size-4" />{" "}
            {tab === "logo" ? "Upload logo" : "Upload image"}
          </button>
        )}
        {tab === "logo" && !target && (
          <button
            type="button"
            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs hover:bg-slate-50"
            onClick={() =>
              add(
                newImage({
                  x: doc.width * 0.05,
                  y: doc.height * 0.05,
                  w: doc.width * 0.22,
                  h: doc.width * 0.11,
                  role: "logo",
                  fit: "contain",
                }),
              )
            }
          >
            Add an empty logo frame
          </button>
        )}
        {imagesLoading && usable.length === 0 && (
          <p className="text-xs text-slate-500">Loading images…</p>
        )}
        {!imagesLoading && usable.length === 0 && (
          <p className="rounded-md bg-slate-50 p-2 text-xs text-slate-600">
            No approved images yet. Uploads appear here after someone with
            “Approve assets” permission approves them.
          </p>
        )}
        <div className="grid grid-cols-2 gap-2">
          {usable.map((a) => (
            <button
              key={a.id}
              type="button"
              className="group overflow-hidden rounded-lg border border-slate-200 bg-slate-50 text-left hover:border-brand-400"
              onClick={() => pickImage(a, role)}
              title={`${a.title} — ${a.license_name}`}
            >
              <div className="flex aspect-square items-center justify-center bg-[repeating-conic-gradient(#f1f5f9_0_25%,#fff_0_50%)] bg-[length:16px_16px]">
                <img
                  src={assetService.fileUrl(a)}
                  alt=""
                  className="max-h-full max-w-full object-contain"
                  loading="lazy"
                />
              </div>
              <p className="truncate px-1.5 pt-1 text-[11px] font-medium text-slate-700">
                {a.title}
              </p>
              <p className="truncate px-1.5 pb-1 text-[10px] text-slate-500">
                {a.attribution_text ?? a.license_name}
              </p>
            </button>
          ))}
        </div>
      </div>
    );
  }

  if (tab === "shapes") {
    const s = Math.min(doc.width, doc.height) * 0.3;
    const at = { x: (doc.width - s) / 2, y: (doc.height - s) / 2 };
    return (
      <div className="grid grid-cols-2 gap-2">
        {(
          [
            ["Square", () => newShape("rect", { ...at, w: s, h: s })],
            [
              "Rounded box",
              () =>
                newShape("rect", {
                  ...at,
                  w: s * 1.6,
                  h: s * 0.45,
                  radius: s * 0.22,
                  color: "#16a34a",
                }),
            ],
            [
              "Circle",
              () =>
                newShape("ellipse", { ...at, w: s, h: s, color: "#f59e0b" }),
            ],
            [
              "Line",
              () =>
                newShape("rect", {
                  x: doc.width * 0.1,
                  y: doc.height / 2,
                  w: doc.width * 0.8,
                  h: Math.max(2, doc.height * 0.006),
                  color: "#111827",
                }),
            ],
          ] as const
        ).map(([label, make]) => (
          <button
            key={label}
            type="button"
            className="rounded-lg border border-slate-200 px-2 py-3 text-xs font-medium hover:border-brand-400 hover:bg-brand-50"
            onClick={() => add(make())}
          >
            <span
              className="mx-auto mb-1.5 block bg-brand-500"
              style={
                label === "Circle"
                  ? { width: 28, height: 28, borderRadius: 999 }
                  : label === "Line"
                    ? { width: 36, height: 3 }
                    : label === "Rounded box"
                      ? { width: 40, height: 16, borderRadius: 8 }
                      : { width: 28, height: 28 }
              }
            />
            {label}
          </button>
        ))}
      </div>
    );
  }

  if (tab === "background") {
    const bg = doc.background;
    return (
      <div className="space-y-4">
        <Field label="Solid colour">
          <ColorInput
            label="Background colour"
            value={bg.type === "color" ? bg.color : (bg.from ?? bg.color)}
            onChange={(color) =>
              commit(
                (d) => ({
                  ...d,
                  background: {
                    ...d.background,
                    type: "color",
                    color,
                    from: null,
                    to: null,
                  },
                }),
                "bg-color",
              )
            }
          />
          <div className="mt-2 flex flex-wrap gap-1.5">
            {COLORS.map((c) => (
              <button
                key={c}
                type="button"
                className="size-7 rounded-md border border-slate-300"
                style={{ background: c }}
                aria-label={`Background ${c}`}
                onClick={() =>
                  commit((d) => ({
                    ...d,
                    background: {
                      ...d.background,
                      type: "color",
                      color: c,
                      from: null,
                      to: null,
                    },
                  }))
                }
              />
            ))}
          </div>
        </Field>
        <Field label="Gradient">
          <div className="grid grid-cols-3 gap-1.5">
            {GRADIENTS.map(([from, to]) => (
              <button
                key={from + to}
                type="button"
                className="h-10 rounded-md border border-slate-300"
                style={{
                  background: `linear-gradient(135deg, ${from}, ${to})`,
                }}
                aria-label={`Gradient ${from} to ${to}`}
                onClick={() =>
                  commit((d) => ({
                    ...d,
                    background: {
                      ...d.background,
                      type: "gradient",
                      color: from,
                      from,
                      to,
                    },
                  }))
                }
              />
            ))}
          </div>
          {bg.type === "gradient" && bg.from && bg.to && (
            <div className="mt-2 space-y-1.5">
              <ColorInput
                label="Gradient start"
                value={bg.from}
                onChange={(from) =>
                  commit(
                    (d) => ({
                      ...d,
                      background: { ...d.background, from, color: from },
                    }),
                    "bg-from",
                  )
                }
              />
              <ColorInput
                label="Gradient end"
                value={bg.to}
                onChange={(to) =>
                  commit(
                    (d) => ({ ...d, background: { ...d.background, to } }),
                    "bg-to",
                  )
                }
              />
            </div>
          )}
        </Field>
        <Field label="Background picture">
          <div className="flex gap-2">
            <button
              type="button"
              className="flex-1 rounded-md border border-slate-300 px-2 py-1.5 text-xs hover:bg-slate-50"
              onClick={() => onTarget({ kind: "background" })}
            >
              {bg.image ? "Change picture" : "Choose picture"}
            </button>
            {bg.image && (
              <button
                type="button"
                className="rounded-md border border-slate-300 px-2 py-1.5 text-xs hover:bg-slate-50"
                onClick={() =>
                  commit((d) => ({
                    ...d,
                    background: { ...d.background, image: null },
                  }))
                }
              >
                Remove
              </button>
            )}
          </div>
        </Field>
      </div>
    );
  }

  if (tab === "resize")
    return (
      <ResizeTab key={`${doc.width}x${doc.height}`} doc={doc} commit={commit} />
    );

  // layers — ऊपर वाला पहले
  const list = [...doc.elements].reverse();
  return (
    <div className="space-y-1">
      {list.length === 0 && (
        <p className="text-xs text-slate-500">The design is empty.</p>
      )}
      {list.map((el) => (
        <div
          key={el.id}
          className={`flex items-center gap-1 rounded-md border px-2 py-1.5 text-xs ${selected?.id === el.id ? "border-brand-500 bg-brand-50" : "border-slate-200"}`}
        >
          <button
            type="button"
            className="min-w-0 flex-1 truncate text-left"
            onClick={() => onSelect(el.id)}
            title={elementLabel(el)}
          >
            <span className="mr-1 text-slate-400">
              {el.type === "text" ? "T" : el.type === "image" ? "▣" : "■"}
            </span>
            {elementLabel(el)}
          </button>
          <button
            type="button"
            className="rounded px-1 hover:bg-slate-200"
            aria-label="Move forward"
            onClick={() => commit((d) => moveLayer(d, el.id, "up"))}
          >
            ↑
          </button>
          <button
            type="button"
            className="rounded px-1 hover:bg-slate-200"
            aria-label="Move backward"
            onClick={() => commit((d) => moveLayer(d, el.id, "down"))}
          >
            ↓
          </button>
          <button
            type="button"
            className="rounded px-1 text-rose-600 hover:bg-rose-100"
            aria-label={`Delete ${elementLabel(el)}`}
            onClick={() => {
              commit((d) => removeElement(d, el.id));
              if (selected?.id === el.id) onSelect(null);
            }}
          >
            ✕
          </button>
        </div>
      ))}
    </div>
  );
}

function ResizeTab({
  doc,
  commit,
}: {
  doc: DesignDocument;
  commit: (next: DesignDocument) => void;
}) {
  const [scale, setScale] = useState(true);
  const [w, setW] = useState(doc.width);
  const [h, setH] = useState(doc.height);

  function apply(width: number, height: number) {
    const W = clampSize(width);
    const H = clampSize(height);
    setW(W);
    setH(H);
    if (W !== doc.width || H !== doc.height)
      commit(resizeDocument(doc, W, H, scale));
  }

  return (
    <div className="space-y-3">
      <p className="text-xs text-slate-500">
        Current size:{" "}
        <strong>
          {doc.width} × {doc.height}px
        </strong>
      </p>
      <label className="flex items-start gap-2 text-xs text-slate-700">
        <input
          type="checkbox"
          className="mt-0.5 accent-brand-600"
          checked={scale}
          onChange={(e) => setScale(e.target.checked)}
        />
        <span>
          Scale the content to fit the new size (otherwise only the canvas
          changes)
        </span>
      </label>
      <div className="space-y-1.5">
        {SIZE_PRESETS.map((p) => (
          <button
            key={p.key}
            type="button"
            className={`flex w-full items-center justify-between rounded-md border px-2.5 py-2 text-left text-xs hover:border-brand-400 ${p.width === doc.width && p.height === doc.height ? "border-brand-500 bg-brand-50" : "border-slate-200"}`}
            onClick={() => apply(p.width, p.height)}
          >
            <span className="font-medium text-slate-800">{p.label}</span>
            <span className="text-slate-500">
              {p.width}×{p.height}
            </span>
          </button>
        ))}
      </div>
      <form
        className="grid grid-cols-2 gap-2"
        onSubmit={(e) => {
          e.preventDefault();
          apply(w, h);
        }}
      >
        <Field label="Width (px)">
          <input
            type="number"
            min={100}
            max={4000}
            className={`w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm`}
            value={w}
            onChange={(e) => setW(Number(e.target.value))}
          />
        </Field>
        <Field label="Height (px)">
          <input
            type="number"
            min={100}
            max={4000}
            className={`w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm`}
            value={h}
            onChange={(e) => setH(Number(e.target.value))}
          />
        </Field>
        <button
          type="submit"
          className="col-span-2 rounded-md bg-brand-600 px-3 py-2 text-xs font-medium text-white hover:bg-brand-700"
        >
          Apply custom size
        </button>
      </form>
      <p className="text-[11px] text-slate-500">
        Sizes from 100 to 4000 pixels. Resizing can be undone.
      </p>
    </div>
  );
}
