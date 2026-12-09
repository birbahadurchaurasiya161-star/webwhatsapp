import { ensureFonts } from "@/components/assets/templateCanvas";
import type {
  DesignDocument,
  ImageElement,
  TextElement,
} from "@/types/designs";

export type Bounds = { x: number; y: number; w: number; h: number };

/** asset id → loaded image (workspace file, blob से — canvas export clean रहता है) */
export type ImageMap = Map<string, HTMLImageElement>;

type DrawOptions = {
  /** Editor में खाली image slots / missing images दिखाओ; export में नहीं */
  placeholders?: boolean;
};

export function fontString(
  el: Pick<TextElement, "italic" | "weight" | "size" | "font">,
  size = el.size,
): string {
  return `${el.italic ? "italic " : ""}${el.weight} ${size}px "${el.font}", sans-serif`;
}

/** Text को चौड़ाई के हिसाब से lines में बाँटो (Enter से नई line भी) */
export function wrapText(
  ctx: CanvasRenderingContext2D,
  el: TextElement,
): string[] {
  ctx.font = fontString(el);
  const lines: string[] = [];
  for (const paragraph of el.text.split("\n")) {
    let line = "";
    for (const word of paragraph.split(/ +/)) {
      const next = line ? `${line} ${word}` : word;
      if (line && ctx.measureText(next).width > el.w) {
        lines.push(line);
        line = word;
      } else {
        line = next;
      }
    }
    lines.push(line);
  }
  return lines;
}

export function textHeight(lines: number, el: TextElement): number {
  return Math.max(el.size, lines * el.size * el.line_height);
}

/** Fonts (Google Fonts, OFL) load होने तक रुको */
export async function loadFonts(
  doc: DesignDocument,
  weightsByFamily: Record<string, number[]> = {},
): Promise<void> {
  const texts = doc.elements.filter((e): e is TextElement => e.type === "text");
  const families = [...new Set(texts.map((t) => t.font))];
  ensureFonts(
    families.map((family) => ({ family, weights: weightsByFamily[family] })),
  );
  // पहले Google Fonts की CSS load हो (वरना font-face अभी पता ही नहीं, और load() तुरंत खाली लौटता है)
  const links = [
    ...document.querySelectorAll<HTMLLinkElement>(
      'link[href^="https://fonts.googleapis.com/"]',
    ),
  ];
  await Promise.all(
    links
      .filter((l) => !l.sheet)
      .map(
        (l) =>
          new Promise<void>((resolve) => {
            l.addEventListener("load", () => resolve(), { once: true });
            l.addEventListener("error", () => resolve(), { once: true });
            setTimeout(resolve, 5000);
          }),
      ),
  );
  await Promise.all(
    texts.map((t) => document.fonts.load(fontString(t, 32)).catch(() => [])),
  );
}

function shapePath(
  ctx: CanvasRenderingContext2D,
  type: "rect" | "ellipse",
  b: Bounds,
  radius: number,
) {
  ctx.beginPath();
  if (type === "ellipse") {
    ctx.ellipse(
      b.x + b.w / 2,
      b.y + b.h / 2,
      Math.abs(b.w / 2),
      Math.abs(b.h / 2),
      0,
      0,
      Math.PI * 2,
    );
  } else {
    ctx.roundRect(
      b.x,
      b.y,
      b.w,
      b.h,
      Math.max(0, Math.min(radius, b.w / 2, b.h / 2)),
    );
  }
}

function drawImageFit(
  ctx: CanvasRenderingContext2D,
  img: HTMLImageElement,
  b: Bounds,
  fit: "cover" | "contain",
) {
  const s =
    fit === "cover"
      ? Math.max(b.w / img.naturalWidth, b.h / img.naturalHeight)
      : Math.min(b.w / img.naturalWidth, b.h / img.naturalHeight);
  const w = img.naturalWidth * s;
  const h = img.naturalHeight * s;
  ctx.drawImage(img, b.x + (b.w - w) / 2, b.y + (b.h - h) / 2, w, h);
}

function placeholder(
  ctx: CanvasRenderingContext2D,
  el: ImageElement,
  label: string,
) {
  const b = { x: el.x, y: el.y, w: el.w, h: el.h };
  ctx.save();
  shapePath(ctx, "rect", b, el.radius);
  ctx.clip();
  ctx.fillStyle = "#e2e8f0";
  ctx.fillRect(b.x, b.y, b.w, b.h);
  ctx.strokeStyle = "#94a3b8";
  ctx.lineWidth = Math.max(2, Math.min(b.w, b.h) / 120);
  ctx.setLineDash([ctx.lineWidth * 4, ctx.lineWidth * 3]);
  ctx.strokeRect(
    b.x + ctx.lineWidth,
    b.y + ctx.lineWidth,
    b.w - ctx.lineWidth * 2,
    b.h - ctx.lineWidth * 2,
  );
  ctx.fillStyle = "#475569";
  ctx.font = `600 ${Math.max(12, Math.round(Math.min(b.w, b.h) / 12))}px sans-serif`;
  ctx.textAlign = "center";
  ctx.textBaseline = "middle";
  ctx.fillText(label, b.x + b.w / 2, b.y + b.h / 2, b.w * 0.9);
  ctx.restore();
}

