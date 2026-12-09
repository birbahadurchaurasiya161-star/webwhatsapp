import {
  Bar,
  BarChart,
  CartesianGrid,
  LabelList,
  Legend,
  Line,
  LineChart,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";
import { formatDate, formatNumber } from "@/lib/format";

/*
 * Dashboard charts (Recharts) — DashboardPage इन्हें lazy-load करता है, ताकि chart library पहले page load में न आए।
 * Colors palette validator से जाँचे (light surface पर CVD + contrast pass):
 *   blue #2563eb  — New leads / Received messages
 *   green #059669 — Converted leads / Sent messages (brand)
 * हर chart: hover tooltip, legend (2 series), पतली grid, rounded bar ends।
 */

const BLUE = "#2563eb";
const GREEN = "#059669";
const AXIS = { fontSize: 11, fill: "#64748b" };
const GRID = "#e2e8f0";

const shortDate = (d: string) =>
  new Date(`${d}T00:00:00Z`).toLocaleDateString("en-IN", {
    day: "numeric",
    month: "short",
    timeZone: "UTC",
  });

function tooltipLabel(bucket: "day" | "week") {
  return (label: unknown) =>
    `${bucket === "week" ? "Week of " : ""}${formatDate(String(label))}`;
}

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

// Legend series के अपने क्रम में (Recharts default alphabetical करता है)
const SERIES_ORDER = ["New", "Converted", "Sent", "Received"];
const legendOrder = (item: { value?: unknown }) =>
  SERIES_ORDER.indexOf(String(item.value));

function legendText(value: string) {
  return <span className="text-xs text-slate-600">{value}</span>;
}

export function LeadsTrendChart({
  points,
  bucket,
}: {
  points: { date: string; leads: number; converted: number }[];
  bucket: "day" | "week";
}) {
  const total = points.reduce((s, p) => s + p.leads, 0);

  return (
    <div
      className="h-64 px-2 pt-2 pb-3"
      role="img"
      aria-label={`Leads over time: ${total} new leads in this period`}
    >
      <ResponsiveContainer width="100%" height="100%">
        <BarChart
          data={points}
          barGap={2}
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
            itemSorter={legendOrder}
            labelFormatter={tooltipLabel(bucket)}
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
            itemSorter={legendOrder}
          />
          <Bar
            dataKey="leads"
            name="New"
            fill={BLUE}
            radius={[4, 4, 0, 0]}
            maxBarSize={14}
          />
          <Bar
            dataKey="converted"
            name="Converted"
            fill={GREEN}
            radius={[4, 4, 0, 0]}
            maxBarSize={14}
          />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

export function MessagesTrendChart({
  points,
  bucket,
}: {
  points: { date: string; sent: number; received: number }[];
  bucket: "day" | "week";
}) {
  return (
    <div
      className="h-64 px-2 pt-2 pb-3"
      role="img"
      aria-label="WhatsApp messages sent and received over time"
    >
      <ResponsiveContainer width="100%" height="100%">
        <LineChart
          data={points}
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
            cursor={{ stroke: "#94a3b8", strokeDasharray: "3 3" }}
            itemSorter={legendOrder}
            labelFormatter={tooltipLabel(bucket)}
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
            itemSorter={legendOrder}
          />
          <Line
            type="monotone"
            dataKey="sent"
            name="Sent"
            stroke={GREEN}
            strokeWidth={2}
            dot={false}
            activeDot={{ r: 4, strokeWidth: 2, stroke: "#fff" }}
          />
          <Line
            type="monotone"
            dataKey="received"
            name="Received"
            stroke={BLUE}
            strokeWidth={2}
            dot={false}
            activeDot={{ r: 4, strokeWidth: 2, stroke: "#fff" }}
          />
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
}

/** Lead sources — horizontal bars (एक series, एक रंग), हर bar के आगे count · % */
export function LeadSourceChart({
  rows,
}: {
  rows: { label: string; count: number }[];
}) {
  const total = rows.reduce((s, r) => s + r.count, 0);
  const data = rows.map((r) => ({
    ...r,
    text: `${formatNumber(r.count)} · ${Math.round((r.count / total) * 100)}%`,
  }));

  return (
    <div
      className="px-2 pt-3 pb-4"
      style={{ height: Math.max(120, data.length * 40 + 24) }}
      role="img"
      aria-label={`Lead sources: ${rows.map((r) => `${r.label} ${r.count}`).join(", ")}`}
    >
      <ResponsiveContainer width="100%" height="100%">
        <BarChart
          data={data}
          layout="vertical"
          margin={{ top: 0, right: 72, left: 8, bottom: 0 }}
          barCategoryGap="30%"
        >
          <XAxis type="number" hide allowDecimals={false} />
          <YAxis
            type="category"
            dataKey="label"
            tick={{ ...AXIS, fill: "#334155", fontSize: 12 }}
            tickLine={false}
            axisLine={false}
            width={86}
          />
          <Tooltip
            cursor={{ fill: "#f1f5f9" }}
            itemSorter={legendOrder}
            formatter={(v) => [formatNumber(Number(v)), "Leads"]}
            {...tooltipStyle}
          />
          <Bar
            dataKey="count"
            fill={GREEN}
            radius={[0, 4, 4, 0]}
            maxBarSize={18}
          >
            <LabelList
              dataKey="text"
              position="right"
              style={{ fontSize: 12, fill: "#475569" }}
            />
          </Bar>
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
