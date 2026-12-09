import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router";
import { CampaignPill } from "@/components/campaigns/CampaignParts";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  PageHeader,
} from "@/components/ui/panel";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { buttonClass } from "@/lib/uiStyles";
import { campaignService } from "@/services/campaignService";
import type { CampaignListResponse } from "@/types/campaign";

const TABS = [
  { value: "", label: "All" },
  { value: "draft", label: "Drafts" },
  { value: "scheduled", label: "Scheduled" },
  { value: "running", label: "Sending" },
  { value: "paused", label: "Paused" },
  { value: "completed", label: "Completed" },
];

/** WhatsApp campaigns — approved template broadcasts to opted-in contacts */
export function CampaignsPage() {
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<CampaignListResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setResult(
        await campaignService.list({ status: status || undefined, page }),
      );
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [status, page]);

  useEffect(() => {
    const t = setTimeout(load, 0);
    // Sending चल रही हो तो हर 15 सेकंड ताज़ा
    const i = setInterval(load, 15000);
    return () => {
      clearTimeout(t);
      clearInterval(i);
    };
  }, [load]);

  const abilities = result?.meta.abilities;
  const counts = result?.meta.counts ?? {};

  return (
    <div className="space-y-6">
      <PageHeader
        title="Campaigns"
        description="Send Meta-approved WhatsApp templates to contacts who opted in. Unsubscribed contacts are always left out."
        actions={
          <>
            <Link to="/contacts/lists" className={buttonClass("secondary")}>
              Contact lists
            </Link>
            {abilities?.create && (
              <Link to="/campaigns/new" className={buttonClass("primary")}>
                New campaign
              </Link>
            )}
          </>
        }
      />

      <Card>
        <div
          className="flex flex-wrap gap-1 border-b border-slate-100 p-4"
          role="tablist"
        >
          {TABS.map((t) => (
            <button
              key={t.value}
              type="button"
              role="tab"
              aria-selected={status === t.value}
              onClick={() => {
                setStatus(t.value);
                setPage(1);
              }}
              className={`rounded-lg px-3 py-1.5 text-sm font-medium ${status === t.value ? "bg-brand-50 text-brand-700" : "text-slate-600 hover:bg-slate-50"}`}
            >
              {t.label}
              {t.value &&
                counts[t.value as keyof typeof counts] !== undefined && (
                  <span className="ml-1 text-xs text-slate-400">
                    {counts[t.value as keyof typeof counts]}
                  </span>
                )}
            </button>
          ))}
        </div>

        {error ? (
          <div className="p-4">
            <ErrorBlock message={error} onRetry={load} />
          </div>
        ) : !result ? (
          <LoadingBlock />
        ) : result.data.length === 0 ? (
          <div className="p-6">
            <EmptyBlock
              title="No campaigns yet"
              description="Create a campaign: pick an approved template, choose your audience and send now or later."
            />
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-3">Campaign</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Recipients</th>
                  <th className="px-4 py-3 text-right">Delivered</th>
                  <th className="px-4 py-3 text-right">Read</th>
                  <th className="px-4 py-3 text-right">Failed</th>
                  <th className="px-4 py-3">When</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {result.data.map((c) => (
                  <tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-4 py-3">
                      <Link
                        to={`/campaigns/${c.id}`}
                        className="font-medium text-slate-900 hover:text-brand-700"
                      >
                        {c.name}
                      </Link>
                      <p className="text-xs text-slate-500">
                        {c.template.name} · {c.number?.phone ?? "No number"}
                      </p>
                    </td>
                    <td className="px-4 py-3">
                      <CampaignPill status={c.status} />
                    </td>
                    <td className="px-4 py-3 text-right">
                      {c.stats.recipients}
                    </td>
                    <td className="px-4 py-3 text-right">
                      {c.stats.delivered}
                      {c.stats.delivery_rate !== null && (
                        <span className="ml-1 text-xs text-slate-400">
                          {c.stats.delivery_rate}%
                        </span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-right">{c.stats.read}</td>
                    <td className="px-4 py-3 text-right">{c.stats.failed}</td>
                    <td className="px-4 py-3 text-xs text-slate-500">
                      {formatDateTime(
                        c.completed_at ??
                          c.started_at ??
                          c.scheduled_at ??
                          c.created_at,
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {result && result.meta.last_page > 1 && (
          <div className="flex justify-end gap-2 border-t border-slate-100 p-4">
            <button
              type="button"
              className={buttonClass("secondary")}
              disabled={page <= 1}
              onClick={() => setPage((p) => p - 1)}
            >
              Previous
            </button>
            <button
              type="button"
              className={buttonClass("secondary")}
              disabled={page >= result.meta.last_page}
              onClick={() => setPage((p) => p + 1)}
            >
              Next
            </button>
          </div>
        )}
      </Card>
    </div>
  );
}
