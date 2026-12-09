import {
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  type PointerEvent as ReactPointerEvent,
} from "react";
import type { DesignDocument, DesignElement } from "@/types/designs";
import { updateElement } from "./designModel";
import {
  drawDesign,
  measureBounds,
  type Bounds,
  type ImageMap,
} from "./designRenderer";

type Handle = "n" | "s" | "e" | "w" | "ne" | "nw" | "se" | "sw";

type Drag = {
  mode: "move" | "resize";
  handle?: Handle;
  id: string;
  startX: number;
  startY: number;
  orig: DesignElement;
  box: Bounds;
  moved: boolean;
  shift: boolean;
};

const HANDLES: Handle[] = ["nw", "n", "ne", "e", "se", "s", "sw", "w"];
const TEXT_HANDLES: Handle[] = ["nw", "ne", "e", "se", "sw", "w"];
const CURSOR: Record<Handle, string> = {
  n: "ns-resize",
  s: "ns-resize",
  e: "ew-resize",
  w: "ew-resize",
  ne: "nesw-resize",
  sw: "nesw-resize",
  nw: "nwse-resize",
  se: "nwse-resize",
};

function handlePos(h: Handle, b: Bounds): { left: number; top: number } {
  const x = h.includes("w") ? 0 : h.includes("e") ? b.w : b.w / 2;
  const y = h.includes("n") ? 0 : h.includes("s") ? b.h : b.h / 2;
  return { left: x, top: y };
}

/**
 * Canvas + interaction overlay।
 * Drag के दौरान onPreview (history में नहीं), छोड़ने पर onCommit (एक undo step)।
 */
