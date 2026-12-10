import { useState } from "react";
import { Link, useSearchParams } from "react-router";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  PageHeader,
  Pagination,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { formatDate, formatMoney, pageInfo } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { selectClass } from "@/lib/uiStyles";
import { adminOpsService } from "@/services/adminOpsService";
import type {
  AdminSubscriptionRow,
  SubscriptionStatusValue,
} from "@/types/adminOps";

/**
 * Super Admin → Subscriptions: हर business की अभी की subscription।
 * Plan बदलना / trial बढ़ाना business detail page पर (वहीं audit होता है)।
 */

const STATUS_LABEL: Record<SubscriptionStatusValue, string> = {
  trialing: "Trial",
  active: "Active",
  past_due: "Past due",
  canceled: "Canceled",
  expired: "Expired",
};

const STATUS_STYLE: Record<SubscriptionStatusValue, string> = {
  trialing: "bg-sky-50 text-sky-700 ring-sky-600/20",
  active: "bg-emerald-50 text-emerald-700 ring-emerald-600/20",
  past_due: "bg-amber-50 text-amber-800 ring-amber-600/20",
  canceled: "bg-slate-100 text-slate-700 ring-slate-500/20",
  expired: "bg-rose-50 text-rose-700 ring-rose-600/20",
};

function nextDate(s: AdminSubscriptionRow): {
  label: string;
  date: string | null;
} {
  if (s.status === "trialing")
    return { label: "Trial ends", date: s.trial_ends_at };
  if (s.status === "canceled" || s.status === "expired")
    return { label: "Ended", date: s.current_period_end ?? s.canceled_at };
  return {
    label: s.status === "past_due" ? "Was due" : "Renews",
    date: s.current_period_end,
  };
}

export function AdminSubscriptionsPage() {
  const [params, setParams] = useSearchParams();
  const status = params.get("status") ?? "";
  const expiring = params.get("expiring") ?? "";
  const search = params.get("search") ?? "";
  const page = Number(params.get("page") ?? 1);
  const [searchText, setSearchText] = useState(search);

  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.subscriptions({ status, expiring, search, page }),
    `${status}|${expiring}|${search}|${page}`,
  );

  const update = (next: Record<string, string>) => {
    const merged = new URLSearchParams(params);
    Object.entries(next).forEach(([k, v]) =>
      v ? merged.set(k, v) : merged.delete(k),
    );
    if (!("page" in next)) merged.delete("page");
    setParams(merged);
  };

  const info = data ? pageInfo(data) : null;
  const counts = data?.summary.by_status;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Subscriptions"
        description="The current plan of every business. Open a business to change its plan or extend a trial."
      />

      {data && counts && (
        <div
          className="flex flex-wrap gap-2"
          role="group"
          aria-label="Filter by status"
        >
          {(
            [["", "All", Object.values(counts).reduce((a, b) => a + b, 0)]] as [
              string,
              string,
              number,
            ][]
          )
            .concat(
              (Object.keys(STATUS_LABEL) as SubscriptionStatusValue[]).map(
                (k) => [k, STATUS_LABEL[k], counts[k] ?? 0],
              ),
            )
            .map(([key, label, count]) => (
              <button
                key={key || "all"}
                type="button"
                aria-pressed={status === key}
                onClick={() => update({ status: key })}
                className={`rounded-full border px-3 py-1 text-sm ${
                  status === key
                    ? "border-brand-600 bg-brand-600 text-white"
                    : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"
                }`}
              >
                {label} <span className="tabular-nums opacity-80">{count}</span>
              </button>
            ))}
          <span className="ml-auto self-center text-sm text-slate-600">
            {data.summary.expiring_7d} ending in 7 days ·{" "}
            {data.summary.open_orders} open payment request
            {data.summary.open_orders === 1 ? "" : "s"}
          </span>
        </div>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Ending within"
          value={expiring}
          onChange={(e) => update({ expiring: e.target.value })}
          className={selectClass}
        >
          <option value="">Any end date</option>
          <option value="7">Ends within 7 days</option>
          <option value="14">Ends within 14 days</option>
          <option value="30">Ends within 30 days</option>
        </select>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            update({ search: searchText.trim() });
          }}
        >
          <input
            type="search"
            aria-label="Search businesses"
            placeholder="Business name or email"
            value={searchText}
            onChange={(e) => setSearchText(e.target.value)}
            className={`${inputClass(false)} w-64`}
          />
        </form>
      </div>

      <Card>
        {loading && !data ? (
          <LoadingBlock />
        ) : error && !data ? (
          <ErrorBlock message={error} onRetry={reload} />
        ) : !data || data.data.length === 0 ? (
          <EmptyBlock
            title="No subscriptions"
            description="Try another filter."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                <tr>
                  <th className="px-5 py-2.5">Business</th>
                  <th className="px-5 py-2.5">Plan</th>
                  <th className="px-5 py-2.5">Status</th>
                  <th className="px-5 py-2.5 text-right">Amount</th>
                  <th className="px-5 py-2.5">Next date</th>
                  <th className="px-5 py-2.5">Notes</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {data.data.map((s) => {
                  const next = nextDate(s);
                  return (
                    <tr key={s.id} className="align-top">
                      <td className="px-5 py-3">
                        {s.tenant ? (
                          <Link
                            to={`/admin/businesses/${s.tenant.id}`}
                            className="font-medium text-brand-700 hover:underline"
                          >
                            {s.tenant.name}
                          </Link>
                        ) : (
                          "—"
                        )}
                        <p className="text-xs text-slate-500">
                          {s.tenant?.email}
                        </p>
                      </td>
                      <td className="px-5 py-3 text-slate-800">
                        {s.plan?.name ?? "—"}
                        {s.billing_cycle && (
                          <span className="text-slate-500">
                            {" "}
                            · {s.billing_cycle}
                          </span>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        <span
                          className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${STATUS_STYLE[s.status]}`}
                        >
                          {STATUS_LABEL[s.status]}
                        </span>
                      </td>
                      <td className="px-5 py-3 text-right tabular-nums text-slate-800">
                        {formatMoney(s.amount, s.currency)}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3 text-slate-700">
                        {next.date ? (
                          <>
                            <span className="text-xs text-slate-500">
                              {next.label}
                            </span>
                            <br />
                            {formatDate(next.date)}
                          </>
                        ) : (
                          "—"
                        )}
                      </td>
                      <td className="px-5 py-3 text-xs text-slate-600">
                        {s.scheduled_change && (
                          <p>
                            Switches to {s.scheduled_change.plan}
                            {s.scheduled_change.at &&
                              ` on ${formatDate(s.scheduled_change.at)}`}
                          </p>
                        )}
                        {s.open_order && (
                          <p>
                            Open request {s.open_order.number} (
                            {formatMoney(s.open_order.amount)})
                          </p>
                        )}
                        {!s.scheduled_change && !s.open_order && "—"}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
        {info && info.lastPage > 1 && (
          <Pagination {...info} onPage={(p) => update({ page: String(p) })} />
        )}
      </Card>
    </div>
  );
}
