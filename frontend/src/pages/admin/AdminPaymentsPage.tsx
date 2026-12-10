import { useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router";
import { AdminTransactions } from "@/components/admin/AdminTransactions";
import { FormField } from "@/components/forms/FormField";
import { SearchIcon, SpinnerIcon } from "@/components/icons";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
  Pagination,
  StatusBadge,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { inputClass } from "@/lib/formStyles";
import { formatDate, formatDateTime, pageInfo } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { adminBillingService } from "@/services/adminBillingService";
import type { AdminBillingOrder } from "@/types/billing";

/**
 * Super Admin → Payments: businesses के payment requests।
 * Plan तभी active होता है जब admin असली payment का reference डालकर confirm करे — कोई automatic / fake "paid" नहीं।
 */

const METHOD_LABELS: Record<string, string> = {
  bank_transfer: "Bank transfer",
  upi: "UPI",
  cash: "Cash",
  cheque: "Cheque",
  other: "Other",
};

function money(value: number, currency = "INR"): string {
  return new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency,
    maximumFractionDigits: Number.isInteger(value) ? 0 : 2,
  }).format(value);
}

export function AdminPaymentsPage() {
  const [params, setParams] = useSearchParams();
  const view =
    params.get("view") === "transactions" ? "transactions" : "requests";

  return (
    <div className="space-y-6">
      <PageHeader
        title="Payments"
        description="Payment requests from businesses and every payment received. A plan activates only when a payment is confirmed — by the gateway's status check or by you with a bank reference."
      />
      <div
        className="inline-flex rounded-lg border border-slate-300 bg-white p-0.5"
        role="tablist"
        aria-label="Payments view"
      >
        {(
          [
            ["requests", "Requests"],
            ["transactions", "Transactions & refunds"],
          ] as const
        ).map(([key, label]) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={view === key}
            onClick={() => setParams(key === "requests" ? {} : { view: key })}
            className={`rounded-md px-3 py-1.5 text-sm font-medium ${view === key ? "bg-brand-600 text-white" : "text-slate-600 hover:bg-slate-50"}`}
          >
            {label}
          </button>
        ))}
      </div>
      {view === "transactions" ? <AdminTransactions /> : <PaymentRequests />}
    </div>
  );
}

