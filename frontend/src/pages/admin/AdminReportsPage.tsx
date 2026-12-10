import { lazy, Suspense, useState, type FormEvent } from "react";
import { Link } from "react-router";
import { monthLabel } from "@/components/admin/monthLabel";
import { DownloadIcon, SpinnerIcon } from "@/components/icons";
import {
  Card,
  CardHeader,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage } from "@/lib/api";
import { formatMoney, formatNumber } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { buttonClass } from "@/lib/uiStyles";
import { adminOpsService } from "@/services/adminOpsService";
import type { ReportGroup } from "@/types/adminOps";

const RevenueChart = lazy(() => import("@/components/admin/RevenueChart"));

/**
 * Super Admin → Reports: payment / revenue report — सिर्फ़ असली पैसा (manual + gateway live mode)।
 * Test mode payments कभी नहीं गिने जाते। Net = collected − processed refunds।
 */
export function AdminReportsPage() {
  const [range, setRange] = useState<{ from?: string; to?: string }>({});
  const [draft, setDraft] = useState({ from: "", to: "" });
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState<string | null>(null);

  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.paymentReport(range),
    `${range.from}|${range.to}`,
  );

  const apply = (e: FormEvent) => {
    e.preventDefault();
    setRange({ from: draft.from || undefined, to: draft.to || undefined });
  };

  const exportCsv = async () => {
    setExporting(true);
    setExportError(null);
    try {
      await adminOpsService.exportPayments(range);
    } catch (e) {
      setExportError(getErrorMessage(e));
    } finally {
      setExporting(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Payment reports"
        description="Money actually received from businesses — confirmed manual payments and live gateway payments. Test-mode payments are never counted."
        actions={
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={() => void exportCsv()}
            disabled={exporting}
          >
            {exporting ? (
              <SpinnerIcon className="size-4 animate-spin" />
            ) : (
              <DownloadIcon className="size-4" />
            )}
            Export CSV
          </button>
        }
      />

      <form onSubmit={apply} className="flex flex-wrap items-end gap-3">
        <label className="text-xs font-medium text-slate-600">
          From
          <input
            type="date"
            value={draft.from}
            onChange={(e) => setDraft({ ...draft, from: e.target.value })}
            className={`${inputClass(false)} mt-1 w-44`}
          />
        </label>
        <label className="text-xs font-medium text-slate-600">
          To
          <input
            type="date"
            value={draft.to}
            min={draft.from || undefined}
            onChange={(e) => setDraft({ ...draft, to: e.target.value })}
            className={`${inputClass(false)} mt-1 w-44`}
          />
        </label>
        <button type="submit" className={buttonClass("primary")}>
          Apply
        </button>
        {(range.from || range.to) && (
          <button
            type="button"
            className="text-sm font-medium text-brand-700 hover:underline"
            onClick={() => {
              setDraft({ from: "", to: "" });
              setRange({});
            }}
          >
            Last 12 months
          </button>
        )}
      </form>

      {exportError && <Notice tone="error">{exportError}</Notice>}

      {loading && !data ? (
        <LoadingBlock label="Building report…" />
      ) : error && !data ? (
        <ErrorBlock message={error} onRetry={reload} />
      ) : data ? (
        <>
          <p className="text-sm text-slate-600">
            {new Date(data.range.from).toLocaleDateString("en-IN", {
              dateStyle: "medium",
              timeZone: data.range.timezone,
            })}
            {" – "}
            {new Date(data.range.to).toLocaleDateString("en-IN", {
              dateStyle: "medium",
              timeZone: data.range.timezone,
            })}
            {" · India time"}
            {data.totals.test_payments_excluded > 0 &&
              ` · ${data.totals.test_payments_excluded} test payment(s) excluded`}
          </p>

          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Tile
              label="Net revenue"
              value={formatMoney(data.totals.net)}
              note={`${formatMoney(data.totals.collected)} collected − ${formatMoney(data.totals.refunded)} refunded`}
            />
            <Tile
              label="Payments received"
              value={formatNumber(data.totals.payments)}
              note={`Average ${formatMoney(data.totals.average)}`}
            />
            <Tile
              label="Failed payment attempts"
              value={formatNumber(data.totals.failed)}
              note="Online attempts that did not go through"
            />
            <Tile
              label="Needs attention"
              value={formatNumber(
                data.totals.review.count + data.totals.refunds_pending.count,
              )}
              note={
                <>
                  {data.totals.review.count} under review (
                  {formatMoney(data.totals.review.amount)}) ·{" "}
                  {data.totals.refunds_pending.count} refund(s) pending ·{" "}
                  <Link
                    to="/admin/payments?view=transactions"
                    className="text-brand-700 hover:underline"
                  >
                    Open
                  </Link>
                </>
              }
            />
          </div>

          <Card>
            <CardHeader
              title="Net revenue by month"
              description="Collected minus refunds, by the month the money moved."
            />
            {data.totals.payments === 0 && data.totals.refunded === 0 ? (
              <EmptyBlock title="No payments in this period" />
            ) : (
              <Suspense fallback={<LoadingBlock label="Loading chart…" />}>
                <RevenueChart rows={data.by_month} />
              </Suspense>
            )}
            <details className="border-t border-slate-100 px-5 py-3 text-sm">
              <summary className="cursor-pointer font-medium text-slate-700">
                Show as table
              </summary>
              <table className="mt-3 min-w-full text-sm">
                <thead className="text-left text-xs uppercase tracking-wide text-slate-500">
                  <tr>
                    <th className="py-1.5">Month</th>
                    <th className="py-1.5 text-right">Collected</th>
                    <th className="py-1.5 text-right">Refunded</th>
                    <th className="py-1.5 text-right">Net</th>
                    <th className="py-1.5 text-right">Payments</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 tabular-nums">
                  {data.by_month.map((m) => (
                    <tr key={m.month}>
                      <td className="py-1.5">{monthLabel(m.month)}</td>
                      <td className="py-1.5 text-right">
                        {formatMoney(m.collected)}
                      </td>
                      <td className="py-1.5 text-right">
                        {formatMoney(m.refunded)}
                      </td>
                      <td className="py-1.5 text-right font-medium">
                        {formatMoney(m.net)}
                      </td>
                      <td className="py-1.5 text-right">{m.payments}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </details>
          </Card>

          <div className="grid gap-6 lg:grid-cols-3">
            <Breakdown
              title="By plan"
              rows={data.by_plan}
              total={data.totals.collected}
            />
            <Breakdown
              title="By payment method"
              rows={data.by_method}
              total={data.totals.collected}
            />
            <Breakdown
              title="New vs renewal"
              rows={data.by_kind}
              total={data.totals.collected}
            />
          </div>

          <Card>
            <CardHeader title="Top paying businesses" />
            {data.top_businesses.length === 0 ? (
              <EmptyBlock title="No payments in this period" />
            ) : (
              <ul className="divide-y divide-slate-100">
                {data.top_businesses.map((b) => (
                  <li
                    key={b.id ?? b.name}
                    className="flex items-center justify-between px-5 py-3 text-sm"
                  >
                    {b.id ? (
                      <Link
                        to={`/admin/businesses/${b.id}`}
                        className="font-medium text-brand-700 hover:underline"
                      >
                        {b.name}
                      </Link>
                    ) : (
                      <span>{b.name}</span>
                    )}
                    <span className="tabular-nums text-slate-800">
                      {formatMoney(b.amount)}{" "}
                      <span className="text-xs text-slate-500">
                        ({b.payments})
                      </span>
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </>
      ) : null}
    </div>
  );
}

function Tile({
  label,
  value,
  note,
}: {
  label: string;
  value: string;
  note: React.ReactNode;
}) {
  return (
    <Card className="p-5">
      <p className="text-sm font-medium text-slate-500">{label}</p>
      <p className="mt-2 text-2xl font-semibold tracking-tight text-slate-900 tabular-nums">
        {value}
      </p>
      <p className="mt-2 text-xs text-slate-500">{note}</p>
    </Card>
  );
}

function Breakdown({
  title,
  rows,
  total,
}: {
  title: string;
  rows: ReportGroup[];
  total: number;
}) {
  return (
    <Card>
      <CardHeader title={title} />
      {rows.length === 0 ? (
        <EmptyBlock title="No payments" />
      ) : (
        <ul className="space-y-3 px-5 pb-5">
          {rows.map((r) => {
            const share = total > 0 ? Math.round((r.amount / total) * 100) : 0;
            return (
              <li key={r.label} className="text-sm">
                <div className="flex justify-between gap-3">
                  <span className="text-slate-700">{r.label}</span>
                  <span className="tabular-nums text-slate-900">
                    {formatMoney(r.amount)}{" "}
                    <span className="text-xs text-slate-500">{share}%</span>
                  </span>
                </div>
                <div
                  className="mt-1 h-1.5 rounded-full bg-slate-100"
                  aria-hidden="true"
                >
                  <div
                    className="h-1.5 rounded-full bg-blue-600"
                    style={{ width: `${share}%` }}
                  />
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </Card>
  );
}
