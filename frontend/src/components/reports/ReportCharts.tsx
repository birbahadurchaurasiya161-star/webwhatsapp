import {
  Bar,
  BarChart,
  CartesianGrid,
  Legend,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";
import { formatDate, formatNumber } from "@/lib/format";
import type { Channel, DailyPoint } from "@/types/marketingReport";

/*
 * Marketing report charts (Recharts, ReportsPage lazy-load करता है)।
 * Channel रंग तय हैं — हर channel का अपना रंग, chart बदलने पर भी वही (palette validator से जाँचा; कुछ रंग
 * white पर कम contrast वाले हैं, इसलिए हर chart के साथ table view भी है)।
 */

const CHANNEL_META: Record<Channel, { label: string; color: string }> = {
  facebook: { label: "Facebook", color: "#257de0" },
  instagram: { label: "Instagram", color: "#f47230" },
  youtube: { label: "YouTube", color: "#00b894" },
  google_ads: { label: "Google Ads", color: "#f2a600" },
  website: { label: "Website", color: "#ee7fac" },
  whatsapp: { label: "WhatsApp", color: "#008a17" },
  other: { label: "Other", color: "#6a4ce2" },
};

const BLUE = "#2563eb";
const GREEN = "#059669";
const AXIS = { fontSize: 11, fill: "#64748b" };
const GRID = "#e2e8f0";
const tooltipStyle = {
  contentStyle: {
    borderRadius: 8,
    border: "1px solid #e2e8f0",
    fontSize: 12,
    boxShadow: "0 4px 12px rgb(15 23 42 / 0.08)",
  },
  labelStyle: { color: "#0f172a", fontWeight: 600, marginBottom: 4 },
  itemStyle: { color: "#334155", padding: 0 },
};
const legendText = (value: string) => (
  <span className="text-xs text-slate-600">{value}</span>
);
const shortDate = (d: string) =>
  new Date(`${d}T00:00:00Z`).toLocaleDateString("en-IN", {
    day: "numeric",
    month: "short",
    timeZone: "UTC",
  });

/** Channel comparison — हर channel: leads और converted (एक ही axis) */
export function ChannelComparisonChart({
  rows,
}: {
  rows: { channel: Channel; leads: number; converted: number }[];
}) {
  const data = rows.map((r) => ({
    ...r,
    label: CHANNEL_META[r.channel].label,
  }));
  const order = ["Leads", "Converted"];

  return (
    <div
      className="h-64 px-2 pt-2 pb-3"
      role="img"
      aria-label={`Leads by channel: ${data.map((d) => `${d.label} ${d.leads}`).join(", ")}`}
    >
      <ResponsiveContainer width="100%" height="100%">
        <BarChart
          data={data}
          barGap={2}
          barCategoryGap="25%"
          margin={{ top: 8, right: 12, left: -12, bottom: 0 }}
        >
          <CartesianGrid vertical={false} stroke={GRID} />
          <XAxis
            dataKey="label"
            tick={AXIS}
            tickLine={false}
            axisLine={{ stroke: GRID }}
            interval={0}
          />
          <YAxis
            allowDecimals={false}
            tick={AXIS}
            tickLine={false}
            axisLine={false}
            width={40}
          />
          <Tooltip
            cursor={{ fill: "#f1f5f9" }}
            itemSorter={(i) => order.indexOf(String(i.name))}
            formatter={(v) => formatNumber(Number(v))}
            {...tooltipStyle}
          />
          <Legend
            verticalAlign="top"
            align="right"
            height={28}
            iconType="circle"
            iconSize={8}
            formatter={legendText}
            itemSorter={(i) => order.indexOf(String(i.value))}
          />
          <Bar
            dataKey="leads"
            name="Leads"
            fill={BLUE}
            radius={[4, 4, 0, 0]}
            maxBarSize={28}
          />
          <Bar
            dataKey="converted"
            name="Converted"
            fill={GREEN}
            radius={[4, 4, 0, 0]}
            maxBarSize={28}
          />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

/** Date-wise — हर दिन / हफ़्ते की leads, channel के हिसाब से stacked (segments के बीच 2px gap) */
export function DailyChannelChart({
  points,
  bucket,
  channels,
}: {
  points: DailyPoint[];
  bucket: "day" | "week";
  channels: Channel[];
}) {
  const order = channels.map((c) => CHANNEL_META[c].label);

  return (
    <div
      className="h-72 px-2 pt-2 pb-3"
      role="img"
      aria-label="Leads per day by channel"
    >
      <ResponsiveContainer width="100%" height="100%">
        <BarChart
          data={points}
          barCategoryGap="20%"
          margin={{ top: 8, right: 12, left: -12, bottom: 0 }}
        >
          <CartesianGrid vertical={false} stroke={GRID} />
          <XAxis
            dataKey="date"
            tickFormatter={shortDate}
            tick={AXIS}
            tickLine={false}
            axisLine={{ stroke: GRID }}
            minTickGap={24}
          />
          <YAxis
            allowDecimals={false}
            tick={AXIS}
            tickLine={false}
            axisLine={false}
            width={40}
          />
          <Tooltip
            cursor={{ fill: "#f1f5f9" }}
            labelFormatter={(l) =>
              `${bucket === "week" ? "Week of " : ""}${formatDate(String(l))}`
            }
            itemSorter={(i) => order.indexOf(String(i.name))}
            formatter={(v) => formatNumber(Number(v))}
            {...tooltipStyle}
          />
          <Legend
            verticalAlign="top"
            align="right"
            height={28}
            iconType="circle"
            iconSize={8}
            formatter={legendText}
            itemSorter={(i) => order.indexOf(String(i.value))}
          />
          {channels.map((c, i) => (
            <Bar
              key={c}
              dataKey={c}
              name={CHANNEL_META[c].label}
              stackId="leads"
              fill={CHANNEL_META[c].color}
              stroke="#fff"
              strokeWidth={1}
              maxBarSize={22}
              radius={i === channels.length - 1 ? [4, 4, 0, 0] : 0}
            />
          ))}
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