function PaymentRequests() {
  const [params, setParams] = useSearchParams();
  const status = params.get("status") ?? "pending";
  const search = params.get("search") ?? "";
  const page = Number(params.get("page") ?? 1);
  const [searchText, setSearchText] = useState(search);
  const [paying, setPaying] = useState<AdminBillingOrder | null>(null);
  const [canceling, setCanceling] = useState<AdminBillingOrder | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);

  const { data, error, loading, reload } = useApiData(
    () =>
      adminBillingService.orders({
        status: status === "all" ? undefined : status,
        search,
        page,
      }),
    `${status}|${search}|${page}`,
  );

  const update = (next: Record<string, string>) => {
    const merged = new URLSearchParams(params);
    Object.entries(next).forEach(([k, v]) =>
      v ? merged.set(k, v) : merged.delete(k),
    );
    if (!("page" in next)) merged.delete("page");
    setParams(merged);
  };

  const done = (text: string) => {
    setPaying(null);
    setCanceling(null);
    setNotice({ tone: "success", text });
    reload();
  };

  const info = data ? pageInfo(data) : null;

  return (
    <div className="space-y-6">
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Status"
          value={status}
          onChange={(e) => update({ status: e.target.value })}
          className={selectClass}
        >
          <option value="pending">Pending</option>
          <option value="paid">Paid</option>
          <option value="canceled">Canceled</option>
          <option value="expired">Expired</option>
          <option value="all">All</option>
        </select>
        <form
          className="relative"
          onSubmit={(e) => {
            e.preventDefault();
            update({ search: searchText.trim() });
          }}
        >
          <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
          <input
            type="search"
            aria-label="Search payments"
            placeholder="Request number, reference or business"
            value={searchText}
            onChange={(e) => setSearchText(e.target.value)}
            className={`${inputClass(false)} w-72 pl-9`}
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
            title="No payment requests"
            description="Requests appear here when a business chooses a paid plan or a renewal is due."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                <tr>
                  <th className="px-5 py-2.5">Request</th>
                  <th className="px-5 py-2.5">Business</th>
                  <th className="px-5 py-2.5">Plan</th>
                  <th className="px-5 py-2.5 text-right">Amount</th>
                  <th className="px-5 py-2.5">Status</th>
                  <th className="px-5 py-2.5">Payment</th>
                  <th className="px-5 py-2.5">
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {data.data.map((o) => (
                  <tr key={o.id} className="align-top">
                    <td className="px-5 py-3">
                      <p className="whitespace-nowrap font-medium text-slate-900">
                        {o.number}
                      </p>
                      <p className="text-xs text-slate-500">
                        {formatDateTime(o.created_at)}
                      </p>
                    </td>
                    <td className="px-5 py-3">
                      {o.tenant ? (
                        <Link
                          to={`/admin/businesses/${o.tenant.id}`}
                          className="font-medium text-brand-700 hover:underline"
                        >
                          {o.tenant.name}
                        </Link>
                      ) : (
                        "—"
                      )}
                      <p className="text-xs text-slate-500">
                        {o.tenant?.email}
                      </p>
                    </td>
                    <td className="px-5 py-3 text-slate-700">
                      {o.plan?.name ?? "—"}
                      <p className="text-xs capitalize text-slate-500">
                        {o.billing_cycle} · {o.kind}
                      </p>
                    </td>
                    <td className="px-5 py-3 text-right tabular-nums">
                      <p className="font-medium text-slate-900">
                        {money(o.amount, o.currency)}
                      </p>
                      {o.credit > 0 && (
                        <p className="text-xs text-slate-500">
                          {money(o.plan_price, o.currency)} −{" "}
                          {money(o.credit, o.currency)} credit
                        </p>
                      )}
                    </td>
                    <td className="px-5 py-3">
                      <StatusBadge status={o.status} />
                      {o.status === "pending" && (
                        <p className="mt-1 text-xs text-slate-500">
                          Expires {formatDate(o.expires_at)}
                        </p>
                      )}
                    </td>
                    <td className="px-5 py-3 text-slate-600">
                      {o.status === "paid" ? (
                        <>
                          <p>
                            {METHOD_LABELS[o.payment_method ?? ""] ??
                              o.payment_method}{" "}
                            · {o.payment_reference}
                          </p>
                          <p className="text-xs text-slate-500">
                            {formatDate(o.paid_at)}
                            {o.confirmed_by && ` · by ${o.confirmed_by}`}
                          </p>
                        </>
                      ) : (
                        (o.cancel_reason ?? "—")
                      )}
                    </td>
                    <td className="px-5 py-3">
                      {o.status === "pending" && (
                        <div className="flex justify-end gap-2">
                          <button
                            type="button"
                            className={buttonClass("primary")}
                            onClick={() => setPaying(o)}
                          >
                            Confirm payment
                          </button>
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() => setCanceling(o)}
                          >
                            Cancel
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {info && info.lastPage > 1 && (
          <Pagination {...info} onPage={(p) => update({ page: String(p) })} />
        )}
      </Card>

      {paying && data && (
        <MarkPaidModal
          order={paying}
          methods={data.payment_methods}
          onClose={() => setPaying(null)}
          onDone={done}
        />
      )}
      {canceling && (
        <CancelModal
          order={canceling}
          onClose={() => setCanceling(null)}
          onDone={done}
        />
      )}
    </div>
  );
}

function MarkPaidModal({
  order,
  methods,
  onClose,
  onDone,
}: {
  order: AdminBillingOrder;
  methods: string[];
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const [method, setMethod] = useState(methods[0] ?? "bank_transfer");
  const [reference, setReference] = useState("");
  const [paidAt, setPaidAt] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    setError(null);
    try {
      onDone(
        await adminBillingService.markPaid(order.id, {
          payment_method: method,
          payment_reference: reference.trim(),
          ...(paidAt ? { paid_at: new Date(paidAt).toISOString() } : {}),
        }),
      );
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      setError(v ? (v.order ?? null) : getErrorMessage(err));
      setSaving(false);
    }
  };

  return (
    <Modal title={`Confirm payment for ${order.number}`} open onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-slate-700">
          <strong>{order.tenant?.name}</strong> →{" "}
          <strong>
            {order.plan?.name} ({order.billing_cycle})
          </strong>
          , amount <strong>{money(order.amount, order.currency)}</strong>. The
          plan starts as soon as you confirm.
        </p>
        <FormField
          id="payment_method"
          label="Payment method"
          error={errors.payment_method}
        >
          <select
            id="payment_method"
            value={method}
            onChange={(e) => setMethod(e.target.value)}
            className={`${selectClass} w-full`}
          >
            {methods.map((m) => (
              <option key={m} value={m}>
                {METHOD_LABELS[m] ?? m}
              </option>
            ))}
          </select>
        </FormField>
        <FormField
          id="payment_reference"
          label="Payment reference"
          error={errors.payment_reference}
          hint="UTR / transaction ID / receipt number from your bank statement."
        >
          <input
            id="payment_reference"
            required
            minLength={3}
            maxLength={191}
            value={reference}
            onChange={(e) => setReference(e.target.value)}
            className={inputClass(Boolean(errors.payment_reference))}
          />
        </FormField>
        <FormField
          id="paid_at"
          label="Paid on (optional)"
          error={errors.paid_at}
          hint="Leave empty for now."
        >
          <input
            id="paid_at"
            type="datetime-local"
            value={paidAt}
            onChange={(e) => setPaidAt(e.target.value)}
            className={inputClass(Boolean(errors.paid_at))}
          />
        </FormField>
        {error && <Notice tone="error">{error}</Notice>}
        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Cancel
          </button>
          <button
            type="submit"
            className={buttonClass("primary")}
            disabled={saving || reference.trim().length < 3}
          >
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            Confirm payment
          </button>
        </div>
      </form>
    </Modal>
  );
}

function CancelModal({
  order,
  onClose,
  onDone,
}: {
  order: AdminBillingOrder;
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setError(null);
    try {
      onDone(await adminBillingService.cancel(order.id, reason.trim()));
    } catch (err) {
      setError(getErrorMessage(err));
      setSaving(false);
    }
  };

  return (
    <Modal title={`Cancel ${order.number}`} open onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <FormField
          id="cancel_reason"
          label="Reason"
          hint="The business sees this reason."
        >
          <input
            id="cancel_reason"
            required
            minLength={3}
            maxLength={255}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            className={inputClass(false)}
          />
        </FormField>
        {error && <Notice tone="error">{error}</Notice>}
        <div className="flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={onClose}
          >
            Back
          </button>
          <button
            type="submit"
            className={buttonClass("danger")}
            disabled={saving || reason.trim().length < 3}
          >
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            Cancel request
          </button>
        </div>
      </form>
    </Modal>
  );
}
