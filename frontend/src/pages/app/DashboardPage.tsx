import {
  Suspense,
  lazy,
  useMemo,
  useState,
  type ComponentType,
  type ReactNode,
  type SVGProps,
} from "react";
import { Link, useSearchParams } from "react-router";
import { FollowUpReminders } from "@/components/dashboard/FollowUpReminders";
import { RecentActivities } from "@/components/dashboard/RecentActivities";
import { Card, CardHeader, ErrorBlock } from "@/components/ui/panel";
import {
  CalendarIcon,
  ChatBubbleIcon,
  ClockIcon,
  ContactsIcon,
  InboxIcon,
  RefreshIcon,
  SparkIcon,
  TargetIcon,
  TrendDownIcon,
  TrendUpIcon,
  TrophyIcon,
} from "@/components/icons";
import { useApiData } from "@/hooks/useApiData";
import { useAuth } from "@/hooks/useAuth";
import {
  RANGE_PRESETS,
  formatRange,
  presetRange,
  todayIn,
  type RangePreset,
} from "@/lib/dateRange";
import { formatMoney, formatNumber } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { dashboardService } from "@/services/dashboardService";
import type {
  AgentPerformanceRow,
  Comparison,
  DashboardData,
  MessageStats,
} from "@/types/dashboard";

// Charts (Recharts) अलग chunk में — पहला page load हल्का रहे
const charts = () => import("@/components/dashboard/DashboardCharts");
const LeadsTrendChart = lazy(() =>
  charts().then((m) => ({ default: m.LeadsTrendChart })),
);
const MessagesTrendChart = lazy(() =>
  charts().then((m) => ({ default: m.MessagesTrendChart })),
);
const LeadSourceChart = lazy(() =>
  charts().then((m) => ({ default: m.LeadSourceChart })),
);

type Icon = ComponentType<SVGProps<SVGSVGElement>>;

const SOURCE_LABELS: Record<string, string> = {
  whatsapp: "WhatsApp",
  website: "Website",
  facebook_ads: "Facebook",
  instagram: "Instagram",
  google_ads: "Google Ads",
  youtube: "YouTube",
  import: "Import",
  api: "API",
  manual: "Manual",
  other: "Other",
  unknown: "No source",
};

/**
 * /dashboard — customer dashboard। हर widget GET /api/v1/dashboard (current workspace का असली data)।
 * Date filter URL में (?range=30d या ?from=&to=) — refresh / share करने पर वही अवधि।
 */
export function DashboardPage() {
  const { session } = useAuth();
  const timezone = session?.tenant?.timezone ?? "UTC";
  const [params, setParams] = useSearchParams();

  const preset =
    (params.get("range") as RangePreset | null) ??
    (params.get("from") ? "custom" : "30d");
  const { from, to } = useMemo(() => {
    if (preset === "custom" && params.get("from") && params.get("to")) {
      return { from: params.get("from")!, to: params.get("to")! };
    }
    return presetRange(preset === "custom" ? "30d" : preset, timezone);
  }, [preset, params, timezone]);

  const { data, error, loading, reload } = useApiData(
    () => dashboardService.get(from, to),
    `${from}|${to}`,
  );

  const firstName = session?.user.name.split(" ")[0] ?? "";

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900">
            Welcome back, {firstName}
          </h1>
          <p className="mt-1 text-sm text-slate-500">
            {formatRange(from, to)}
            {data &&
              data.range.days > 1 &&
              ` · compared with the previous ${data.range.days} days`}
          </p>
        </div>
        <DateFilter
          preset={preset}
          from={from}
          to={to}
          max={todayIn(timezone)}
          loading={loading}
          onPreset={(value) => setParams({ range: value }, { replace: true })}
          onCustom={(f, t) => setParams({ from: f, to: t }, { replace: true })}
          onRefresh={reload}
        />
      </div>

      {error && !data ? (
        <Card>
          <ErrorBlock message={error} onRetry={reload} />
        </Card>
      ) : !data ? (
        <DashboardSkeleton />
      ) : (
        <div
          className={`space-y-6 transition-opacity ${loading ? "opacity-60" : ""}`}
          aria-busy={loading}
        >
          {error && (
            <p className="rounded-lg bg-rose-50 px-4 py-2 text-sm text-rose-700 ring-1 ring-rose-200">
              {error}
            </p>
          )}
          <Widgets data={data} />
        </div>
      )}
    </div>
  );
}

