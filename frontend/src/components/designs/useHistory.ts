import { useCallback, useState } from "react";

/**
 * Undo / redo — हर commit पूरे document का snapshot (designs छोटे हैं)।
 * Drag के दौरान "preview" (history में नहीं), छोड़ने पर एक commit।
 */
export function useHistory<T>(initial: T, limit = 100) {
  const [state, setState] = useState({
    past: [] as T[],
    present: initial,
    future: [] as T[],
    mergeKey: null as string | null,
    at: 0,
  });

  /**
   * merge: एक ही key से लगातार बदलाव (जैसे text टाइप करना, slider) 1 सेकंड के अंदर → एक ही undo step।
   */
  const commit = useCallback(
    (next: T | ((current: T) => T), merge?: string) =>
      setState((s) => {
        const value =
          typeof next === "function" ? (next as (c: T) => T)(s.present) : next;
        if (value === s.present) return s;
        const now = Date.now();
        if (merge && merge === s.mergeKey && now - s.at < 1000) {
          return { ...s, present: value, future: [], at: now };
        }
        return {
          past: [...s.past, s.present].slice(-limit),
          present: value,
          future: [],
          mergeKey: merge ?? null,
          at: now,
        };
      }),
    [limit],
  );

  const undo = useCallback(
    () =>
      setState((s) =>
        s.past.length
          ? {
              past: s.past.slice(0, -1),
              present: s.past[s.past.length - 1],
              future: [s.present, ...s.future],
              mergeKey: null,
              at: 0,
            }
          : s,
      ),
    [],
  );

  const redo = useCallback(
    () =>
      setState((s) =>
        s.future.length
          ? {
              past: [...s.past, s.present],
              present: s.future[0],
              future: s.future.slice(1),
              mergeKey: null,
              at: 0,
            }
          : s,
      ),
    [],
  );

  /** Server से नया load — history साफ़ */
  const reset = useCallback(
    (value: T) =>
      setState({ past: [], present: value, future: [], mergeKey: null, at: 0 }),
    [],
  );

  return {
    value: state.present,
    commit,
    undo,
    redo,
    reset,
    canUndo: state.past.length > 0,
    canRedo: state.future.length > 0,
  };
}
