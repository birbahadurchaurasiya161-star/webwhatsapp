import { Link } from "react-router";
import { ContactsIcon, TargetIcon } from "@/components/icons";
import { formatDateTime } from "@/lib/format";
import type { RecentActivity } from "@/types/dashboard";

function ago(iso: string): string {
  const seconds = Math.max(
    0,
    Math.round((Date.now() - new Date(iso).getTime()) / 1000),
  );
  if (seconds < 60) return "just now";
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return `${minutes}m ago`;
  const hours = Math.round(minutes / 60);
  if (hours < 24) return `${hours}h ago`;
  const days = Math.round(hours / 24);
  return days < 30 ? `${days}d ago` : formatDateTime(iso);
}

/** Dashboard — इस अवधि की नई lead / contact activity (सिर्फ़ वही records जो user को दिखते हैं) */
export function RecentActivities({ items }: { items: RecentActivity[] }) {
  if (items.length === 0) {
    return (
      <p className="px-5 pt-2 pb-6 text-sm text-slate-500">
        No lead or contact activity in this period.
      </p>
    );
  }

  return (
    <ul className="max-h-[32rem] divide-y divide-slate-100 overflow-y-auto">
      {items.map((a) => {
        const Icon = a.subject_type === "lead" ? TargetIcon : ContactsIcon;
        const path =
          a.subject_type === "lead"
            ? `/leads/${a.subject_id}`
            : `/contacts/${a.subject_id}`;

        return (
          <li key={a.id} className="flex gap-3 px-5 py-3">
            <span
              className={`mt-0.5 grid size-7 shrink-0 place-items-center rounded-full ${a.subject_type === "lead" ? "bg-blue-50 text-blue-700" : "bg-emerald-50 text-emerald-700"}`}
              title={a.subject_type === "lead" ? "Lead" : "Contact"}
            >
              <Icon className="size-3.5" />
            </span>
            <div className="min-w-0 flex-1 text-sm">
              <p className="text-slate-700">
                {a.subject_name &&
                  (a.subject_id ? (
                    <Link
                      to={path}
                      className="font-medium text-slate-900 hover:text-brand-700"
                    >
                      {a.subject_name}
                    </Link>
                  ) : (
                    <span className="font-medium text-slate-900">
                      {a.subject_name}
                    </span>
                  ))}
                {a.subject_name && " · "}
                {a.description}
              </p>
              <p
                className="mt-0.5 text-xs text-slate-400"
                title={formatDateTime(a.at)}
              >
                {a.user ?? "System"} · {ago(a.at)}
              </p>
            </div>
          </li>
        );
      })}
    </ul>
  );
}
