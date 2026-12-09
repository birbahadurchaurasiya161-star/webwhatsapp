import type { TemplateContent, TextLayer } from "@/types/assets";

const loadedFamilies = new Set<string>();

/**
 * Google Fonts CSS API से fonts (OFL) — सिर्फ़ जो चाहिए। Browser Google से CSS / font files लेता है।
 */
export function ensureFonts(
  fonts: { family: string; weights?: number[] }[],
): void {
  const missing = fonts.filter((f) => !loadedFamilies.has(f.family));
  if (missing.length === 0) return;
  const families = missing
    .map(
      (f) =>
        `family=${encodeURIComponent(f.family).replace(/%20/g, "+")}:wght@${(f.weights ?? [400, 600, 700]).join(";")}`,
    )
    .join("&");
  const link = document.createElement("link");
  link.rel = "stylesheet";
  link.href = `https://fonts.googleapis.com/css2?${families}&display=swap`;
  document.head.appendChild(link);
  missing.forEach((f) => loadedFamilies.add(f.family));
}

/** Template के text layers के fonts load होने तक रुको (वरना canvas fallback font से बनता है) */
export async function waitForFonts(content: TemplateContent): Promise<void> {
  const texts = content.layers.filter((l): l is TextLayer => l.type === "text");
  ensureFonts(
    [...new Set(texts.map((t) => t.font))].map((family) => ({ family })),
  );
  await Promise.all(
    texts.map((t) =>
      document.fonts
        .load(`${t.weight} ${t.size}px "${t.font}"`)
        .catch(() => []),
    ),
  );
}

function roundedRect(
  ctx: CanvasRenderingContext2D,
  x: number,
  y: number,
  w: number,
  h: number,
  r: number,
) {
  const radius = Math.max(0, Math.min(r, w / 2, h / 2));
  ctx.beginPath();
  ctx.roundRect(x, y, w, h, radius);
}

/** शब्दों को चौड़ाई में लपेटो; ज़्यादा lines हों तो font छोटा करो (60% तक) */
function layoutText(
  ctx: CanvasRenderingContext2D,
  layer: TextLayer,
  text: string,
) {
  for (let size = layer.size; size >= layer.size * 0.6; size -= 2) {
    ctx.font = `${layer.weight} ${size}px "${layer.font}", sans-serif`;
    const lines: string[] = [];
    for (const paragraph of text.split("\n")) {
      let line = "";
      for (const word of paragraph.split(/\s+/).filter(Boolean)) {
        const next = line ? `${line} ${word}` : word;
        if (ctx.measureText(next).width > layer.w && line) {
          lines.push(line);
          line = word;
        } else {
          line = next;
        }
      }
      lines.push(line);
    }
    if (lines.length <= layer.lines || size - 2 < layer.size * 0.6) {
      return { size, lines: lines.slice(0, layer.lines) };
    }
  }
  return { size: layer.size, lines: [text] };
}

/**
 * Template layout को canvas पर बनाओ।
 * texts: layer key → user का text; photo: workspace का approved image (blob से — canvas taint नहीं होता)।
 */
export function drawTemplate(
  canvas: HTMLCanvasElement,
  content: TemplateContent,
  texts: Record<string, string>,
  photo: HTMLImageElement | null,
): void {
  canvas.width = content.width;
  canvas.height = content.height;
  const ctx = canvas.getContext("2d");
  if (!ctx) return;

  const bg = content.background;
  if (bg.type === "gradient") {
    const g = ctx.createLinearGradient(0, 0, content.width, content.height);
    g.addColorStop(0, bg.from);
    g.addColorStop(1, bg.to);
    ctx.fillStyle = g;
  } else {
    ctx.fillStyle = bg.color;
  }
  ctx.fillRect(0, 0, content.width, content.height);

  // पहले shapes (पीछे वाले), फिर photo, फिर text — photo के ऊपर text पढ़ा जा सके
  const shapes = content.layers.filter((l) => l.type !== "text");
  const textLayers = content.layers.filter(
    (l): l is TextLayer => l.type === "text",
  );

  for (const layer of shapes) {
    ctx.globalAlpha = layer.opacity ?? 1;
    ctx.fillStyle = layer.color;
    if (layer.type === "rect") {
      roundedRect(ctx, layer.x, layer.y, layer.w, layer.h, layer.radius ?? 0);
      ctx.fill();
    } else if (layer.type === "circle") {
      ctx.beginPath();
      ctx.arc(layer.cx, layer.cy, layer.r, 0, Math.PI * 2);
      ctx.fill();
    }
    ctx.globalAlpha = 1;
  }

  if (content.photo) {
    const p = content.photo;
    ctx.save();
    roundedRect(ctx, p.x, p.y, p.w, p.h, p.radius);
    ctx.clip();
    if (photo) {
      // object-fit: cover
      const scale = Math.max(
        p.w / photo.naturalWidth,
        p.h / photo.naturalHeight,
      );
      const w = photo.naturalWidth * scale;
      const h = photo.naturalHeight * scale;
      ctx.drawImage(photo, p.x + (p.w - w) / 2, p.y + (p.h - h) / 2, w, h);
    } else {
      ctx.fillStyle = "#e2e8f0";
      ctx.fillRect(p.x, p.y, p.w, p.h);
      ctx.fillStyle = "#64748b";
      ctx.font = `600 ${Math.round(Math.min(p.w, p.h) / 14)}px Inter, sans-serif`;
      ctx.textAlign = "center";
      ctx.textBaseline = "middle";
      ctx.fillText("Choose a photo", p.x + p.w / 2, p.y + p.h / 2);
    }
    ctx.restore();
  }

  ctx.textBaseline = "top";
  for (const layer of textLayers) {
    const text = (texts[layer.key] ?? layer.text).trim();
    if (!text) continue;
    const { size, lines } = layoutText(ctx, layer, text);
    ctx.font = `${layer.weight} ${size}px "${layer.font}", sans-serif`;
    ctx.fillStyle = layer.color;
    ctx.textAlign = layer.align;
    const x =
      layer.align === "center"
        ? layer.x + layer.w / 2
        : layer.align === "right"
          ? layer.x + layer.w
          : layer.x;
    lines.forEach((line, i) => ctx.fillText(line, x, layer.y + i * size * 1.2));
  }
}

export function textLayers(content: TemplateContent): TextLayer[] {
  return content.layers.filter((l): l is TextLayer => l.type === "text");
}
