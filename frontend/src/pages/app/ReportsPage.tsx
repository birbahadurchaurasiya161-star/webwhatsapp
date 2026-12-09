import {
  Fragment,
  Suspense,
  lazy,
  useMemo,
  useState,
  type ReactNode,
} from "react";
import { Link, useSearchParams } from "react-router";
import { AlertIcon, DownloadIcon, SpinnerIcon } from "@/components/icons";
import { DateRangeFilter } from "@/components/ui/DateRangeFilter";
import {
  Card,
  CardHeader,
  ErrorBlock,
  LoadingBlock,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { useAuth } from "@/hooks/useAuth";
import { getErrorMessage } from "@/lib/api";
import {
  formatRange,
  presetRange,
  todayIn,
  type RangePreset,
} from "@/lib/dateRange";
import { formatDate, formatMoney, formatNumber } from "@/lib/format";
import { buttonClass } from "@/lib/uiStyles";
import { reportService } from "@/services/reportService";
import type {
  CampaignLeadRow,
  Channel,
  MarketingReport,
  Metrics,
  NamedMetrics,
} from "@/types/marketingReport";

// Charts (Recharts) अलग chunk में
const charts = () => import("@/components/reports/ReportCharts");
const ChannelComparisonChart = lazy(() =>
  charts().then((m) => ({ default: m.ChannelComparisonChart })),
);
const DailyChannelChart = lazy(() =>
  charts().then((m) => ({ default: m.DailyChannelChart })),
);

const CHANNEL_LABELS: Record<Channel, string> = {
  facebook: "Facebook",
  instagram: "Instagram",
  youtube: "YouTube",
  google_ads: "Google Ads",
  website: "Website",
  whatsapp: "WhatsApp",
  other: "Other",
};

const TABS = [
  ["facebook", "Facebook"],
  ["instagram", "Instagram"],
  ["youtube", "YouTube"],
  ["utm", "UTM campaigns"],
  ["sources", "Lead sources"],
] as const;
type Tab = (typeof TABS)[number][0];

const rate = (v: number | null) => (v === null ? "—" : `${v}%`);

/**
 * /reports — Marketing campaign analytics (reports.view)।
 * हर संख्या CRM के अपने records से (leads, link clicks, Instagram conversations)। Ad spend / impressions जैसे
 * Meta Ads के आँकड़े connected नहीं, इसलिए "Not available" — कभी अनुमान नहीं।
 */
export function ReportsPage() {
  const { session } = useAuth();
  const timezone = session?.tenant?.timezone ?? "UTC";
  const [params, setParams] = useSearchParams();
  const tab = (params.get("tab") as Tab | null) ?? "facebook";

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
    () => reportService.marketing(from, to),
    `${from}|${to}`,
  );
  const [exporting, setExporting] = useState<"csv" | "pdf" | null>(null);
  const [exportError, setExportError] = useState<string | null>(null);

  const setParam = (patch: Record<string, string | null>) => {
    const next = new URLSearchParams(params);
    for (const [k, v] of Object.entries(patch)) {
      if (v === null) next.delete(k);
      else next.set(k, v);
    }
    setParams(next, { replace: true });
  };

  async function download(format: "csv" | "pdf") {
    setExporting(format);
    setExportError(null);
    try {
      await reportService.export(format, from, to);
    } catch (e) {
      setExportError(getErrorMessage(e));
    } finally {
      setExporting(null);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900">
            Marketing analytics
          </h1>
          <p className="mt-1 text-sm text-slate-500">
            {formatRange(from, to)} · leads, conversions and campaigns from your
            CRM records
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <DateRangeFilter
            preset={preset}
            from={from}
            to={to}
            max={todayIn(timezone)}
            loading={loading}
            onPreset={(value) =>
              setParam({ range: value, from: null, to: null })
            }
            onCustom={(f, t) => setParam({ range: null, from: f, to: t })}
            onRefresh={reload}
          />
          <button
            type="button"
            className={buttonClass("secondary")}
            disabled={!!exporting || !data}
            onClick={() => download("csv")}
          >
            {exporting === "csv" ? (
              <SpinnerIcon className="size-4 animate-spin" />
            ) : (
              <DownloadIcon className="size-4" />
            )}
            CSV
          </button>
          <button
            type="button"
            className={buttonClass("secondary")}
            disabled={!!exporting || !data}
            onClick={() => download("pdf")}
          >
            {exporting === "pdf" ? (
              <SpinnerIcon className="size-4 animate-spin" />
            ) : (
              <DownloadIcon className="size-4" />
            )}
            PDF
          </button>
        </div>
      </div>

      {exportError && (
        <p className="rounded-lg bg-rose-50 px-4 py-2 text-sm text-rose-700 ring-1 ring-rose-200">
          {exportError}
        </p>
      )}

      {error && !data ? (
        <Card>
          <ErrorBlock message={error} onRetry={reload} />
        </Card>
      ) : !data ? (
        <LoadingBlock />
      ) : (
        <div
          className={`space-y-6 transition-opacity ${loading ? "opacity-60" : ""}`}
          aria-busy={loading}
        >
          <Summary data={data} />
          <Overview data={data} />

          <div>
            <div
              className="flex gap-1 overflow-x-auto border-b border-slate-200"
              role="tablist"
            >
              {TABS.map(([key, label]) => (
                <button
                  key={key}
                  type="button"
                  role="tab"
                  aria-selected={tab === key}
                  onClick={() => setParam({ tab: key })}
                  className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium whitespace-nowrap ${
                    tab === key
                      ? "border-brand-600 text-brand-700"
                      : "border-transparent text-slate-500 hover:text-slate-800"
                  }`}
                >
                  {label}
                </button>
              ))}
            </div>
            <div className="pt-6">
              {tab === "facebook" && <FacebookTab data={data} />}
              {tab === "instagram" && <InstagramTab data={data} />}
              {tab === "youtube" && <YouTubeTab data={data} />}
              {tab === "utm" && <UtmTab data={data} from={from} to={to} />}
              {tab === "sources" && <SourcesTab data={data} />}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

/* ---------------------------------------------------------------- top */

function Change({ now, before }: { now: number; before: number }) {
  if (before === 0)
    return (
      <span className="text-slate-400">
        {now === 0 ? "no change" : "new this period"}
      </span>
    );
  const pct = Math.round(((now - before) / before) * 100);
  return (
    <span
      className={
        pct > 0
          ? "text-emerald-700"
          : pct < 0
            ? "text-rose-700"
            : "text-slate-500"
      }
    >
      {pct > 0 ? "+" : ""}
      {pct}% vs previous
    </span>
  );
}

function Tile({
  label,
  value,
  note,
}: {
  label: string;
  value: ReactNode;
  note?: ReactNode;
}) {
  return (
    <Card className="p-5">
      <p className="text-sm font-medium text-slate-500">{label}</p>
      <p className="mt-2 text-3xl font-semibold tracking-tight text-slate-900 tabular-nums">
        {value}
      </p>
      {note && <p className="mt-1.5 text-xs text-slate-500">{note}</p>}
    </Card>
  );
}

function Summary({ data }: { data: MarketingReport }) {
  const s = data.summary;
  return (
    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <Tile
        label="Leads"
        value={formatNumber(s.leads)}
        note={<Change now={s.leads} before={s.previous.leads} />}
      />
      <Tile
        label="Converted"
        value={formatNumber(s.converted)}
        note={<Change now={s.converted} before={s.previous.converted} />}
      />
      <Tile
        label="Conversion rate"
        value={rate(s.conversion_rate)}
        note={`previous period: ${rate(s.previous.conversion_rate)}`}
      />
      <Tile
        label="Converted value"
        value={formatMoney(s.converted_value, "INR")}
        note={`${formatNumber(s.open)} still open · ${formatNumber(s.lost)} lost`}
      />
    </div>
  );
}

function Overview({ data }: { data: MarketingReport }) {
  const [view, setView] = useState<"chart" | "table">("chart");
  const channels = data.channels.filter((c) => c.leads > 0);
  const daily = data.daily.points;
  const activeChannels = channels.map((c) => c.channel);
  const hasLeads = data.summary.leads > 0;

  return (
    <div className="grid gap-6 lg:grid-cols-5">
      <Card className="lg:col-span-2">
        <CardHeader
          title="Channel comparison"
          description="Leads created in this period and how many converted"
        />
        {!hasLeads ? (
          <NoData text="No leads in this period." />
        ) : (
          <>
            <Suspense fallback={<ChartLoading />}>
              <ChannelComparisonChart rows={channels} />
            </Suspense>
            <MetricTable
              first="Channel"
              rows={channels.map((c) => ({
                name: CHANNEL_LABELS[c.channel],
                ...c,
              }))}
              extra={{
                label: "Share",
                get: (r) => rate(r.share ?? null),
              }}
            />
          </>
        )}
      </Card>

      <Card className="lg:col-span-3">
        <CardHeader
          title={
            data.daily.bucket === "week" ? "Week-wise leads" : "Date-wise leads"
          }
          description="New leads by channel"
          actions={
            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs font-medium">
              {(["chart", "table"] as const).map((v) => (
                <button
                  key={v}
                  type="button"
                  onClick={() => setView(v)}
                  className={`rounded-md px-2.5 py-1 capitalize ${view === v ? "bg-white text-slate-900 shadow-sm" : "text-slate-500"}`}
                >
                  {v}
                </button>
              ))}
            </div>
          }
        />
        {!hasLeads ? (
          <NoData text="No leads in this period." />
        ) : view === "chart" ? (
          <Suspense fallback={<ChartLoading />}>
            <DailyChannelChart
              points={daily}
              bucket={data.daily.bucket}
              channels={activeChannels}
            />
          </Suspense>
        ) : (
          <div className="max-h-80 overflow-auto">
            <table className="min-w-full text-sm">
              <thead className="sticky top-0 bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-2">
                    {data.daily.bucket === "week" ? "Week of" : "Date"}
                  </th>
                  <th className="px-4 py-2 text-right">Leads</th>
                  <th className="px-4 py-2 text-right">Converted</th>
                  {activeChannels.map((c) => (
                    <th key={c} className="px-4 py-2 text-right">
                      {CHANNEL_LABELS[c]}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 tabular-nums">
                {daily.map((p) => (
                  <tr
                    key={p.date}
                    className={
                      p.leads === 0 ? "text-slate-400" : "text-slate-700"
                    }
                  >
                    <td className="px-4 py-1.5">{formatDate(p.date)}</td>
                    <td className="px-4 py-1.5 text-right font-medium">
                      {p.leads}
                    </td>
                    <td className="px-4 py-1.5 text-right">{p.converted}</td>
                    {activeChannels.map((c) => (
                      <td key={c} className="px-4 py-1.5 text-right">
                        {p[c]}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  );
}

/* ---------------------------------------------------------------- shared bits */

function ChartLoading() {
  return (
    <div
      className="m-5 h-56 animate-pulse rounded-lg bg-slate-50"
      aria-label="Loading chart"
    />
  );
}

function NoData({ text }: { text: string }) {
  return <p className="px-5 pt-2 pb-6 text-sm text-slate-500">{text}</p>;
}

/** Ad platform के metrics जो API से नहीं आते — साफ़ बताओ, अनुमान नहीं */
function NotAvailable({ items, reason }: { items: string[]; reason: string }) {
  return (
    <div className="flex items-start gap-2 rounded-lg bg-slate-50 p-3 text-xs text-slate-600 ring-1 ring-slate-200">
      <AlertIcon className="mt-0.5 size-4 shrink-0 text-slate-400" />
      <p>
        <span className="font-medium text-slate-700">Not available: </span>
        {items.join(", ")}. {reason}
      </p>
    </div>
  );
}

function NotConnected({ what, to }: { what: string; to: string }) {
  return (
    <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      {what} is not connected.{" "}
      <Link to={to} className="font-medium underline">
        Connect it
      </Link>{" "}
      to track its campaigns here. Leads already tagged with its UTM source are
      still counted.
    </p>
  );
}

type Row = Metrics & { name: string; share?: number | null; clicks?: number };

function MetricTable({
  rows,
  first,
  extra,
  empty = "No data in this period.",
}: {
  rows: Row[];
  first: string;
  extra?: { label: string; get: (r: Row) => ReactNode };
  empty?: string;
}) {
  if (rows.length === 0) return <NoData text={empty} />;
  return (
    <div className="overflow-x-auto">
      <table className="min-w-full text-sm">
        <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
          <tr>
            <th className="px-4 py-2">{first}</th>
            <th className="px-4 py-2 text-right">Leads</th>
            <th className="px-4 py-2 text-right">Converted</th>
            <th className="px-4 py-2 text-right">Conv. rate</th>
            <th className="px-4 py-2 text-right">Value</th>
            {extra && <th className="px-4 py-2 text-right">{extra.label}</th>}
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100 tabular-nums">
          {rows.map((r, i) => (
            <tr key={`${r.name}-${i}`}>
              <td
                className={`px-4 py-2 ${r.name === "(not set)" ? "text-slate-400 italic" : "font-medium text-slate-800"}`}
              >
                {r.name}
              </td>
              <td className="px-4 py-2 text-right">{formatNumber(r.leads)}</td>
              <td className="px-4 py-2 text-right">
                {formatNumber(r.converted)}
              </td>
              <td className="px-4 py-2 text-right">
                {rate(r.conversion_rate)}
              </td>
              <td className="px-4 py-2 text-right">
                {r.converted_value > 0
                  ? formatMoney(r.converted_value, "INR")
                  : "—"}
              </td>
              {extra && (
                <td className="px-4 py-2 text-right">{extra.get(r)}</td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function MiniStats({ items }: { items: [string, ReactNode, ReactNode?][] }) {
  return (
    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {items.map(([label, value, note]) => (
        <Tile key={label} label={label} value={value} note={note} />
      ))}
    </div>
  );
}

const leadsNote = (m: Metrics) =>
  `${formatNumber(m.converted)} converted · ${rate(m.conversion_rate)}`;

/* ---------------------------------------------------------------- tabs */

function FacebookTab({ data }: { data: MarketingReport }) {
  const fb = data.facebook;
  const [group, setGroup] = useState<"campaigns" | "adsets" | "ads" | "forms">(
    "campaigns",
  );
  const labels = {
    campaigns: "Campaign",
    adsets: "Ad set",
    ads: "Ad",
    forms: "Lead form",
  } as const;

  return (
    <div className="space-y-6">
      {fb.connected.pages === 0 && (
        <NotConnected what="Facebook Lead Ads" to="/integrations" />
      )}
      <MiniStats
        items={[
          [
            "Lead ad leads",
            formatNumber(fb.totals.leads),
            leadsNote(fb.totals),
          ],
          ["From paid ads", formatNumber(fb.paid.leads), leadsNote(fb.paid)],
          [
            "Organic (form shared without ads)",
            formatNumber(fb.organic.leads),
            leadsNote(fb.organic),
          ],
          [
            "Placement",
            `${formatNumber(fb.platforms.facebook.leads)} / ${formatNumber(fb.platforms.instagram.leads)}`,
            "Facebook / Instagram, as reported by Meta",
          ],
        ]}
      />
      <Card>
        <CardHeader
          title="Facebook Lead Ads performance"
          description={`${fb.connected.pages} page${fb.connected.pages === 1 ? "" : "s"} · ${fb.connected.forms} lead form${fb.connected.forms === 1 ? "" : "s"} · names as sent by Meta with each lead`}
          actions={
            <select
              className="rounded-lg border border-slate-200 px-2 py-1.5 text-sm"
              value={group}
              onChange={(e) => setGroup(e.target.value as typeof group)}
              aria-label="Group by"
            >
              <option value="campaigns">By campaign</option>
              <option value="adsets">By ad set</option>
              <option value="ads">By ad</option>
              <option value="forms">By lead form</option>
            </select>
          }
        />
        <MetricTable
          rows={fb[group] as NamedMetrics[]}
          first={labels[group]}
          empty="No Facebook lead ad leads in this period."
        />
      </Card>
      <NotAvailable
        items={data.not_available.facebook}
        reason={data.not_available.reason}
      />
    </div>
  );
}

function InstagramTab({ data }: { data: MarketingReport }) {
  const ig = data.instagram;
  return (
    <div className="space-y-6">
      {ig.connected.accounts === 0 && (
        <NotConnected what="Instagram" to="/integrations" />
      )}
      <MiniStats
        items={[
          [
            "Leads from Instagram DMs",
            formatNumber(ig.dm_leads.leads),
            leadsNote(ig.dm_leads),
          ],
          [
            "DM leads that came from an ad",
            formatNumber(ig.from_ads.leads),
            leadsNote(ig.from_ads),
          ],
          [
            "New conversations",
            formatNumber(ig.conversations.started),
            `${formatNumber(ig.conversations.from_ads)} started from an ad`,
          ],
          [
            "Lead ads shown on Instagram",
            formatNumber(ig.lead_ads.leads),
            "Meta lead forms with Instagram placement",
          ],
        ]}
      />
      <Card>
        <CardHeader
          title="Instagram ads that started a DM"
          description="Ad name sent by Instagram when someone messages you from an ad"
        />
        <MetricTable
          rows={ig.ads}
          first="Ad"
          empty="No DM leads from Instagram ads in this period."
        />
      </Card>
      <NotAvailable
        items={data.not_available.instagram}
        reason={data.not_available.reason}
      />
    </div>
  );
}

function YouTubeTab({ data }: { data: MarketingReport }) {
  const yt = data.youtube;
  return (
    <div className="space-y-6">
      {yt.connected.links === 0 && (
        <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
          No YouTube tracking links yet.{" "}
          <Link to="/youtube" className="font-medium underline">
            Create a tracking link
          </Link>{" "}
          and put it in your video description to measure clicks and leads.
        </p>
      )}
      <MiniStats
        items={[
          [
            "Link clicks",
            formatNumber(yt.clicks),
            `${formatNumber(yt.mobile_clicks)} on mobile`,
          ],
          [
            "Leads from clicks",
            formatNumber(yt.totals.leads),
            leadsNote(yt.totals),
          ],
          [
            "Click to lead rate",
            rate(yt.totals.click_to_lead_rate),
            "leads ÷ clicks",
          ],
          [
            "All YouTube leads",
            formatNumber(yt.all_leads.leads),
            "incl. leads tagged utm_source=youtube",
          ],
        ]}
      />
      <Card>
        <CardHeader
          title="Tracking links"
          description="Real clicks on your YouTube links and the leads they brought"
        />
        {yt.links.length === 0 ? (
          <NoData text="No clicks in this period." />
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-4 py-2">Link</th>
                  <th className="px-4 py-2">Campaign</th>
                  <th className="px-4 py-2 text-right">Clicks</th>
                  <th className="px-4 py-2 text-right">Leads</th>
                  <th className="px-4 py-2 text-right">Click → lead</th>
                  <th className="px-4 py-2 text-right">Converted</th>
                  <th className="px-4 py-2 text-right">Value</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 tabular-nums">
                {yt.links.map((l) => (
                  <tr key={l.id}>
                    <td className="px-4 py-2">
                      <p className="font-medium text-slate-800">{l.name}</p>
                      {l.video_title && (
                        <p className="text-xs text-slate-500">
                          {l.video_title}
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-2 text-slate-600">
                      {l.campaign ?? "—"}
                    </td>
                    <td className="px-4 py-2 text-right">
                      {formatNumber(l.clicks)}
                    </td>
                    <td className="px-4 py-2 text-right">
                      {formatNumber(l.leads)}
                    </td>
                    <td className="px-4 py-2 text-right">
                      {rate(l.click_to_lead_rate)}
                    </td>
                    <td className="px-4 py-2 text-right">
                      {formatNumber(l.converted)}
                    </td>
                    <td className="px-4 py-2 text-right">
                      {l.converted_value > 0
                        ? formatMoney(l.converted_value, "INR")
                        : "—"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
      <Card>
        <CardHeader
          title="YouTube campaigns"
          description="Tracking links grouped by their UTM campaign"
        />
        <MetricTable
          rows={yt.campaigns}
          first="Campaign"
          extra={{
            label: "Clicks",
            get: (r) => formatNumber(r.clicks ?? 0),
          }}
          empty="No clicks in this period."
        />
      </Card>
      <NotAvailable
        items={["Video views and watch time for this date range"]}
        reason="Google’s own YouTube Analytics (views, watch time, subscribers) is on the YouTube page."
      />
    </div>
  );
}

function UtmTab({
  data,
  from,
  to,
}: {
  data: MarketingReport;
  from: string;
  to: string;
}) {
  const rows = data.campaigns.rows;
  const [open, setOpen] = useState<string | null>(null);
  const [leads, setLeads] = useState<
    Record<string, CampaignLeadRow[] | "loading" | { error: string }>
  >({});

  async function toggle(
    key: string,
    source: string | null,
    campaign: string | null,
  ) {
    if (open === key) {
      setOpen(null);
      return;
    }
    setOpen(key);
    if (
      leads[key] &&
      leads[key] !== "loading" &&
      !("error" in (leads[key] as object))
    )
      return;
    setLeads((l) => ({ ...l, [key]: "loading" }));
    try {
      const list = await reportService.campaignLeads(
        from,
        to,
        source,
        campaign,
      );
      setLeads((l) => ({ ...l, [key]: list }));
    } catch (e) {
      setLeads((l) => ({ ...l, [key]: { error: getErrorMessage(e) } }));
    }
  }

  return (
    <Card>
      <CardHeader
        title="UTM campaign report"
        description={`Leads grouped by utm_source / utm_medium / utm_campaign · ${formatNumber(data.campaigns.without_utm.leads)} leads had no UTM tags. Click a row to see its leads.`}
      />
      {rows.length === 0 ? (
        <NoData text="No leads with UTM tags in this period." />
      ) : (
        <div className="overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
              <tr>
                <th className="px-4 py-2">Campaign</th>
                <th className="px-4 py-2">Source / medium</th>
                <th className="px-4 py-2 text-right">Leads</th>
                <th className="px-4 py-2 text-right">Converted</th>
                <th className="px-4 py-2 text-right">Conv. rate</th>
                <th className="px-4 py-2 text-right">Value</th>
                <th className="px-4 py-2">Last lead</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 tabular-nums">
              {rows.map((r) => {
                const key = `${r.source}|${r.medium}|${r.campaign}`;
                const list = leads[key];
                return (
                  <Fragment key={key}>
                    <tr
                      className="cursor-pointer hover:bg-slate-50"
                      onClick={() => toggle(key, r.source, r.campaign)}
                      aria-expanded={open === key}
                    >
                      <td className="px-4 py-2 font-medium text-slate-800">
                        <span className="mr-1.5 inline-block w-3 text-slate-400">
                          {open === key ? "▾" : "▸"}
                        </span>
                        {r.campaign ?? (
                          <span className="text-slate-400 italic">
                            (no campaign)
                          </span>
                        )}
                      </td>
                      <td className="px-4 py-2 text-slate-600">
                        {r.source ?? "—"} / {r.medium ?? "—"}
                      </td>
                      <td className="px-4 py-2 text-right">
                        {formatNumber(r.leads)}
                      </td>
                      <td className="px-4 py-2 text-right">
                        {formatNumber(r.converted)}
                      </td>
                      <td className="px-4 py-2 text-right">
                        {rate(r.conversion_rate)}
                      </td>
                      <td className="px-4 py-2 text-right">
                        {r.converted_value > 0
                          ? formatMoney(r.converted_value, "INR")
                          : "—"}
                      </td>
                      <td className="px-4 py-2 text-slate-500">
                        {formatDate(r.last_lead_at)}
                      </td>
                    </tr>
                    {open === key && (
                      <tr className="bg-slate-50/60">
                        <td colSpan={7} className="px-4 py-3">
                          {list === "loading" || list === undefined ? (
                            <p className="flex items-center gap-2 text-sm text-slate-500">
                              <SpinnerIcon className="size-4 animate-spin" />{" "}
                              Loading leads…
                            </p>
                          ) : "error" in (list as object) ? (
                            <p className="text-sm text-rose-700">
                              {(list as { error: string }).error}
                            </p>
                          ) : (
                            <ul className="divide-y divide-slate-200 rounded-lg bg-white text-sm ring-1 ring-slate-200">
                              {(list as CampaignLeadRow[]).map((l) => (
                                <li
                                  key={l.id}
                                  className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                                >
                                  <Link
                                    to={`/leads/${l.id}`}
                                    className="font-medium text-slate-800 hover:text-brand-700"
                                  >
                                    {l.name ?? "Unnamed lead"}
                                  </Link>
                                  <span className="text-xs text-slate-500">
                                    {l.status.replace("_", " ")}
                                    {l.value
                                      ? ` · ${formatMoney(l.value, "INR")}`
                                      : ""}{" "}
                                    · {formatDate(l.created_at)}
                                  </span>
                                </li>
                              ))}
                            </ul>
                          )}
                        </td>
                      </tr>
                    )}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  );
}

function SourcesTab({ data }: { data: MarketingReport }) {
  const rows = data.sources;
  const max = Math.max(1, ...rows.map((r) => r.leads));
  return (
    <Card>
      <CardHeader
        title="Lead source comparison"
        description={
          <>
            Every lead source in this workspace, side by side.{" "}
            <Link
              to="/leads/sources"
              className="text-brand-700 hover:underline"
            >
              Manage sources
            </Link>
          </>
        }
      />
      {rows.length === 0 ? (
        <NoData text="No leads in this period." />
      ) : (
        <div className="overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
              <tr>
                <th className="px-4 py-2">Source</th>
                <th className="w-1/3 px-4 py-2">Leads</th>
                <th className="px-4 py-2 text-right">Converted</th>
                <th className="px-4 py-2 text-right">Conv. rate</th>
                <th className="px-4 py-2 text-right">Lost</th>
                <th className="px-4 py-2 text-right">Value</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 tabular-nums">
              {rows.map((r) => (
                <tr key={r.name}>
                  <td className="px-4 py-2 font-medium text-slate-800">
                    {r.name}
                  </td>
                  <td className="px-4 py-2">
                    <div className="flex items-center gap-2">
                      <div className="h-2 flex-1 rounded-full bg-slate-100">
                        <div
                          className="h-2 rounded-full bg-brand-600"
                          style={{ width: `${(r.leads / max) * 100}%` }}
                        />
                      </div>
                      <span className="w-20 text-right text-slate-600">
                        {formatNumber(r.leads)} · {rate(r.share)}
                      </span>
                    </div>
                  </td>
                  <td className="px-4 py-2 text-right">
                    {formatNumber(r.converted)}
                  </td>
                  <td className="px-4 py-2 text-right">
                    {rate(r.conversion_rate)}
                  </td>
                  <td className="px-4 py-2 text-right">
                    {formatNumber(r.lost)}
                  </td>
                  <td className="px-4 py-2 text-right">
                    {r.converted_value > 0
                      ? formatMoney(r.converted_value, "INR")
                      : "—"}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  );
}
