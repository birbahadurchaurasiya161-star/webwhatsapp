import { useEffect, useRef, useState } from "react";
import { assetService } from "@/services/assetService";
import type { ImageMap } from "./designRenderer";

/**
 * Design में इस्तेमाल images को blob से load करो (credentials के साथ, canvas taint नहीं होता)।
 * हर asset एक ही बार load; component हटने पर object URLs साफ़।
 */
export function useDesignImages(assetIds: string[]) {
  const [images, setImages] = useState<ImageMap>(() => new Map());
  const [failed, setFailed] = useState<Set<string>>(() => new Set());
  const requested = useRef(new Set<string>());
  const urls = useRef<string[]>([]);
  const key = [...assetIds].sort().join(",");

  useEffect(() => {
    for (const id of key ? key.split(",") : []) {
      if (requested.current.has(id)) continue;
      requested.current.add(id);
      assetService
        .fileBlob({ id })
        .then((blob) => {
          const url = URL.createObjectURL(blob);
          urls.current.push(url);
          const img = new Image();
          img.onload = () => setImages((m) => new Map(m).set(id, img));
          img.onerror = () => setFailed((f) => new Set(f).add(id));
          img.src = url;
        })
        .catch(() => setFailed((f) => new Set(f).add(id)));
    }
  }, [key]);

  useEffect(
    () => () => urls.current.forEach((u) => URL.revokeObjectURL(u)),
    [],
  );

  return { images, failed };
}
