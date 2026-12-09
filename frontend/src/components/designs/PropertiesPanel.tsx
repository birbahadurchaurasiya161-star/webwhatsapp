import { useEffect, useRef, type ReactNode } from "react";
import { CopyIcon, TrashIcon } from "@/components/icons";
import { selectClass } from "@/lib/uiStyles";
import type {
  DesignElement,
  EditorFont,
  ImageElement,
  ShapeElement,
  TextElement,
} from "@/types/designs";

const inputClass = `${selectClass} w-full !px-2 !py-1.5`;

export function Field({
  label,
  children,
}: {
  label: string;
  children: ReactNode;
}) {
  return (
    <label className="block text-xs font-medium text-slate-600">
      {label}
      <div className="mt-1">{children}</div>
    </label>
  );
}

export function ColorInput({
  value,
  onChange,
  label,
}: {
  value: string;
  onChange: (v: string) => void;
  label: string;
}) {
  return (
    <div className="flex items-center gap-2">
      <input
        type="color"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className="h-8 w-10 cursor-pointer rounded border border-slate-300 bg-white p-0.5"
        aria-label={label}
      />
      <input
        className={`${inputClass} font-mono uppercase`}
        defaultValue={value}
        maxLength={7}
        aria-label={`${label} hex code`}
        onChange={(e) => {
          const v = e.target.value.trim();
          if (/^#[0-9a-fA-F]{6}$/.test(v)) onChange(v.toLowerCase());
        }}
        key={value}
      />
    </div>
  );
}

function NumberInput({
  value,
  onChange,
  min,
  max,
  step = 1,
  label,
}: {
  value: number;
  onChange: (v: number) => void;
  min: number;
  max: number;
  step?: number;
  label: string;
}) {
  return (
    <input
      type="number"
      className={inputClass}
      value={Math.round(value * 100) / 100}
      min={min}
      max={max}
      step={step}
      aria-label={label}
      onChange={(e) => {
        const v = Number(e.target.value);
        if (e.target.value !== "" && Number.isFinite(v))
          onChange(Math.min(max, Math.max(min, v)));
      }}
    />
  );
}

const SWATCHES = [
  "#111827",
  "#ffffff",
  "#065f46",
  "#16a34a",
  "#2563eb",
  "#7c3aed",
  "#db2777",
  "#dc2626",
  "#f59e0b",
  "#facc15",
];

function Swatches({ onPick }: { onPick: (c: string) => void }) {
  return (
    <div className="mt-1.5 flex flex-wrap gap-1">
      {SWATCHES.map((c) => (
        <button
          key={c}
          type="button"
          className="size-5 rounded-full border border-slate-300"
          style={{ background: c }}
          onClick={() => onPick(c)}
          title={c}
          aria-label={`Use colour ${c}`}
        />
      ))}
    </div>
  );
}

/**
 * चुने गए element की settings। हर बदलाव = एक undo step (onChange → commit)।
 */
export function PropertiesPanel({
  element,
  fonts,
  focusText,
  onChange,
  onDuplicate,
  onDelete,
  onLayer,
  onReplaceImage,
}: {
  element: DesignElement;
  fonts: EditorFont[];
  focusText: number;
  onChange: (patch: Partial<DesignElement>) => void;
  onDuplicate: () => void;
  onDelete: () => void;
  onLayer: (to: "up" | "down" | "front" | "back") => void;
  onReplaceImage: (el: ImageElement) => void;
}) {
  const textRef = useRef<HTMLTextAreaElement>(null);

  // Canvas पर double-click → text box में cursor
  useEffect(() => {
    if (focusText > 0) {
      textRef.current?.focus();
      textRef.current?.select();
    }
  }, [focusText]);

  const set =
    <K extends keyof DesignElement>(key: K) =>
    (v: DesignElement[K]) =>
      onChange({ [key]: v } as Partial<DesignElement>);

  return (
    <div className="space-y-4">
      {element.type === "text" && (
        <TextProps
          el={element}
          fonts={fonts}
          textRef={textRef}
          onChange={onChange as (p: Partial<TextElement>) => void}
        />
      )}
      {element.type === "image" && (
        <ImageProps
          el={element}
          onChange={onChange as (p: Partial<ImageElement>) => void}
          onReplace={() => onReplaceImage(element)}
        />
      )}
      {(element.type === "rect" || element.type === "ellipse") && (
        <ShapeProps
          el={element}
          onChange={onChange as (p: Partial<ShapeElement>) => void}
        />
      )}

      <Field label={`Opacity — ${Math.round(element.opacity * 100)}%`}>
        <input
          type="range"
          min={0}
          max={1}
          step={0.05}
          value={element.opacity}
          onChange={(e) => set("opacity")(Number(e.target.value))}
          className="w-full accent-brand-600"
        />
      </Field>

      <details className="rounded-lg border border-slate-200 p-2 text-xs">
        <summary className="cursor-pointer font-medium text-slate-700">
          Position & size
        </summary>
        <div className="mt-2 grid grid-cols-2 gap-2">
          <Field label="X">
            <NumberInput
              label="X position"
              value={element.x}
              min={-12000}
              max={12000}
              onChange={set("x")}
            />
          </Field>
          <Field label="Y">
            <NumberInput
              label="Y position"
              value={element.y}
              min={-12000}
              max={12000}
              onChange={set("y")}
            />
          </Field>
          <Field label="Width">
            <NumberInput
              label="Width"
              value={element.w}
              min={1}
              max={12000}
              onChange={set("w")}
            />
          </Field>
          {element.type !== "text" && (
            <Field label="Height">
              <NumberInput
                label="Height"
                value={element.h}
                min={1}
                max={12000}
                onChange={(v) => onChange({ h: v })}
              />
            </Field>
          )}
        </div>
      </details>

      <div>
        <p className="text-xs font-medium text-slate-600">Layer</p>
        <div className="mt-1 grid grid-cols-2 gap-1.5 text-xs">
          {(
            [
              ["front", "Bring to front"],
              ["up", "Forward"],
              ["down", "Backward"],
              ["back", "Send to back"],
            ] as const
          ).map(([to, label]) => (
            <button
              key={to}
              type="button"
              className="rounded-md border border-slate-300 px-2 py-1.5 hover:bg-slate-50"
              onClick={() => onLayer(to)}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      <div className="flex gap-2">
        <button
          type="button"
          className="flex flex-1 items-center justify-center gap-1 rounded-md border border-slate-300 px-2 py-1.5 text-xs hover:bg-slate-50"
          onClick={onDuplicate}
        >
          <CopyIcon className="size-3.5" /> Duplicate
        </button>
        <button
          type="button"
          className="flex flex-1 items-center justify-center gap-1 rounded-md border border-rose-200 px-2 py-1.5 text-xs text-rose-700 hover:bg-rose-50"
          onClick={onDelete}
        >
          <TrashIcon className="size-3.5" /> Delete
        </button>
      </div>
    </div>
  );
}

function TextProps({
  el,
  fonts,
  textRef,
  onChange,
}: {
  el: TextElement;
  fonts: EditorFont[];
  textRef: React.RefObject<HTMLTextAreaElement | null>;
  onChange: (p: Partial<TextElement>) => void;
}) {
  const font = fonts.find((f) => f.family === el.font);
  const weights = (font?.weights ?? [400, 700]).filter(
    (w): w is 400 | 600 | 700 => [400, 600, 700].includes(w),
  );
  const weightName: Record<number, string> = {
    400: "Regular",
    600: "Semi-bold",
    700: "Bold",
  };

  return (
    <>
      <Field label="Text">
        <textarea
          ref={textRef}
          rows={3}
          className={inputClass}
          value={el.text}
          maxLength={1000}
          onChange={(e) => onChange({ text: e.target.value })}
        />
      </Field>
      <Field label="Font">
        <select
          className={inputClass}
          value={el.font}
          style={{ fontFamily: `"${el.font}", sans-serif` }}
          onChange={(e) => {
            const next = fonts.find((f) => f.family === e.target.value);
            const ok = next?.weights.includes(el.weight);
            onChange({
              font: e.target.value,
              ...(ok
                ? {}
                : {
                    weight: (next?.weights.includes(700)
                      ? 700
                      : 400) as TextElement["weight"],
                  }),
            });
          }}
        >
          {fonts.map((f) => (
            <option
              key={f.family}
              value={f.family}
              style={{ fontFamily: `"${f.family}", sans-serif` }}
            >
              {f.family}
            </option>
          ))}
        </select>
      </Field>
      <Field label={`Text size — ${Math.round(el.size)}px`}>
        <div className="flex items-center gap-2">
          <input
            type="range"
            min={8}
            max={300}
            value={Math.min(300, el.size)}
            onChange={(e) => onChange({ size: Number(e.target.value) })}
            className="flex-1 accent-brand-600"
            aria-label="Text size slider"
          />
          <div className="w-20">
            <NumberInput
              label="Text size"
              value={el.size}
              min={6}
              max={600}
              onChange={(v) => onChange({ size: v })}
            />
          </div>
        </div>
      </Field>
      <div className="grid grid-cols-2 gap-2">
        <Field label="Weight">
          <select
            className={inputClass}
            value={el.weight}
            onChange={(e) =>
              onChange({
                weight: Number(e.target.value) as TextElement["weight"],
              })
            }
          >
            {weights.map((w) => (
              <option key={w} value={w}>
                {weightName[w]}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Line spacing">
          <NumberInput
            label="Line spacing"
            value={el.line_height}
            min={0.8}
            max={3}
            step={0.1}
            onChange={(v) => onChange({ line_height: v })}
          />
        </Field>
      </div>
      <div
        className="flex items-center gap-1"
        role="group"
        aria-label="Text style"
      >
        {(["left", "center", "right"] as const).map((a) => (
          <button
            key={a}
            type="button"
            onClick={() => onChange({ align: a })}
            aria-pressed={el.align === a}
            className={`flex-1 rounded-md border px-2 py-1.5 text-xs capitalize ${el.align === a ? "border-brand-500 bg-brand-50 text-brand-800" : "border-slate-300 hover:bg-slate-50"}`}
          >
            {a}
          </button>
        ))}
        <button
          type="button"
          onClick={() => onChange({ italic: !el.italic })}
          aria-pressed={el.italic}
          className={`rounded-md border px-2.5 py-1.5 text-xs italic ${el.italic ? "border-brand-500 bg-brand-50 text-brand-800" : "border-slate-300 hover:bg-slate-50"}`}
        >
          Italic
        </button>
      </div>
      <Field label="Text colour">
        <ColorInput
          label="Text colour"
          value={el.color}
          onChange={(color) => onChange({ color })}
        />
        <Swatches onPick={(color) => onChange({ color })} />
      </Field>
      {font && (
        <p className="text-[11px] text-slate-500">
          {font.family} — {font.license_name}
        </p>
      )}
    </>
  );
}

function ImageProps({
  el,
  onChange,
  onReplace,
}: {
  el: ImageElement;
  onChange: (p: Partial<ImageElement>) => void;
  onReplace: () => void;
}) {
  return (
    <>
      <button
        type="button"
        className="w-full rounded-md bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700"
        onClick={onReplace}
      >
        {el.asset
          ? el.role === "logo"
            ? "Replace logo"
            : "Replace image"
          : el.role === "logo"
            ? "Choose logo"
            : "Choose image"}
      </button>
      {el.asset && (
        <button
          type="button"
          className="w-full rounded-md border border-slate-300 px-3 py-1.5 text-xs hover:bg-slate-50"
          onClick={() => onChange({ asset: null })}
        >
          Remove picture (keep the frame)
        </button>
      )}
      <Field label="How the picture fits the frame">
        <select
          className={inputClass}
          value={el.fit}
          onChange={(e) =>
            onChange({ fit: e.target.value as ImageElement["fit"] })
          }
        >
          <option value="cover">Fill the frame (crop edges)</option>
          <option value="contain">Show whole picture</option>
        </select>
      </Field>
      <Field label={`Corner roundness — ${Math.round(el.radius)}px`}>
        <input
          type="range"
          min={0}
          max={Math.round(Math.min(el.w, el.h) / 2)}
          value={Math.min(el.radius, Math.min(el.w, el.h) / 2)}
          onChange={(e) => onChange({ radius: Number(e.target.value) })}
          className="w-full accent-brand-600"
        />
      </Field>
    </>
  );
}

function ShapeProps({
  el,
  onChange,
}: {
  el: ShapeElement;
  onChange: (p: Partial<ShapeElement>) => void;
}) {
  return (
    <>
      <Field label="Fill colour">
        <ColorInput
          label="Fill colour"
          value={el.color}
          onChange={(color) => onChange({ color })}
        />
        <Swatches onPick={(color) => onChange({ color })} />
      </Field>
      {el.type === "rect" && (
        <Field label={`Corner roundness — ${Math.round(el.radius)}px`}>
          <input
            type="range"
            min={0}
            max={Math.round(Math.min(el.w, el.h) / 2)}
            value={Math.min(el.radius, Math.min(el.w, el.h) / 2)}
            onChange={(e) => onChange({ radius: Number(e.target.value) })}
            className="w-full accent-brand-600"
          />
        </Field>
      )}
    </>
  );
}