export function EditorStage({
  doc,
  images,
  fontsVersion,
  selectedId,
  readOnly,
  zoom,
  onSelect,
  onPreview,
  onCommit,
  onEditText,
}: {
  doc: DesignDocument;
  images: ImageMap;
  fontsVersion: number;
  selectedId: string | null;
  readOnly: boolean;
  zoom: number;
  onSelect: (id: string | null) => void;
  onPreview: (doc: DesignDocument | null) => void;
  onCommit: (doc: DesignDocument) => void;
  onEditText: (id: string) => void;
}) {
  const wrapRef = useRef<HTMLDivElement>(null);
  const canvasRef = useRef<HTMLCanvasElement>(null);
  const drag = useRef<Drag | null>(null);
  const latest = useRef<DesignDocument>(doc);
  const pending = useRef<DesignDocument | null>(null);
  const [fit, setFit] = useState(0.5);
  const [guides, setGuides] = useState<{ v: boolean; h: boolean }>({
    v: false,
    h: false,
  });

  useLayoutEffect(() => {
    latest.current = doc;
  });

  // Container के हिसाब से "fit" scale
  useLayoutEffect(() => {
    const el = wrapRef.current;
    if (!el) return;
    const measure = () => {
      const pad = 48;
      const s = Math.min(
        (el.clientWidth - pad) / doc.width,
        (el.clientHeight - pad) / doc.height,
      );
      setFit(Math.max(0.05, Math.min(1, s)));
    };
    measure();
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [doc.width, doc.height]);

  const view = fit * zoom;
  const renderScale = Math.min(2, view * (window.devicePixelRatio || 1));

  useEffect(() => {
    if (canvasRef.current)
      drawDesign(
        canvasRef.current,
        doc,
        images,
        { placeholders: true },
        renderScale,
      );
  }, [doc, images, renderScale, fontsVersion]);

  // fontsVersion बदलने पर text की bounds दोबारा नापो
  const bounds = useMemo(() => {
    void fontsVersion;
    return measureBounds(doc);
  }, [doc, fontsVersion]);

  function start(
    e: ReactPointerEvent,
    el: DesignElement,
    mode: Drag["mode"],
    handle?: Handle,
  ) {
    e.stopPropagation();
    if (e.button !== 0) return;
    onSelect(el.id);
    if (readOnly) return;
    (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
    drag.current = {
      mode,
      handle,
      id: el.id,
      startX: e.clientX,
      startY: e.clientY,
      orig: el,
      box: bounds[el.id],
      moved: false,
      shift: e.shiftKey,
    };
  }

  function move(e: ReactPointerEvent) {
    const d = drag.current;
    if (!d) return;
    const dx = (e.clientX - d.startX) / view;
    const dy = (e.clientY - d.startY) / view;
    if (!d.moved && Math.hypot(dx * view, dy * view) < 3) return;
    d.moved = true;
    const doc0 = latest.current;
    const r = (v: number) => Math.round(v * 100) / 100;

    if (d.mode === "move") {
      let x = d.orig.x + dx;
      let y = d.orig.y + dy;
      // Canvas के बीच में snap
      const snap = 8 / view;
      const cx = x + d.box.w / 2;
      const cy = y + d.box.h / 2;
      const v = Math.abs(cx - doc0.width / 2) < snap;
      const h = Math.abs(cy - doc0.height / 2) < snap;
      if (v) x = doc0.width / 2 - d.box.w / 2;
      if (h) y = doc0.height / 2 - d.box.h / 2;
      setGuides((g) => (g.v === v && g.h === h ? g : { v, h }));
      emit(updateElement(doc0, d.id, { x: r(x), y: r(y) }));
      return;
    }

    const hd = d.handle as Handle;
    const b = d.box;
    let x = b.x;
    let y = b.y;
    let w = b.w;
    let hgt = b.h;
    if (hd.includes("e")) w = b.w + dx;
    if (hd.includes("w")) {
      w = b.w - dx;
      x = b.x + dx;
    }
    if (hd.includes("s")) hgt = b.h + dy;
    if (hd.includes("n")) {
      hgt = b.h - dy;
      y = b.y + dy;
    }
    const corner = hd.length === 2;
    const keepRatio =
      corner &&
      (d.orig.type === "text" ||
        d.orig.type === "image" ||
        e.shiftKey ||
        d.shift);
    if (keepRatio) {
      const s = Math.max(w / b.w, hgt / b.h);
      w = b.w * s;
      hgt = b.h * s;
      if (hd.includes("w")) x = b.x + b.w - w;
      if (hd.includes("n")) y = b.y + b.h - hgt;
    }
    const min = 10;
    if (w < min) {
      if (hd.includes("w")) x -= min - w;
      w = min;
    }
    if (hgt < min) {
      if (hd.includes("n")) y -= min - hgt;
      hgt = min;
    }

    let patch: Partial<DesignElement>;
    if (d.orig.type === "text") {
      // Corner = text बड़ा/छोटा, side = सिर्फ़ चौड़ाई
      patch = corner
        ? {
            x: r(x),
            y: r(y),
            w: r(w),
            size: r(Math.max(6, Math.min(600, d.orig.size * (w / b.w)))),
          }
        : { x: r(x), w: r(w) };
    } else {
      patch = { x: r(x), y: r(y), w: r(w), h: r(hgt) };
    }
    emit(updateElement(doc0, d.id, patch));
  }

  function emit(next: DesignDocument) {
    pending.current = next;
    onPreview(next);
  }

  function end(commit: boolean) {
    const d = drag.current;
    const final = pending.current;
    drag.current = null;
    pending.current = null;
    setGuides({ v: false, h: false });
    if (!d?.moved) return;
    onPreview(null);
    if (commit && final) onCommit(final);
  }

  const selected = selectedId
    ? doc.elements.find((e) => e.id === selectedId)
    : undefined;
  const sb = selected ? bounds[selected.id] : undefined;

  return (
    <div
      ref={wrapRef}
      className="relative flex h-full w-full items-center justify-center overflow-auto bg-slate-200/70"
      onPointerDown={() => onSelect(null)}
    >
      <div
        className="relative shrink-0 shadow-lg"
        style={{
          width: doc.width * view,
          height: doc.height * view,
          margin: 24,
        }}
        onPointerDown={(e) => {
          e.stopPropagation();
          onSelect(null);
        }}
      >
        <canvas
          ref={canvasRef}
          style={{
            width: doc.width * view,
            height: doc.height * view,
            display: "block",
          }}
          aria-label="Design canvas"
          role="img"
        />

        {/* हर element का क्लिक-क्षेत्र (ऊपर वाला element आख़िर में = सबसे ऊपर) */}
        {doc.elements.map((el) => {
          const b = bounds[el.id];
          if (!b) return null;
          return (
            <div
              key={el.id}
              className={`absolute ${readOnly ? "cursor-pointer" : "cursor-move"} ${el.id === selectedId ? "" : "hover:outline hover:outline-1 hover:outline-brand-400"}`}
              style={{
                left: b.x * view,
                top: b.y * view,
                width: Math.max(4, b.w * view),
                height: Math.max(4, b.h * view),
                touchAction: "none",
              }}
              onPointerDown={(e) => start(e, el, "move")}
              onPointerMove={move}
              onPointerUp={() => end(true)}
              onPointerCancel={() => end(false)}
              onDoubleClick={() =>
                el.type === "text" && !readOnly && onEditText(el.id)
              }
            />
          );
        })}

        {guides.v && (
          <div className="pointer-events-none absolute inset-y-0 left-1/2 w-px bg-fuchsia-500" />
        )}
        {guides.h && (
          <div className="pointer-events-none absolute inset-x-0 top-1/2 h-px bg-fuchsia-500" />
        )}

        {selected && sb && (
          <div
            className="pointer-events-none absolute outline outline-2 outline-brand-500"
            style={{
              left: sb.x * view,
              top: sb.y * view,
              width: sb.w * view,
              height: sb.h * view,
            }}
          >
            {!readOnly &&
              (selected.type === "text" ? TEXT_HANDLES : HANDLES).map((h) => {
                const p = handlePos(h, {
                  ...sb,
                  w: sb.w * view,
                  h: sb.h * view,
                });
                return (
                  <div
                    key={h}
                    className="pointer-events-auto absolute size-3 -translate-x-1/2 -translate-y-1/2 rounded-sm border-2 border-brand-500 bg-white"
                    style={{ ...p, cursor: CURSOR[h], touchAction: "none" }}
                    onPointerDown={(e) => start(e, selected, "resize", h)}
                    onPointerMove={move}
                    onPointerUp={() => end(true)}
                    onPointerCancel={() => end(false)}
                    aria-hidden
                  />
                );
              })}
          </div>
        )}
      </div>
    </div>
  );
}