/**
 * पूरा design canvas पर (canvas size = design size × scale)।
 * Returns: हर element की असली bounds (text की height wrap के बाद) — editor के selection boxes के लिए।
 */
export function drawDesign(
  canvas: HTMLCanvasElement,
  doc: DesignDocument,
  images: ImageMap,
  { placeholders = false }: DrawOptions = {},
  scale = 1,
): Record<string, Bounds> {
  canvas.width = Math.round(doc.width * scale);
  canvas.height = Math.round(doc.height * scale);
  const ctx = canvas.getContext("2d");
  const bounds: Record<string, Bounds> = {};
  if (!ctx) return bounds;
  ctx.setTransform(scale, 0, 0, scale, 0, 0);

  const bg = doc.background;
  if (bg.type === "gradient" && bg.from && bg.to) {
    const g = ctx.createLinearGradient(0, 0, doc.width, doc.height);
    g.addColorStop(0, bg.from);
    g.addColorStop(1, bg.to);
    ctx.fillStyle = g;
  } else {
    ctx.fillStyle = bg.color;
  }
  ctx.fillRect(0, 0, doc.width, doc.height);
  const bgImage = bg.image ? images.get(bg.image) : null;
  if (bgImage)
    drawImageFit(
      ctx,
      bgImage,
      { x: 0, y: 0, w: doc.width, h: doc.height },
      "cover",
    );

  for (const el of doc.elements) {
    ctx.save();
    ctx.globalAlpha = el.opacity ?? 1;
    if (el.type === "text") {
      const lines = wrapText(ctx, el);
      const lh = el.size * el.line_height;
      ctx.font = fontString(el);
      ctx.fillStyle = el.color;
      ctx.textAlign = el.align;
      ctx.textBaseline = "top";
      const x =
        el.align === "center"
          ? el.x + el.w / 2
          : el.align === "right"
            ? el.x + el.w
            : el.x;
      // line-height का अतिरिक्त हिस्सा ऊपर-नीचे बराबर
      const pad = (lh - el.size) / 2;
      lines.forEach((line, i) => ctx.fillText(line, x, el.y + pad + i * lh));
      bounds[el.id] = {
        x: el.x,
        y: el.y,
        w: el.w,
        h: textHeight(lines.length, el),
      };
    } else if (el.type === "image") {
      const b = { x: el.x, y: el.y, w: el.w, h: el.h };
      const img = el.asset ? images.get(el.asset) : undefined;
      if (img) {
        shapePath(ctx, "rect", b, el.radius);
        ctx.clip();
        drawImageFit(ctx, img, b, el.fit);
      } else if (placeholders) {
        placeholder(
          ctx,
          el,
          el.asset
            ? "Image unavailable"
            : el.role === "logo"
              ? "Add your logo"
              : "Add an image",
        );
      }
      bounds[el.id] = b;
    } else {
      const b = { x: el.x, y: el.y, w: el.w, h: el.h };
      ctx.fillStyle = el.color;
      shapePath(ctx, el.type, b, el.radius);
      ctx.fill();
      bounds[el.id] = b;
    }
    ctx.restore();
  }
  return bounds;
}

/** Export / thumbnail: नया canvas पर render → Blob */
export function renderBlob(
  doc: DesignDocument,
  images: ImageMap,
  type: "image/png" | "image/jpeg",
  { scale = 1, quality = 0.92 }: { scale?: number; quality?: number } = {},
): Promise<Blob> {
  const canvas = document.createElement("canvas");
  drawDesign(canvas, doc, images, { placeholders: false }, scale);
  return new Promise((resolve, reject) =>
    canvas.toBlob(
      (b) =>
        b ? resolve(b) : reject(new Error("Could not create the image.")),
      type,
      quality,
    ),
  );
}

let measureCanvas: HTMLCanvasElement | null = null;

/** Editor overlay के लिए हर element की bounds (text height = wrapped lines) — बिना draw किए */
export function measureBounds(doc: DesignDocument): Record<string, Bounds> {
  measureCanvas ??= document.createElement("canvas");
  const ctx = measureCanvas.getContext("2d");
  const out: Record<string, Bounds> = {};
  for (const el of doc.elements) {
    if (el.type === "text") {
      const lines = ctx ? wrapText(ctx, el).length : 1;
      out[el.id] = { x: el.x, y: el.y, w: el.w, h: textHeight(lines, el) };
    } else {
      out[el.id] = { x: el.x, y: el.y, w: el.w, h: el.h };
    }
  }
  return out;
}
