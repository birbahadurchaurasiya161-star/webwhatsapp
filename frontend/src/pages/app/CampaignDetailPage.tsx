import { useCallback, useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router";
import { CampaignPill, Stat } from "@/components/campaigns/CampaignParts";
import { AlertIcon } from "@/components/icons";
import {
  Card,
  ErrorBlock,
  LoadingBlock,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { campaignService } from "@/services/campaignService";
import type { CampaignDetail, PagedRecipients } from "@/types/campaign";

const RECIPIENT_FILTERS = [
  ["", "Everyone"],
  ["pending", "Waiting"],
  ["queued", "Sending"],
  ["sent", "Sent"],
  ["delivered", "Delivered"],
  ["read", "Read"],
  ["replied", "Replied"],
  ["failed", "Failed"],
  ["skipped", "Left out"],
] as const;

/** Campaign report: stats, pause / resume, reasons, recipients */
export function CampaignDetailPage() {
  const { id = "" } = useParams();
  const navigate = useNavigate();
  const [c, setC] = useState<CampaignDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [busy, setBusy] = useState(false);
  const [filter, setFilter] = useState("");
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState<PagedRecipients | null>(null);

  const load = useCallback(async () => {
    try {
      const [detail, recipients] = await Promise.all([
        campaignService.get(id),
        campaignService.recipients(id, { status: filter || undefined, page }),
      ]);
      setC(detail);
      setRows(recipients);
      setError(null);
    } catch (e) {
      setError(getErrorMessage(e));
    }
  }, [id, filter, page]);

  useEffect(() => {
    const t = setTimeout(load, 0);
    const i = setInterval(load, 10000); // sending चल रही हो तो live report
    return () => {
      clearTimeout(t);
      clearInterval(i);
    };
  }, [load]);

  async function act(
    action: "pause" | "resume" | "cancel" | "unschedule" | "delete",
  ) {
    if (
      action === "cancel" &&
      !window.confirm(
        "Cancel this campaign? Messages not yet sent will not be sent.",
      )
    )
      return;
    if (action === "delete" && !window.confirm("Delete this campaign?")) return;
    setBusy(true);
    setNotice(null);
    try {
      if (action === "delete") {
        await campaignService.remove(id);
        navigate("/campaigns");
        return;
      }
      await campaignService.act(id, action);
      if (action === "unschedule") {
        navigate(`/campaigns/${id}/edit`);
        return;
      }
      await load();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setBusy(false);
    }
  }

  if (error && !c) return <ErrorBlock message={error} onRetry={load} />;
  if (!c) return <LoadingBlock />;

  const s = c.stats;
  const can = c.abilities;
  const notStarted = !c.started_at;

  return (
    <div className="space-y-6">
      <PageHeader
        title={c.name}
        description={`${c.template.name} (${c.template.language}${c.template.category ? `, ${c.template.category.toLowerCase()}` : ""}) · from ${c.number?.phone ?? "—"}`}
        actions={
          <>
            <Link to="/campaigns" className={buttonClass("secondary")}>
              All campaigns
            </Link>
            {can.create && c.status === "draft" && (
              <Link
                to={`/campaigns/${c.id}/edit`}
                className={buttonClass("primary")}
              >
                Edit & send
              </Link>
            )}
            {can.send &&
              (c.status === "running" || c.status === "scheduled") && (
                <button
                  type="button"
                  className={buttonClass("secondary")}
                  disabled={busy}
                  onClick={() => act("pause")}
                >
                  Pause
                </button>
              )}
            {can.send && c.status === "paused" && (
              <button
                type="button"
                className={buttonClass("primary")}
                disabled={busy}
                onClick={() => act("resume")}
              >
                Resume
              </button>
            )}
            {can.send &&
              (c.status === "scheduled" ||
                (c.status === "paused" && notStarted)) && (
                <button
                  type="button"
                  className={buttonClass("secondary")}
                  disabled={busy}
                  onClick={() => act("unschedule")}
                >
                  Back to draft
                </button>
              )}
            {can.send &&
              ["scheduled", "running", "paused"].includes(c.status) && (
                <button
                  type="button"
                  className="rounded-lg px-3 py-2 text-sm text-rose-600 hover:bg-rose-50"
                  disabled={busy}
                  onClick={() => act("cancel")}
                >
                  Cancel
                </button>
              )}
            {can.create &&
              ["draft", "completed", "canceled", "failed"].includes(
                c.status,
              ) && (
                <button
                  type="button"
                  className="rounded-lg px-3 py-2 text-sm text-rose-600 hover:bg-rose-50"
                  disabled={busy}
                  onClick={() => act("delete")}
                >
                  Delete
                </button>
              )}
          </>
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <Card className="space-y-4 p-5">
        <div className="flex flex-wrap items-center gap-3 text-sm text-slate-600">
          <CampaignPill status={c.status} />
          {c.status === "scheduled" && (
            <span>Starts {formatDateTime(c.scheduled_at)}</span>
          )}
          {c.started_at && <span>Started {formatDateTime(c.started_at)}</span>}
          {c.completed_at && (
            <span>· Finished {formatDateTime(c.completed_at)}</span>
          )}
          {c.status === "running" && (
            <span>
              · {c.report.pending} waiting, {c.report.sending} sending ·{" "}
              {c.rate_per_minute}/min
            </span>
          )}
        </div>
        {c.status === "paused" && c.pause_reason && (
          <p className="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
            <AlertIcon className="mt-0.5 size-4 shrink-0" />
            {c.pause_reason}
          </p>
        )}
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
          <Stat label="Recipients" value={s.recipients} />
          <Stat label="Sent" value={s.sent} />
          <Stat
            label="Delivered"
            value={s.delivered}
            hint={s.delivery_rate !== null ? `${s.delivery_rate}%` : null}
          />
          <Stat
            label="Read"
            value={s.read}
            hint={s.read_rate !== null ? `${s.read_rate}% of delivered` : null}
          />
          <Stat label="Replied" value={s.replied} />
          <Stat label="Failed" value={s.failed} />
          <Stat label="Left out" value={s.skipped} />
        </div>
        <p className="text-xs text-slate-400">
          Sent, delivered and read come only from WhatsApp’s delivery reports.
          “Left out” contacts were not eligible (no opt-in, unsubscribed, …) and
          were never messaged.
        </p>
      </Card>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card className="p-5 text-sm">
          <h2 className="mb-2 font-semibold text-slate-900">
            Why contacts were left out
          </h2>
          {Object.keys(c.report.skipped_by_reason).length === 0 ? (
            <p className="text-slate-500">
              Nobody was left out{notStarted ? " yet" : ""}.
            </p>
          ) : (
            Object.entries(c.report.skipped_by_reason).map(([k, n]) => (
              <p
                key={k}
                className="flex justify-between gap-2 py-0.5 text-slate-600"
              >
                <span>{c.report.reasons[k] ?? k}</span>
                <span className="font-medium">{n}</span>
              </p>
            ))
          )}
        </Card>
        <Card className="p-5 text-sm">
          <h2 className="mb-2 font-semibold text-slate-900">
            Delivery errors from WhatsApp
          </h2>
          {c.report.errors.length === 0 ? (
            <p className="text-slate-500">No failed messages.</p>
          ) : (
            c.report.errors.map((e, i) => (
              <p
                key={i}
                className="flex justify-between gap-3 py-0.5 text-slate-600"
              >
                <span>
                  {e.message ?? "Failed"}
                  {e.code && (
                    <span className="ml-1 text-xs text-slate-400">
                      ({e.code})
                    </span>
                  )}
                </span>
                <span className="font-medium">{e.count}</span>
              </p>
            ))
          )}
        </Card>
      </div>

      <Card>
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 p-4">
          <h2 className="font-semibold text-slate-900">Recipients</h2>
          <select
            aria-label="Filter recipients"
            className={selectClass}
            value={filter}
            onChange={(e) => {
              setFilter(e.target.value);
              setPage(1);
            }}
          >
            {RECIPIENT_FILTERS.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </div>
        {!rows || rows.data.length === 0 ? (
          <p className="p-6 text-center text-sm text-slate-500">
            {notStarted
              ? "Recipients are picked when the campaign starts."
              : "No recipients here."}
          </p>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-3">Contact</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3">Details</th>
                  <th className="px-4 py-3">Updated</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.data.map((r) => (
                  <tr key={r.id}>
                    <td className="px-4 py-2">
                      <p className="font-medium text-slate-800">
                        {r.contact?.name ||
                          r.contact?.phone ||
                          "Deleted contact"}
                      </p>
                      {r.contact?.name && (
                        <p className="text-xs text-slate-500">
                          {r.contact.phone}
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-2">
                      <CampaignPill status={r.status} />
                      {r.replied_at && (
                        <span className="ml-1 text-xs text-emerald-700">
                          replied
                        </span>
                      )}
                    </td>
                    <td className="px-4 py-2 text-xs text-slate-500">
                      {r.status === "skipped" &&
                        (c.report.reasons[r.skip_reason ?? ""] ??
                          r.skip_reason)}
                      {r.status === "failed" && (
                        <>
                          {r.error_message}
                          {r.error_code && ` (${r.error_code})`}
                        </>
                      )}
                    </td>
                    <td className="px-4 py-2 text-xs text-slate-500">
                      {formatDateTime(
                        r.replied_at ??
                          r.read_at ??
                          r.delivered_at ??
                          r.sent_at ??
                          r.failed_at,
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {rows && rows.meta.last_page > 1 && (
          <div className="flex items-center justify-between border-t border-slate-100 p-4 text-sm text-slate-500">
            <span>
              Page {rows.meta.current_page} of {rows.meta.last_page} ·{" "}
              {rows.meta.total}
            </span>
            <div className="flex gap-2">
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
                disabled={page >= rows.meta.last_page}
                onClick={() => setPage((p) => p + 1)}
              >
                Next
              </button>
            </div>
          </div>
        )}
      </Card>
    </div>
  );
}
