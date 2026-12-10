import { useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router";
import {
  AlertIcon,
  CheckIcon,
  CloseIcon,
  RefreshIcon,
  SpinnerIcon,
  TrashIcon,
} from "@/components/icons";
import {
  Card,
  CardHeader,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Notice,
  PageHeader,
  Pagination,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime, formatNumber, pageInfo } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { adminOpsService } from "@/services/adminOpsService";
import type { CheckStatus, FailedJob } from "@/types/adminOps";

/**
 * Super Admin → System: health checks, error monitoring, application logs, failed queue jobs।
 * सब असली data; logs में secrets server पर ही mask होते हैं।
 */

const TABS = [
  ["overview", "Health & errors"],
  ["logs", "Logs"],
  ["jobs", "Failed jobs"],
] as const;

export function AdminSystemPage() {
  const [params, setParams] = useSearchParams();
  const tab = TABS.some(([k]) => k === params.get("tab"))
    ? params.get("tab")!
    : "overview";

  return (
    <div className="space-y-6">
      <PageHeader
        title="System"
        description="Health of the platform services, recent errors, application logs and failed background jobs."
      />
      <div
        className="inline-flex rounded-lg border border-slate-300 bg-white p-0.5"
        role="tablist"
        aria-label="System view"
      >
        {TABS.map(([key, label]) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={tab === key}
            onClick={() => setParams(key === "overview" ? {} : { tab: key })}
            className={`rounded-md px-3 py-1.5 text-sm font-medium ${tab === key ? "bg-brand-600 text-white" : "text-slate-600 hover:bg-slate-50"}`}
          >
            {label}
          </button>
        ))}
      </div>
      {tab === "logs" ? (
        <LogsView />
      ) : tab === "jobs" ? (
        <FailedJobsView />
      ) : (
        <OverviewView />
      )}
    </div>
  );
}

const CHECK_ICON: Record<
  CheckStatus,
  { icon: typeof CheckIcon; cls: string; label: string }
> = {
  ok: { icon: CheckIcon, cls: "text-emerald-600", label: "OK" },
  warning: { icon: AlertIcon, cls: "text-amber-600", label: "Warning" },
  error: { icon: CloseIcon, cls: "text-rose-600", label: "Problem" },
};

