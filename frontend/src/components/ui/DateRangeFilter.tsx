import { useState } from "react";
import { CalendarIcon, RefreshIcon } from "@/components/icons";
import { RANGE_PRESETS, type RangePreset } from "@/lib/dateRange";
import { buttonClass, selectClass } from "@/lib/uiStyles";

/** Date range filter (presets + custom) — Dashboard और Reports दोनों में */
export function DateRangeFilter({
  preset,
  from,
  to,
  max,
  loading,
  onPreset,
  onCustom,
  onRefresh,
}: {
  preset: RangePreset;
  from: string;
  to: string;
  max: string;
  loading: boolean;
  onPreset: (value: Exclude<RangePreset, "custom">) => void;
  onCustom: (from: string, to: string) => void;
  onRefresh: () => void;
}) {
  const [customFrom, setCustomFrom] = useState(from);
  const [customTo, setCustomTo] = useState(to);
  const [showCustom, setShowCustom] = useState(preset === "custom");
  const customInvalid = !customFrom || !customTo || customFrom > customTo;

  return (
    <div className="flex flex-wrap items-center gap-2">
      <label className="relative">
        <span className="sr-only">Date range</span>
        <CalendarIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
        <select
          value={showCustom ? "custom" : preset}
          onChange={(e) => {
            const value = e.target.value as RangePreset;
            if (value === "custom") {
              setCustomFrom(from);
              setCustomTo(to);
              setShowCustom(true);
            } else {
              setShowCustom(false);
              onPreset(value);
            }
          }}
          className={`${selectClass} pl-9`}
        >
          {RANGE_PRESETS.map((p) => (
            <option key={p.value} value={p.value}>
              {p.label}
            </option>
          ))}
          <option value="custom">Custom range…</option>
        </select>
      </label>

      {showCustom && (
        <form
          className="flex flex-wrap items-center gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (!customInvalid) onCustom(customFrom, customTo);
          }}
        >
          <input
            type="date"
            value={customFrom}
            max={customTo || max}
            onChange={(e) => setCustomFrom(e.target.value)}
            className={selectClass}
            aria-label="From date"
          />
          <span className="text-sm text-slate-400">to</span>
          <input
            type="date"
            value={customTo}
            min={customFrom}
            max={max}
            onChange={(e) => setCustomTo(e.target.value)}
            className={selectClass}
            aria-label="To date"
          />
          <button
            type="submit"
            disabled={customInvalid}
            className={buttonClass("primary")}
          >
            Apply
          </button>
        </form>
      )}

      <button
        type="button"
        onClick={onRefresh}
        disabled={loading}
        className={buttonClass("secondary")}
        aria-label="Refresh"
      >
        <RefreshIcon className={`size-4 ${loading ? "animate-spin" : ""}`} />
      </button>
    </div>
  );
}
