import type { TemplateContent } from "@/types/assets";
import type {
  DesignDocument,
  DesignElement,
  ImageElement,
  ShapeElement,
  TextElement,
} from "@/types/designs";

/** Canvas size presets — Template Resize */
export const SIZE_PRESETS = [
  { key: "square", label: "Square post", width: 1080, height: 1080 },
  { key: "portrait", label: "Portrait post (4:5)", width: 1080, height: 1350 },
  { key: "story", label: "Story / WhatsApp Status", width: 1080, height: 1920 },
  {
    key: "landscape",
    label: "Facebook / link banner",
    width: 1200,
    height: 628,
  },
  { key: "header", label: "Website header", width: 1500, height: 500 },
  { key: "youtube", label: "YouTube thumbnail", width: 1280, height: 720 },
] as const;

export const MIN_SIZE = 100;
export const MAX_SIZE = 4000;
export const MAX_ELEMENTS = 80;

let counter = 0;
export function newId(prefix = "el"): string {
  counter += 1;
  return `${prefix}${Date.now().toString(36).slice(-5)}${counter.toString(36)}`.slice(
    0,
    24,
  );
}

export function blankDocument(width = 1080, height = 1080): DesignDocument {
  return {
    width,
    height,
    background: {
      type: "color",
      color: "#ffffff",
      from: null,
      to: null,
      image: null,
    },
    elements: [
      newText({
        text: "Your headline here",
        x: width * 0.1,
        y: height * 0.38,
        w: width * 0.8,
        size: Math.round(width / 14),
        align: "center",
      }),
    ],
  };
}

export function newText(patch: Partial<TextElement> = {}): TextElement {
  return {
    id: newId("t"),
    type: "text",
    x: 100,
    y: 100,
    w: 600,
    opacity: 1,
    text: "New text",
    font: "Poppins",
    size: 64,
    weight: 700,
    color: "#111827",
    align: "left",
    italic: false,
    line_height: 1.2,
    ...patch,
  };
}

export function newImage(patch: Partial<ImageElement> = {}): ImageElement {
  return {
    id: newId("i"),
    type: "image",
    x: 100,
    y: 100,
    w: 500,
    h: 400,
    opacity: 1,
    asset: null,
    fit: "cover",
    role: "photo",
    radius: 0,
    ...patch,
  };
}

export function newShape(
  type: "rect" | "ellipse",
  patch: Partial<ShapeElement> = {},
): ShapeElement {
  return {
    id: newId("s"),
    type,
    x: 100,
    y: 100,
    w: 300,
    h: 300,
    opacity: 1,
    color: "#22c55e",
    radius: 0,
    ...patch,
  };
}

/** Step 32 template layout → editable document (photo slot = खाली image, circle → ellipse) */
export function fromTemplate(content: TemplateContent): DesignDocument {
  const elements: DesignElement[] = [];
  for (const l of content.layers) {
    if (l.type === "rect") {
      elements.push(
        newShape("rect", {
          x: l.x,
          y: l.y,
          w: l.w,
          h: l.h,
          color: l.color,
          radius: l.radius ?? 0,
          opacity: l.opacity ?? 1,
        }),
      );
    } else if (l.type === "circle") {
      elements.push(
        newShape("ellipse", {
          x: l.cx - l.r,
          y: l.cy - l.r,
          w: l.r * 2,
          h: l.r * 2,
          color: l.color,
          opacity: l.opacity ?? 1,
        }),
      );
    }
  }
  if (content.photo) {
    const p = content.photo;
    elements.push(
      newImage({ x: p.x, y: p.y, w: p.w, h: p.h, radius: p.radius }),
    );
  }
  for (const l of content.layers) {
    if (l.type === "text") {
      elements.push(
        newText({
          x: l.x,
          y: l.y,
          w: l.w,
          text: l.text,
          font: l.font,
          size: l.size,
          weight: (l.weight as TextElement["weight"]) ?? 700,
          color: l.color,
          align: l.align,
        }),
      );
    }
  }
  const bg = content.background;
  return {
    width: content.width,
    height: content.height,
    background:
      bg.type === "gradient"
        ? {
            type: "gradient",
            color: bg.from,
            from: bg.from,
            to: bg.to,
            image: null,
          }
        : { type: "color", color: bg.color, from: null, to: null, image: null },
    elements,
  };
}

/**
 * Size बदलना। scale=true → सारे elements अनुपात में छोटे/बड़े होकर बीच में; false → जैसे थे वैसे (सिर्फ़ canvas बदला)।
 */