/* ---------------------------------------------------------------- Date filter */

function DateFilter({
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

/* ---------------------------------------------------------------- Widgets */

function Widgets({ data }: { data: DashboardData }) {
  const { leads, sources, conversations, contacts, messages } = data;
  const pending = data.pending_follow_ups;
  const noLeadsEver = leads !== null && leads.total === 0;

  return (
    <>
      {noLeadsEver && (
        <Card className="flex flex-col items-start gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-start gap-3">
            <span className="grid size-10 shrink-0 place-items-center rounded-lg bg-brand-50 text-brand-700">
              <SparkIcon className="size-5" />
            </span>
            <div>
              <p className="text-sm font-semibold text-slate-900">
                Your dashboard is ready
              </p>
              <p className="text-sm text-slate-500">
                Numbers appear here as soon as leads and WhatsApp conversations
                come in. Connect a WhatsApp number to get started.
              </p>
            </div>
          </div>
          <Link to="/integrations" className={buttonClass("primary")}>
            Connect WhatsApp
          </Link>
        </Card>
      )}

      {data.follow_ups && <FollowUpReminders data={data.follow_ups} />}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Metric
          label="Total leads"
          icon={TargetIcon}
          tone="brand"
          locked={!leads}
          value={leads?.total}
          note={
            leads
              ? `${formatNumber(leads.open)} open in pipeline · all time`
              : undefined
          }
        />
        <Metric
          label="New leads"
          icon={SparkIcon}
          tone="blue"
          locked={!leads}
          comparison={leads?.new}
          days={data.range.days}
        />
        <Metric
          label="Converted leads"
          icon={TrophyIcon}
          tone="amber"
          locked={!leads}
          comparison={leads?.converted}
          days={data.range.days}
          note={
            leads
              ? `${leads.conversion_rate === null ? "—" : `${leads.conversion_rate}%`} conversion · ${formatMoney(leads.won_value, "INR")} converted`
              : undefined
          }
        />
        <Metric
          label="Total contacts"
          icon={ContactsIcon}
          tone="indigo"
          locked={!contacts}
          value={contacts?.total}
          note={
            contacts ? (
              <>
                {formatNumber(contacts.new.value)} new this period ·{" "}
                {formatNumber(contacts.opted_in)} opted in
              </>
            ) : undefined
          }
        />
        <Metric
          label="Pending follow-ups"
          icon={ClockIcon}
          tone={pending && pending.overdue > 0 ? "rose" : "sky"}
          locked={!pending}
          value={pending?.total}
          note={
            pending
              ? `${formatNumber(pending.overdue)} overdue${pending.leads !== null ? ` · ${formatNumber(pending.leads)} leads` : ""}${pending.tasks !== null ? ` · ${formatNumber(pending.tasks)} tasks` : ""}${pending.scope === "mine" ? " · yours" : " · whole team"}`
              : undefined
          }
        />
        <Metric
          label="WhatsApp messages sent"
          icon={ChatBubbleIcon}
          tone="emerald"
          locked={!messages}
          comparison={messages?.outbound}
          days={data.range.days}
          note={
            messages
              ? `${messages.delivery_rate === null ? "—" : `${messages.delivery_rate}%`} delivered · ${formatNumber(messages.failed)} failed`
              : undefined
          }
        />
        <Metric
          label="WhatsApp messages received"
          icon={InboxIcon}
          tone="blue"
          locked={!messages}
          comparison={messages?.received}
          days={data.range.days}
          note={
            messages?.received && conversations?.scope === "assigned"
              ? "your chats"
              : undefined
          }
        />
        <Metric
          label="WhatsApp conversations"
          icon={InboxIcon}
          tone="emerald"
          locked={!conversations}
          comparison={conversations ?? undefined}
          days={data.range.days}
          note={
            conversations
              ? `${formatNumber(conversations.open)} open${conversations.unassigned !== null ? ` · ${formatNumber(conversations.unassigned)} unassigned` : ""}${
                  conversations.scope === "assigned" ? " · assigned to you" : ""
                }`
              : undefined
          }
        />
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader
            title="Leads over time"
            description={
              data.trend?.bucket === "week"
                ? "New and converted leads per week"
                : "New and converted leads per day"
            }
          />
          {!data.trend ? (
            <NoAccess />
          ) : data.trend.points.every(
              (p) => p.leads === 0 && p.converted === 0,
            ) ? (
            <Empty
              title="No leads in this period"
              description="Try a longer date range."
            />
          ) : (
            <Suspense fallback={<ChartLoading />}>
              <LeadsTrendChart
                points={data.trend.points}
                bucket={data.trend.bucket}
              />
            </Suspense>
          )}
        </Card>

        <Card>
          <CardHeader
            title="Lead sources"
            description="Where this period's leads came from"
          />
          {!sources ? (
            <NoAccess />
          ) : sources.breakdown.length === 0 ? (
            <Empty title="No leads in this period" />
          ) : (
            <Suspense fallback={<ChartLoading />}>
              <LeadSourceChart
                rows={sources.breakdown.map((r) => ({
                  label: SOURCE_LABELS[r.type] ?? r.type,
                  count: r.count,
                }))}
              />
            </Suspense>
          )}
        </Card>
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader
            title="WhatsApp messages"
            description={`${messages?.trend.bucket === "week" ? "Sent and received per week" : "Sent and received per day"}${conversations?.scope === "assigned" ? " · your chats only" : ""}`}
          />
          {!messages ? (
            <NoAccess />
          ) : messages.trend.points.every(
              (p) => p.sent === 0 && p.received === 0,
            ) ? (
            <Empty
              title="No WhatsApp messages in this period"
              description="Messages appear here once your WhatsApp number is sending and receiving."
            />
          ) : (
            <Suspense fallback={<ChartLoading />}>
              <MessagesTrendChart
                points={messages.trend.points}
                bucket={messages.trend.bucket}
              />
            </Suspense>
          )}
        </Card>

        <Card>
          <CardHeader
            title="Delivery report"
            description="Messages you sent in this period, from WhatsApp delivery reports"
          />
          {messages ? <DeliveryReport stats={messages} /> : <NoAccess />}
        </Card>
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader
            title="Agent performance"
            description={`${formatRange(data.range.from, data.range.to)} · conversations created and leads assigned in this period`}
          />
          {data.agents === null ? (
            <NoAccess message="Agent performance is visible to owners, admins and managers." />
          ) : data.agents.length === 0 ? (
            <Empty
              title="No agents yet"
              description="Invite your team and give them an inbox profile to see their performance here."
            />
          ) : (
            <AgentTable rows={data.agents} />
          )}
        </Card>

        <Card>
          <CardHeader
            title="Recent activity"
            description="Latest lead and contact updates in this period"
          />
          {data.activities ? (
            <RecentActivities items={data.activities} />
          ) : (
            <NoAccess />
          )}
        </Card>
      </div>
    </>
  );
}

/** Delivery funnel — हर संख्या messages table के असली status से; कोई अनुमान नहीं */
function DeliveryReport({ stats }: { stats: MessageStats }) {
  const total = stats.outbound.value;
  const rows = [
    { label: "Accepted by WhatsApp", value: stats.sent, hint: null },
    {
      label: "Delivered",
      value: stats.delivered,
      hint: stats.delivery_rate === null ? null : `${stats.delivery_rate}%`,
    },
    {
      label: "Read",
      value: stats.read,
      hint:
        stats.read_rate === null ? null : `${stats.read_rate}% of delivered`,
    },
    { label: "Failed", value: stats.failed, hint: null },
    { label: "Waiting to send", value: stats.pending, hint: null },
  ];

  if (total === 0) return <Empty title="Nothing sent in this period" />;

  return (
    <div className="space-y-4 p-5">
      <ul className="space-y-3">
        {rows.map((r) => (
          <li key={r.label}>
            <div className="flex justify-between gap-2 text-sm">
              <span className="font-medium text-slate-700">{r.label}</span>
              <span className="text-slate-500 tabular-nums">
                {formatNumber(r.value)}
                {r.hint && ` · ${r.hint}`}
              </span>
            </div>
            <div className="mt-1.5 h-1.5 rounded-full bg-slate-100">
              <div
                className={`h-1.5 rounded-full ${r.label === "Failed" ? "bg-rose-500" : r.label === "Waiting to send" ? "bg-slate-400" : "bg-brand-600"}`}
                style={{ width: `${(r.value / total) * 100}%` }}
              />
            </div>
          </li>
        ))}
      </ul>
      <p className="border-t border-slate-100 pt-3 text-xs text-slate-500">
        {formatNumber(stats.templates)} template messages ·{" "}
        {formatNumber(stats.campaign)} from campaigns
      </p>
    </div>
  );
}

function ChartLoading() {
  return (
    <div
      className="m-5 h-48 animate-pulse rounded-lg bg-slate-50"
      aria-label="Loading chart"
    />
  );
}

const TONES = {
  brand: "bg-brand-50 text-brand-700",
  blue: "bg-blue-50 text-blue-700",
  emerald: "bg-emerald-50 text-emerald-700",
  amber: "bg-amber-50 text-amber-700",
  indigo: "bg-indigo-50 text-indigo-700",
  pink: "bg-pink-50 text-pink-700",
  sky: "bg-sky-50 text-sky-700",
  rose: "bg-rose-50 text-rose-700",
} as const;

function Metric({
  label,
  icon: IconComponent,
  tone,
  value,
  comparison,
  days,
  note,
  locked,
}: {
  label: string;
  icon: Icon;
  tone: keyof typeof TONES;
  value?: number;
  comparison?: Comparison;
  days?: number;
  note?: ReactNode;
  locked: boolean;
}) {
  const shown = comparison ? comparison.value : value;

  return (
    <Card className="p-5">
      <div className="flex items-start justify-between gap-3">
        <p className="text-sm font-medium text-slate-500">{label}</p>
        <span
          className={`grid size-9 shrink-0 place-items-center rounded-lg ${TONES[tone]}`}
        >
          <IconComponent className="size-4.5" />
        </span>
      </div>
      {locked ? (
        <p className="mt-3 text-sm text-slate-400">No access</p>
      ) : (
        <>
          <p className="mt-2 text-3xl font-semibold tracking-tight text-slate-900 tabular-nums">
            {formatNumber(shown)}
          </p>
          <div className="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500">
            {comparison && <Change comparison={comparison} days={days} />}
            {note && <span>{note}</span>}
          </div>
        </>
      )}
    </Card>
  );
}

function Change({
  comparison,
  days,
}: {
  comparison: Comparison;
  days?: number;
}) {
  const { value, previous } = comparison;
  const title = `Previous ${days ?? ""} days: ${formatNumber(previous)}`;

  if (previous === 0) {
    return (
      <span title={title} className="text-slate-400">
        {value === 0 ? "No change" : "New this period"}
      </span>
    );
  }

  const pct = Math.round(((value - previous) / previous) * 100);
  const up = pct > 0;
  const flat = pct === 0;

  return (
    <span
      title={title}
      className={`inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 font-medium ${
        flat
          ? "bg-slate-100 text-slate-600"
          : up
            ? "bg-emerald-50 text-emerald-700"
            : "bg-rose-50 text-rose-700"
      }`}
    >
      {!flat &&
        (up ? (
          <TrendUpIcon className="size-3.5" />
        ) : (
          <TrendDownIcon className="size-3.5" />
        ))}
      {flat ? "0%" : `${up ? "+" : ""}${pct}%`}
    </span>
  );
}

function formatDuration(seconds: number | null): string {
  if (seconds === null) return "—";
  if (seconds < 60) return `${seconds}s`;
  if (seconds < 3600) return `${Math.round(seconds / 60)}m`;
  const h = Math.floor(seconds / 3600);
  const m = Math.round((seconds % 3600) / 60);
  return m ? `${h}h ${m}m` : `${h}h`;
}

const AVAILABILITY: Record<string, string> = {
  online: "bg-emerald-500",
  away: "bg-amber-400",
  offline: "bg-slate-300",
};

function AgentTable({ rows }: { rows: AgentPerformanceRow[] }) {
  const maxResolved = Math.max(1, ...rows.map((r) => r.resolved));

  return (
    <div className="overflow-x-auto">
      <table className="min-w-full divide-y divide-slate-100 text-sm">
        <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
          <tr>
            <th className="px-5 py-3">Agent</th>
            <th className="px-5 py-3 text-right">Conversations</th>
            <th className="px-5 py-3">Resolved</th>
            <th className="hidden px-5 py-3 text-right xl:table-cell">
              Avg. first response
            </th>
            <th className="hidden px-5 py-3 text-right lg:table-cell">Leads</th>
            <th className="px-5 py-3 text-right">Converted</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((a) => (
            <tr key={a.id ?? a.name} className="hover:bg-slate-50">
              <td className="px-5 py-3">
                <div className="flex items-center gap-3">
                  <span className="relative grid size-8 shrink-0 place-items-center rounded-full bg-slate-100 text-xs font-semibold text-slate-700">
                    {a.name.charAt(0).toUpperCase()}
                    <span
                      className={`absolute -right-0.5 -bottom-0.5 size-2.5 rounded-full ring-2 ring-white ${AVAILABILITY[a.availability ?? "offline"]}`}
                      title={a.availability ?? "offline"}
                    />
                  </span>
                  <div className="min-w-0">
                    <p className="truncate font-medium text-slate-900">
                      {a.name}
                    </p>
                    <p className="truncate text-xs text-slate-500">{a.email}</p>
                  </div>
                </div>
              </td>
              <td className="px-5 py-3 text-right tabular-nums">
                {formatNumber(a.conversations)}
              </td>
              <td className="px-5 py-3">
                <div className="flex items-center gap-2">
                  <span className="w-8 text-right tabular-nums">
                    {formatNumber(a.resolved)}
                  </span>
                  <div className="hidden h-1.5 w-24 rounded-full bg-slate-100 xl:block">
                    <div
                      className="h-1.5 rounded-full bg-emerald-500"
                      style={{ width: `${(a.resolved / maxResolved) * 100}%` }}
                    />
                  </div>
                </div>
              </td>
              <td className="hidden px-5 py-3 text-right tabular-nums xl:table-cell">
                {formatDuration(a.avg_first_response_seconds)}
              </td>
              <td className="hidden px-5 py-3 text-right tabular-nums lg:table-cell">
                {formatNumber(a.leads)}
              </td>
              <td className="px-5 py-3 text-right font-medium text-slate-900 tabular-nums">
                {formatNumber(a.won)}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Empty({
  title,
  description,
}: {
  title: string;
  description?: string;
}) {
  return (
    <div className="px-6 py-12 text-center">
      <p className="text-sm font-medium text-slate-900">{title}</p>
      {description && (
        <p className="mt-1 text-sm text-slate-500">{description}</p>
      )}
    </div>
  );
}

function NoAccess({
  message = "Your role does not have access to this data.",
}: {
  message?: string;
}) {
  return (
    <p className="px-6 py-12 text-center text-sm text-slate-500">{message}</p>
  );
}

/** पहली बार load — असली layout जैसा skeleton (layout shift नहीं) */
function DashboardSkeleton() {
  return (
    <div className="space-y-6" role="status" aria-label="Loading dashboard">
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {Array.from({ length: 8 }, (_, i) => (
          <Card key={i} className="h-[132px] animate-pulse p-5">
            <div className="h-4 w-24 rounded bg-slate-100" />
            <div className="mt-4 h-8 w-16 rounded bg-slate-100" />
            <div className="mt-3 h-3 w-32 rounded bg-slate-100" />
          </Card>
        ))}
      </div>
      <div className="grid gap-6 lg:grid-cols-3">
        <Card className="h-72 animate-pulse lg:col-span-2">{null}</Card>
        <Card className="h-72 animate-pulse">{null}</Card>
      </div>
      <Card className="h-56 animate-pulse">{null}</Card>
    </div>
  );
}
