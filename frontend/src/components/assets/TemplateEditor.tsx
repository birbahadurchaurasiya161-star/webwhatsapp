import { useEffect, useMemo, useRef, useState } from "react";
import { DownloadIcon, SpinnerIcon } from "@/components/icons";
import { Modal } from "@/components/ui/panel";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { assetService } from "@/services/assetService";
import type {
  LibraryAsset,
  TemplateContent,
  TenantAsset,
} from "@/types/assets";
import { drawTemplate, textLayers, waitForFonts } from "./templateCanvas";

/** Gallery का छोटा preview — template के अपने sample text से */
export function TemplateThumb({ template }: { template: LibraryAsset }) {
  const ref = useRef<HTMLCanvasElement>(null);
  const content = template.content as TemplateContent;

  useEffect(() => {
    let alive = true;
    waitForFonts(content).then(() => {
      if (alive && ref.current) drawTemplate(ref.current, content, {}, null);
    });
    return () => {
      alive = false;
    };
  }, [content]);

  return (
    <canvas
      ref={ref}
      className="h-full w-full object-contain"
      aria-label={`Preview of ${template.title}`}
      role="img"
    />
  );
}

function slug(text: string) {
  return (
    text
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, "-")
      .replace(/(^-|-$)/g, "") || "design"
  );
}

/**
 * Template edit: text बदलो, अपनी library की approved photo चुनो → PNG download या library में save।
 * Photo सिर्फ़ workspace के अपने stored images से (Unsplash hotlink वाले नहीं — उनकी फ़ाइल re-host नहीं होती)।
 */
export function TemplateEditor({
  template,
  photos,
  canSave,
  onClose,
  onSaved,
}: {
  template: LibraryAsset;
  photos: TenantAsset[];
  canSave: boolean;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const content = template.content as TemplateContent;
  const layers = useMemo(() => textLayers(content), [content]);
  const canvasRef = useRef<HTMLCanvasElement>(null);
  const [texts, setTexts] = useState<Record<string, string>>(() =>
    Object.fromEntries(layers.map((l) => [l.key, l.text])),
  );
  const [photoId, setPhotoId] = useState("");
  const [photo, setPhoto] = useState<HTMLImageElement | null>(null);
  const [photoLoading, setPhotoLoading] = useState(false);
  const [fontsReady, setFontsReady] = useState(false);
  const [title, setTitle] = useState(template.title);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    waitForFonts(content).then(() => setFontsReady(true));
  }, [content]);

  // Photo: blob से load (canvas export के लिए CORS-clean); पुराना object URL हटाओ
  const photoUrl = useRef("");
  const choosePhoto = (id: string) => {
    setPhotoId(id);
    setPhoto(null);
    setError(null);
    if (photoUrl.current) URL.revokeObjectURL(photoUrl.current);
    photoUrl.current = "";
    if (!id) return;
    setPhotoLoading(true);
    assetService
      .fileBlob({ id })
      .then((blob) => {
        const url = URL.createObjectURL(blob);
        photoUrl.current = url;
        const img = new Image();
        img.onload = () =>
          setPhoto((current) => (photoUrl.current === url ? img : current));
        img.src = url;
      })
      .catch((e) => setError(getErrorMessage(e)))
      .finally(() => setPhotoLoading(false));
  };
  useEffect(() => () => URL.revokeObjectURL(photoUrl.current), []);

  useEffect(() => {
    if (fontsReady && canvasRef.current)
      drawTemplate(canvasRef.current, content, texts, photo);
  }, [fontsReady, content, texts, photo]);

  const toBlob = () =>
    new Promise<Blob>((resolve, reject) =>
      canvasRef.current?.toBlob(
        (b) =>
          b ? resolve(b) : reject(new Error("Could not create the image.")),
        "image/png",
      ),
    );

  async function download() {
    const blob = await toBlob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = `${slug(title)}.png`;
    a.click();
    URL.revokeObjectURL(url);
  }

  async function save() {
    setSaving(true);
    setError(null);
    try {
      const form = new FormData();
      form.append("file", await toBlob(), `${slug(title)}.png`);
      form.append("title", title);
      form.append("template", template.id);
      Object.entries(texts).forEach(([k, v]) => form.append(`texts[${k}]`, v));
      if (photoId) form.append("photo", photoId);
      const res = await assetService.saveDesign(form);
      onSaved(res.message);
    } catch (e) {
      const errors = getValidationErrors(e);
      setError(errors ? Object.values(errors).join(" ") : getErrorMessage(e));
    } finally {
      setSaving(false);
    }
  }

  const chosen = photos.find((p) => p.id === photoId);

  return (
    <Modal title={`Edit: ${template.title}`} open onClose={onClose} wide>
      <div className="grid gap-6 lg:grid-cols-5">
        <div className="lg:col-span-3">
          <div className="flex items-center justify-center rounded-xl bg-slate-100 p-4">
            <canvas
              ref={canvasRef}
              className="max-h-[60vh] w-auto max-w-full rounded shadow-sm"
              role="img"
              aria-label="Design preview"
            />
          </div>
          <p className="mt-2 text-xs text-slate-500">
            {content.width} × {content.height} px · {template.license_name}.
            Fonts: SIL Open Font License (Google Fonts).
          </p>
        </div>
        <div className="space-y-4 lg:col-span-2">
          <label className="block text-sm">
            <span className="font-medium text-slate-700">Design name</span>
            <input
              className={`${selectClass} mt-1 w-full`}
              value={title}
              maxLength={150}
              onChange={(e) => setTitle(e.target.value)}
            />
          </label>
          {layers.map((l) => (
            <label key={l.key} className="block text-sm">
              <span className="font-medium text-slate-700">{l.label}</span>
              <textarea
                className={`${selectClass} mt-1 w-full`}
                rows={l.lines > 1 ? 2 : 1}
                maxLength={300}
                value={texts[l.key] ?? ""}
                onChange={(e) =>
                  setTexts((t) => ({ ...t, [l.key]: e.target.value }))
                }
              />
            </label>
          ))}
          {content.photo && (
            <label className="block text-sm">
              <span className="font-medium text-slate-700">Photo</span>
              <select
                className={`${selectClass} mt-1 w-full`}
                value={photoId}
                onChange={(e) => choosePhoto(e.target.value)}
              >
                <option value="">No photo</option>
                {photos.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.title}
                  </option>
                ))}
              </select>
              <span className="mt-1 block text-xs text-slate-500">
                {photos.length === 0
                  ? "No approved images in your library yet. Upload one or save a stock photo first."
                  : photoLoading
                    ? "Loading photo…"
                    : chosen?.attribution_text
                      ? `Credit: ${chosen.attribution_text} (${chosen.license_name})`
                      : chosen
                        ? chosen.license_name
                        : "Only approved images stored in your library can be used."}
              </span>
            </label>
          )}
          {error && (
            <p className="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
              {error}
            </p>
          )}
          <div className="flex flex-wrap gap-2 pt-2">
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={download}
              disabled={!fontsReady}
            >
              <DownloadIcon className="size-4" /> Download PNG
            </button>
            {canSave && (
              <button
                type="button"
                className={buttonClass()}
                onClick={save}
                disabled={saving || !fontsReady || !title.trim()}
              >
                {saving && <SpinnerIcon className="size-4 animate-spin" />} Save
                to my assets
              </button>
            )}
          </div>
        </div>
      </div>
    </Modal>
  );
}
