import type { CampaignStatus } from "@/types/campaign";

const TONE: Record<string, string> = {
  draft: "bg-slate-100 text-slate-600 ring-slate-200",
  scheduled: "bg-sky-50 text-sky-700 ring-sky-200",
  running: "bg-brand-50 text-brand-700 ring-brand-200",
  paused: "bg-amber-50 text-amber-800 ring-amber-200",
  completed: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  canceled: "bg-slate-100 text-slate-500 ring-slate-200",
  failed: "bg-rose-50 text-rose-700 ring-rose-200",
  pending: "bg-slate-100 text-slate-600 ring-slate-200",
  queued: "bg-sky-50 text-sky-700 ring-sky-200",
  sent: "bg-sky-50 text-sky-700 ring-sky-200",
  delivered: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  read: "bg-emerald-100 text-emerald-800 ring-emerald-300",
  skipped: "bg-slate-100 text-slate-500 ring-slate-200",
};

const LABEL: Record<string, string> = {
  queued: "Sending",
};

export function CampaignPill({ status }: { status: CampaignStatus | string }) {
  return (
    <span
      className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ${TONE[status] ?? TONE.draft}`}
    >
      {LABEL[status] ?? status}
    </span>
  );
}

export function Stat({
  label,
  value,
  hint,
}: {
  label: string;
  value: number | string;
  hint?: string | null;
}) {
  return (
    <div className="rounded-lg bg-slate-50 px-3 py-2">
      <p className="text-xs text-slate-500">{label}</p>
      <p className="text-lg font-semibold text-slate-900">{value}</p>
      {hint && <p className="text-xs text-slate-400">{hint}</p>}
    </div>
  );
}