export function resizeDocument(
  doc: DesignDocument,
  width: number,
  height: number,
  scale: boolean,
): DesignDocument {
  if (!scale) return { ...doc, width, height };
  const s = Math.min(width / doc.width, height / doc.height);
  const dx = (width - doc.width * s) / 2;
  const dy = (height - doc.height * s) / 2;
  const r = (v: number) => Math.round(v * 100) / 100;
  return {
    ...doc,
    width,
    height,
    elements: doc.elements.map((e) => {
      const moved = {
        ...e,
        x: r(e.x * s + dx),
        y: r(e.y * s + dy),
        w: r(e.w * s),
      };
      if (e.type === "text")
        return { ...moved, size: Math.max(6, r(e.size * s)) } as TextElement;
      return {
        ...moved,
        h: r(e.h * s),
        radius: r(e.radius * s),
      } as DesignElement;
    }),
  };
}

export function clampSize(v: number): number {
  return Math.min(MAX_SIZE, Math.max(MIN_SIZE, Math.round(v || 0)));
}

export function usedFonts(doc: DesignDocument): string[] {
  return [
    ...new Set(
      doc.elements
        .filter((e): e is TextElement => e.type === "text")
        .map((e) => e.font),
    ),
  ];
}

export function usedAssets(doc: DesignDocument): string[] {
  const ids = doc.elements
    .filter((e): e is ImageElement => e.type === "image" && !!e.asset)
    .map((e) => e.asset as string);
  if (doc.background.image) ids.push(doc.background.image);
  return [...new Set(ids)];
}

export function updateElement(
  doc: DesignDocument,
  id: string,
  patch: Partial<DesignElement>,
): DesignDocument {
  return {
    ...doc,
    elements: doc.elements.map((e) =>
      e.id === id ? ({ ...e, ...patch } as DesignElement) : e,
    ),
  };
}

export function removeElement(doc: DesignDocument, id: string): DesignDocument {
  return { ...doc, elements: doc.elements.filter((e) => e.id !== id) };
}

export function addElement(
  doc: DesignDocument,
  el: DesignElement,
): DesignDocument {
  return { ...doc, elements: [...doc.elements, el] };
}

export function duplicateElement(
  doc: DesignDocument,
  id: string,
): { doc: DesignDocument; id: string | null } {
  const index = doc.elements.findIndex((e) => e.id === id);
  if (index < 0 || doc.elements.length >= MAX_ELEMENTS)
    return { doc, id: null };
  const offset = Math.round(Math.min(doc.width, doc.height) * 0.03);
  const copy = {
    ...doc.elements[index],
    id: newId(),
    x: doc.elements[index].x + offset,
    y: doc.elements[index].y + offset,
  };
  const elements = [...doc.elements];
  elements.splice(index + 1, 0, copy);
  return { doc: { ...doc, elements }, id: copy.id };
}

/** Layer order: "up" = आगे (ऊपर), "down" = पीछे; "front" / "back" = सबसे ऊपर / नीचे */
export function moveLayer(
  doc: DesignDocument,
  id: string,
  to: "up" | "down" | "front" | "back",
): DesignDocument {
  const index = doc.elements.findIndex((e) => e.id === id);
  if (index < 0) return doc;
  const elements = [...doc.elements];
  const [el] = elements.splice(index, 1);
  const target =
    to === "front"
      ? elements.length
      : to === "back"
        ? 0
        : to === "up"
          ? Math.min(elements.length, index + 1)
          : Math.max(0, index - 1);
  if (target === index) return doc;
  elements.splice(target, 0, el);
  return { ...doc, elements };
}

export function elementLabel(el: DesignElement): string {
  if (el.type === "text")
    return el.text.split("\n")[0].slice(0, 40) || "Empty text";
  if (el.type === "image") return el.role === "logo" ? "Logo" : "Image";
  return el.type === "rect" ? "Rectangle" : "Ellipse";
}

/** Editor के बाएँ panel के tools */
export type ToolTab =
  | "templates"
  | "text"
  | "images"
  | "logo"
  | "shapes"
  | "background"
  | "resize"
  | "layers";

export const TOOL_TABS: [ToolTab, string][] = [
  ["templates", "Templates"],
  ["text", "Text"],
  ["images", "Images"],
  ["logo", "Logo"],
  ["shapes", "Shapes"],
  ["background", "Background"],
  ["resize", "Resize"],
  ["layers", "Layers"],
];