function OverviewView() {
  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.system(),
    "system",
  );

  if (loading && !data) return <LoadingBlock label="Running checks…" />;
  if (error && !data) return <ErrorBlock message={error} onRetry={reload} />;
  if (!data) return null;

  const e = data.errors;
  const tiles: [string, number, string, string?][] = [
    [
      "Log errors (24 h)",
      e.log_errors_24h,
      "ERROR and above in laravel.log",
      "/admin/system?tab=logs",
    ],
    [
      "Failed jobs",
      e.failed_jobs_total,
      `${e.failed_jobs_24h} in the last 24 h`,
      "/admin/system?tab=jobs",
    ],
    [
      "Webhook failures (24 h)",
      e.webhooks_failed_24h,
      `${e.webhooks_invalid_signature_24h} with an invalid signature`,
    ],
    [
      "WhatsApp API errors (24 h)",
      e.whatsapp_api_errors_24h,
      "Failed Meta Graph API calls",
      "/admin/whatsapp?status=attention",
    ],
    [
      "Failed payments (7 days)",
      e.payments_failed_7d,
      `${e.payments_review} payment(s) under review`,
      "/admin/payments?view=transactions",
    ],
  ];

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader
          title="Service checks"
          description={`Checked ${formatDateTime(data.generated_at)}`}
          actions={
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={reload}
              disabled={loading}
            >
              {loading ? (
                <SpinnerIcon className="size-4 animate-spin" />
              ) : (
                <RefreshIcon className="size-4" />
              )}
              Run again
            </button>
          }
        />
        <ul className="grid gap-px bg-slate-100 sm:grid-cols-2">
          {data.checks.map((c) => {
            const meta = CHECK_ICON[c.status];
            return (
              <li
                key={c.key}
                className="flex items-start gap-3 bg-white px-5 py-3 text-sm"
              >
                <meta.icon
                  className={`mt-0.5 size-4 shrink-0 ${meta.cls}`}
                  aria-hidden="true"
                />
                <div className="min-w-0">
                  <p className="font-medium text-slate-900">
                    {c.label}{" "}
                    <span className={`text-xs font-normal ${meta.cls}`}>
                      · {meta.label}
                    </span>
                  </p>
                  <p className="break-words text-slate-600">{c.detail}</p>
                </div>
              </li>
            );
          })}
        </ul>
      </Card>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        {tiles.map(([label, value, note, to]) => (
          <Card key={label} className="p-4">
            <p className="text-sm font-medium text-slate-500">{label}</p>
            <p
              className={`mt-1 text-2xl font-semibold tabular-nums ${value > 0 ? "text-rose-700" : "text-slate-900"}`}
            >
              {formatNumber(value)}
            </p>
            <p className="mt-1 text-xs text-slate-500">
              {note}
              {to && value > 0 && (
                <>
                  {" · "}
                  <Link to={to} className="text-brand-700 hover:underline">
                    View
                  </Link>
                </>
              )}
            </p>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 xl:grid-cols-2">
        <Card>
          <CardHeader
            title="Recent webhook failures"
            description="Failed processing or invalid signature"
          />
          {data.recent_webhook_failures.length === 0 ? (
            <EmptyBlock title="No webhook failures" />
          ) : (
            <ul className="divide-y divide-slate-100 text-sm">
              {data.recent_webhook_failures.map((w) => (
                <li key={w.id} className="px-5 py-3">
                  <p className="font-medium text-slate-900">
                    {w.source} · {w.event_type ?? "unknown event"}
                    {!w.signature_valid && (
                      <span className="ml-2 text-xs text-rose-700">
                        invalid signature
                      </span>
                    )}
                  </p>
                  <p className="text-xs text-slate-500">
                    {formatDateTime(w.received_at)} ·{" "}
                    {w.tenant?.name ?? "no business"} · {w.attempts} attempt(s)
                  </p>
                  {w.error && (
                    <p className="mt-1 break-words text-xs text-rose-700">
                      {w.error}
                    </p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Card>
        <Card>
          <CardHeader title="Recent WhatsApp API errors" />
          {data.recent_api_errors.length === 0 ? (
            <EmptyBlock title="No API errors" />
          ) : (
            <ul className="divide-y divide-slate-100 text-sm">
              {data.recent_api_errors.map((l) => (
                <li key={l.id} className="px-5 py-3">
                  <p className="font-medium text-slate-900">
                    {l.operation ?? "call"} · HTTP {l.http_status ?? "—"}
                    {l.error_code && (
                      <span className="text-slate-500">
                        {" "}
                        · code {l.error_code}
                      </span>
                    )}
                  </p>
                  <p className="text-xs text-slate-500">
                    {formatDateTime(l.created_at)} · {l.tenant?.name ?? "—"} ·{" "}
                    {l.error_kind ?? "error"}
                  </p>
                  {l.error_message && (
                    <p className="mt-1 break-words text-xs text-rose-700">
                      {l.error_message}
                    </p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
    </div>
  );
}

const LEVEL_STYLE: Record<string, string> = {
  emergency: "bg-rose-100 text-rose-800",
  alert: "bg-rose-100 text-rose-800",
  critical: "bg-rose-100 text-rose-800",
  error: "bg-rose-50 text-rose-700",
  warning: "bg-amber-50 text-amber-800",
  notice: "bg-sky-50 text-sky-700",
  info: "bg-slate-100 text-slate-700",
  debug: "bg-slate-100 text-slate-600",
};

function LogsView() {
  const [level, setLevel] = useState("warning");
  const [search, setSearch] = useState("");
  const [draft, setDraft] = useState("");
  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.logs({ level, search }),
    `${level}|${search}`,
  );

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setSearch(draft.trim());
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Minimum level"
          value={level}
          onChange={(e) => setLevel(e.target.value)}
          className={selectClass}
        >
          <option value="error">Errors and above</option>
          <option value="warning">Warnings and above</option>
          <option value="info">Info and above</option>
          <option value="debug">Everything</option>
        </select>
        <form onSubmit={submit}>
          <input
            type="search"
            aria-label="Search log messages"
            placeholder="Search messages"
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
            className={`${inputClass(false)} w-64`}
          />
        </form>
        <button
          type="button"
          className={buttonClass("secondary")}
          onClick={reload}
          disabled={loading}
        >
          {loading ? (
            <SpinnerIcon className="size-4 animate-spin" />
          ) : (
            <RefreshIcon className="size-4" />
          )}
          Refresh
        </button>
        {data?.meta.file && (
          <span className="text-xs text-slate-500">
            {data.meta.file} · {(data.meta.size / 1024 ** 2).toFixed(1)} MB
            {data.meta.truncated &&
              ` · showing the last ${(data.meta.scanned_bytes / 1024 ** 2).toFixed(1)} MB`}
          </span>
        )}
      </div>
      <p className="text-xs text-slate-500">
        Tokens, passwords and keys are hidden before logs are shown. The newest
        100 matching entries are listed.
      </p>
      <Card>
        {loading && !data ? (
          <LoadingBlock />
        ) : error && !data ? (
          <ErrorBlock message={error} onRetry={reload} />
        ) : !data || data.data.length === 0 ? (
          <EmptyBlock
            title="No log entries"
            description="Nothing at this level in the recent log."
          />
        ) : (
          <ul className="divide-y divide-slate-100">
            {data.data.map((entry, i) => (
              <li key={`${entry.time}-${i}`} className="px-5 py-3 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                  <span
                    className={`rounded px-1.5 py-0.5 text-xs font-medium uppercase ${LEVEL_STYLE[entry.level] ?? LEVEL_STYLE.info}`}
                  >
                    {entry.level}
                  </span>
                  <span className="text-xs text-slate-500">
                    {formatDateTime(entry.time)}
                  </span>
                </div>
                <p className="mt-1 break-words font-mono text-xs text-slate-800">
                  {entry.message}
                </p>
                {entry.trace && (
                  <details className="mt-1">
                    <summary className="cursor-pointer text-xs text-slate-500">
                      Stack trace
                    </summary>
                    <pre className="mt-1 overflow-x-auto rounded bg-slate-50 p-2 text-[11px] text-slate-700">
                      {entry.trace}
                    </pre>
                  </details>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}

function FailedJobsView() {
  const [page, setPage] = useState(1);
  const [busy, setBusy] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.failedJobs(page),
    `jobs|${page}`,
  );

  const act = async (job: FailedJob, kind: "retry" | "delete") => {
    if (
      kind === "delete" &&
      !window.confirm(
        `Remove the failed ${job.job} job? It will not run again.`,
      )
    )
      return;
    setBusy(`${kind}:${job.id}`);
    setNotice(null);
    try {
      const msg =
        kind === "retry"
          ? await adminOpsService.retryJob(job.id)
          : await adminOpsService.deleteJob(job.id);
      setNotice({ tone: "success", text: msg });
      reload();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setBusy(null);
    }
  };

  const info = data ? pageInfo(data) : null;

  return (
    <div className="space-y-4">
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}
      <p className="text-sm text-slate-600">
        Background jobs that failed after all retries. Retry sends the job back
        to the queue; it runs only if a queue worker is running.
      </p>
      <Card>
        {loading && !data ? (
          <LoadingBlock />
        ) : error && !data ? (
          <ErrorBlock message={error} onRetry={reload} />
        ) : !data || data.data.length === 0 ? (
          <EmptyBlock
            title="No failed jobs"
            description="All background jobs finished."
          />
        ) : (
          <ul className="divide-y divide-slate-100">
            {data.data.map((job) => (
              <li
                key={job.id}
                className="flex flex-wrap items-start justify-between gap-3 px-5 py-3 text-sm"
              >
                <div className="min-w-0 flex-1">
                  <p className="font-medium text-slate-900">
                    {job.job}{" "}
                    <span className="text-xs font-normal text-slate-500">
                      · {job.queue} · {formatDateTime(job.failed_at)}
                    </span>
                  </p>
                  <p className="mt-1 break-words font-mono text-xs text-rose-700">
                    {job.exception}
                  </p>
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    className={buttonClass("secondary")}
                    onClick={() => void act(job, "retry")}
                    disabled={busy !== null}
                  >
                    {busy === `retry:${job.id}` ? (
                      <SpinnerIcon className="size-4 animate-spin" />
                    ) : (
                      <RefreshIcon className="size-4" />
                    )}
                    Retry
                  </button>
                  <button
                    type="button"
                    className={buttonClass("secondary")}
                    onClick={() => void act(job, "delete")}
                    disabled={busy !== null}
                  >
                    {busy === `delete:${job.id}` ? (
                      <SpinnerIcon className="size-4 animate-spin" />
                    ) : (
                      <TrashIcon className="size-4" />
                    )}
                    Remove
                  </button>
                </div>
              </li>
            ))}
          </ul>
        )}
        {info && info.lastPage > 1 && <Pagination {...info} onPage={setPage} />}
      </Card>
    </div>
  );
}
