import {
  Bar,
  BarChart,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";
import { monthLabel } from "@/components/admin/monthLabel";

/*
 * Super Admin → Reports: हर महीने का net revenue (collected − refunded)। एक ही series → legend नहीं,
 * card का title नाम बताता है; हर bar पर hover tooltip; नीचे table view (AdminReportsPage)।
 */

const BAR = "#2563eb";
const AXIS = { fontSize: 11, fill: "#64748b" };
const GRID = "#e2e8f0";

const compact = (v: number) =>
  new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency: "INR",
    notation: "compact",
    maximumFractionDigits: 1,
  }).format(v);

const full = (v: number) =>
  new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency: "INR",
    maximumFractionDigits: 2,
  }).format(v);

export default function RevenueChart({
  rows,
}: {
  rows: {
    month: string;
    net: number;
    collected: number;
    refunded: number;
    payments: number;
  }[];
}) {
  const data = rows.map((r) => ({ ...r, label: monthLabel(r.month) }));

  return (
    <div
      className="h-64 px-2 pt-4 pb-3"
      role="img"
      aria-label={`Net revenue by month: ${data.map((d) => `${d.label} ${full(d.net)}`).join(", ")}`}
    >
      <ResponsiveContainer width="100%" height="100%">
        <BarChart
          data={data}
          barCategoryGap="30%"
          margin={{ top: 4, right: 12, left: 4, bottom: 0 }}
        >
          <CartesianGrid vertical={false} stroke={GRID} />
          <XAxis
            dataKey="label"
            tick={AXIS}
            tickLine={false}
            axisLine={{ stroke: GRID }}
            interval="preserveStartEnd"
          />
          <YAxis
            tick={AXIS}
            tickLine={false}
            axisLine={false}
            width={56}
            tickFormatter={compact}
            allowDecimals={false}
          />
          <Tooltip
            cursor={{ fill: "#f1f5f9" }}
            content={({ active, payload }) => {
              const row = active && payload?.[0]?.payload;
              if (!row) return null;
              return (
                <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs shadow-md">
                  <p className="font-semibold text-slate-900">{row.label}</p>
                  <p className="mt-1 text-slate-700">Net {full(row.net)}</p>
                  <p className="text-slate-500">
                    Collected {full(row.collected)} · Refunded{" "}
                    {full(row.refunded)}
                  </p>
                  <p className="text-slate-500">{row.payments} payment(s)</p>
                </div>
              );
            }}
          />
          <Bar
            dataKey="net"
            name="Net revenue"
            fill={BAR}
            radius={[4, 4, 0, 0]}
            maxBarSize={28}
          />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
