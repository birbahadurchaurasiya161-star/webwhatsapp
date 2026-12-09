import { useEffect, useMemo, useState } from "react";
import {
  CopyIcon,
  DownloadIcon,
  SearchIcon,
  SpinnerIcon,
} from "@/components/icons";
import { buttonClass, selectClass } from "@/lib/uiStyles";

type IconNode = [string, Record<string, string>][];

const LICENSE_NOTE =
  "Lucide (https://lucide.dev) - ISC License; Feather-derived icons MIT License. See https://lucide.dev/license";

function toSvg(
  nodes: IconNode,
  size: number,
  color: string,
  name: string,
): string {
  const esc = (v: string) =>
    v.replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;");
  const body = nodes
    .map(
      ([tag, attrs]) =>
        `<${tag} ${Object.entries(attrs)
          .map(([k, v]) => `${k}="${esc(String(v))}"`)
          .join(" ")}/>`,
    )
    .join("");
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="${esc(color)}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><!-- ${name}: ${LICENSE_NOTE} -->${body}</svg>`;
}

/** Lucide icons (ISC) — npm package के साथ bundled; ज़रूरत पड़ने पर ही load (अलग chunk) */
export function IconLibrary() {
  const [icons, setIcons] = useState<Record<string, IconNode> | null>(null);
  const [tags, setTags] = useState<Record<string, string[]>>({});
  const [query, setQuery] = useState("");
  const [selected, setSelected] = useState<string | null>(null);
  const [color, setColor] = useState("#0f172a");
  const [size, setSize] = useState(48);
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    Promise.all([
      import("lucide-static/icon-nodes.json"),
      import("lucide-static/tags.json"),
    ]).then(([n, t]) => {
      setIcons(n.default as unknown as Record<string, IconNode>);
      setTags(t.default as unknown as Record<string, string[]>);
    });
  }, []);

  const matches = useMemo(() => {
    if (!icons) return [];
    const q = query.trim().toLowerCase();
    const names = Object.keys(icons);
    const found = q
      ? names.filter(
          (n) => n.includes(q) || (tags[n] ?? []).some((t) => t.includes(q)),
        )
      : names;
    return found.slice(0, 240);
  }, [icons, tags, query]);

  if (!icons) {
    return (
      <p className="flex items-center gap-2 p-6 text-sm text-slate-500">
        <SpinnerIcon className="size-4 animate-spin" /> Loading icons…
      </p>
    );
  }

  const svg = selected ? toSvg(icons[selected], size, color, selected) : "";

  function download() {
    const url = URL.createObjectURL(new Blob([svg], { type: "image/svg+xml" }));
    const a = document.createElement("a");
    a.href = url;
    a.download = `${selected}.svg`;
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className="grid gap-6 lg:grid-cols-4">
      <div className="lg:col-span-3">
        <div className="relative mb-4 max-w-sm">
          <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
          <input
            className={`${selectClass} w-full pl-9`}
            placeholder={`Search ${Object.keys(icons).length.toLocaleString()} icons`}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            aria-label="Search icons"
          />
        </div>
        <div className="grid grid-cols-6 gap-2 sm:grid-cols-8 xl:grid-cols-12">
          {matches.map((name) => (
            <button
              key={name}
              type="button"
              title={name}
              onClick={() => setSelected(name)}
              className={`flex aspect-square items-center justify-center rounded-lg ring-1 transition ${
                selected === name
                  ? "bg-brand-50 ring-brand-500"
                  : "ring-slate-200 hover:bg-slate-50"
              }`}
              dangerouslySetInnerHTML={{
                __html: toSvg(icons[name], 22, "currentColor", name),
              }}
            />
          ))}
        </div>
        {matches.length === 240 && (
          <p className="mt-3 text-xs text-slate-500">
            Showing the first 240 matches — refine your search.
          </p>
        )}
        {matches.length === 0 && (
          <p className="text-sm text-slate-500">No icons match “{query}”.</p>
        )}
      </div>
      <div className="rounded-xl p-4 ring-1 ring-slate-200">
        {selected ? (
          <div className="space-y-4">
            <p className="font-medium text-slate-800">{selected}</p>
            <div
              className="flex h-32 items-center justify-center rounded-lg bg-slate-50"
              dangerouslySetInnerHTML={{ __html: svg }}
            />
            <div className="flex gap-3 text-sm">
              <label className="flex items-center gap-2">
                Colour{" "}
                <input
                  type="color"
                  value={color}
                  onChange={(e) => setColor(e.target.value)}
                  className="h-8 w-10 rounded"
                />
              </label>
              <label className="flex items-center gap-2">
                Size
                <select
                  className={selectClass}
                  value={size}
                  onChange={(e) => setSize(Number(e.target.value))}
                >
                  {[24, 48, 96, 256].map((s) => (
                    <option key={s} value={s}>
                      {s}px
                    </option>
                  ))}
                </select>
              </label>
            </div>
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                className={buttonClass()}
                onClick={download}
              >
                <DownloadIcon className="size-4" /> SVG
              </button>
              <button
                type="button"
                className={buttonClass("secondary")}
                onClick={() =>
                  navigator.clipboard.writeText(svg).then(() => {
                    setCopied(true);
                    setTimeout(() => setCopied(false), 1500);
                  })
                }
              >
                <CopyIcon className="size-4" /> {copied ? "Copied" : "Copy SVG"}
              </button>
            </div>
            <p className="text-xs text-slate-500">
              ISC License — free for commercial use. The license notice is kept
              inside the SVG as a comment.
            </p>
          </div>
        ) : (
          <p className="text-sm text-slate-500">
            Select an icon to customise and download it.
          </p>
        )}
      </div>
    </div>
  );
}
