import { useState, type FormEvent } from "react";
import { Link } from "react-router";
import { FormField } from "@/components/forms/FormField";
import {
  AlertIcon,
  CheckIcon,
  DownloadIcon,
  SpinnerIcon,
} from "@/components/icons";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  Pagination,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import { inputClass } from "@/lib/formStyles";
import { formatDateTime, pageInfo } from "@/lib/format";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { adminBillingService } from "@/services/adminBillingService";
import type { AdminPayment, GatewayStatus } from "@/types/billing";

/**
 * Super Admin → Payments → Transactions: हर payment कोशिश (gateway + manual), refund tracking, invoices।
 * Refund gateway से बाहर होता है (WebsikhPay में refund API नहीं) — यहाँ सिर्फ़ उसका status + reference दर्ज।
 */

function money(value: number, currency = "INR"): string {
  return new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency,
    maximumFractionDigits: Number.isInteger(value) ? 0 : 2,
  }).format(value);
}

const STATUS_STYLE: Record<AdminPayment["status"], string> = {
  created: "bg-slate-100 text-slate-700 ring-slate-500/20",
  pending: "bg-slate-100 text-slate-700 ring-slate-500/20",
  success: "bg-emerald-50 text-emerald-700 ring-emerald-600/20",
  failed: "bg-rose-50 text-rose-700 ring-rose-600/20",
  review: "bg-amber-50 text-amber-800 ring-amber-600/20",
};

export function AdminTransactions() {
  const [filters, setFilters] = useState({
    status: "",
    refund_status: "",
    mode: "",
    search: "",
  });
  const [searchText, setSearchText] = useState("");
  const [page, setPage] = useState(1);
  const [refunding, setRefunding] = useState<AdminPayment | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);

  const { data, error, loading, reload } = useApiData(
    () => adminBillingService.payments({ ...filters, page }),
    `${JSON.stringify(filters)}|${page}`,
  );
  const setFilter = (key: keyof typeof filters, value: string) => {
    setFilters((f) => ({ ...f, [key]: value }));
    setPage(1);
  };

  const download = async (p: AdminPayment) => {
    if (!p.invoice) return;
    try {
      await adminBillingService.downloadInvoice(p.invoice.id, p.invoice.number);
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    }
  };

  const info = data ? pageInfo(data) : null;

  return (
    <div className="space-y-4">
      {data && <GatewayCard gateway={data.gateway} />}
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Payment status"
          value={filters.status}
          onChange={(e) => setFilter("status", e.target.value)}
          className={selectClass}
        >
          <option value="">All statuses</option>
          <option value="success">Paid</option>
          <option value="review">Under review</option>
          <option value="pending">Waiting</option>
          <option value="failed">Failed</option>
        </select>
        <select
          aria-label="Refund status"
          value={filters.refund_status}
          onChange={(e) => setFilter("refund_status", e.target.value)}
          className={selectClass}
        >
          <option value="">Any refund</option>
          <option value="pending">Refund pending</option>
          <option value="processed">Refunded</option>
          <option value="failed">Refund failed</option>
        </select>
        <select
          aria-label="Mode"
          value={filters.mode}
          onChange={(e) => setFilter("mode", e.target.value)}
          className={selectClass}
        >
          <option value="">Live, test and manual</option>
          <option value="live">Gateway — live</option>
          <option value="test">Gateway — test</option>
          <option value="manual">Manual</option>
        </select>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            setFilter("search", searchText.trim());
          }}
        >
          <input
            type="search"
            aria-label="Search transactions"
            placeholder="Request, UTR, gateway id or business"
            value={searchText}
            onChange={(e) => setSearchText(e.target.value)}
            className={`${inputClass(false)} w-72`}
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
            title="No transactions"
            description="Online payment attempts and confirmed manual payments appear here."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                <tr>
                  <th className="px-5 py-2.5">Transaction</th>
                  <th className="px-5 py-2.5">Business</th>
                  <th className="px-5 py-2.5 text-right">Amount</th>
                  <th className="px-5 py-2.5">Status</th>
                  <th className="px-5 py-2.5">Refund</th>
                  <th className="px-5 py-2.5">
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {data.data.map((p) => (
                  <tr key={p.id} className="align-top">
                    <td className="px-5 py-3">
                      <p className="whitespace-nowrap font-medium text-slate-900">
                        {p.order_number}
                      </p>
                      <p className="text-xs text-slate-500">
                        {p.gateway === "websikhpay"
                          ? `WebsikhPay ${p.mode} · ${p.gateway_order_id}`
                          : `Manual · ${p.method?.replace("_", " ")}`}
                      </p>
                      <p className="text-xs text-slate-500">
                        {formatDateTime(p.paid_at ?? p.created_at)}
                      </p>
                    </td>
                    <td className="px-5 py-3">
                      {p.tenant ? (
                        <Link
                          to={`/admin/businesses/${p.tenant.id}`}
                          className="font-medium text-brand-700 hover:underline"
                        >
                          {p.tenant.name}
                        </Link>
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="px-5 py-3 text-right font-medium tabular-nums text-slate-900">
                      {money(p.amount, p.currency)}
                    </td>
                    <td className="px-5 py-3">
                      <span
                        className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${STATUS_STYLE[p.status]}`}
                      >
                        {p.status === "success" ? "paid" : p.status}
                      </span>
                      {p.reference && (
                        <p className="mt-1 text-xs text-slate-600">
                          UTR / ref {p.reference}
                        </p>
                      )}
                      {p.failure_reason && p.status !== "success" && (
                        <p className="mt-1 max-w-xs text-xs text-slate-500">
                          {p.failure_reason}
                        </p>
                      )}
                    </td>
                    <td className="px-5 py-3 text-xs text-slate-600">
                      {p.refund.status === "none" ? (
                        "—"
                      ) : (
                        <>
                          <p className="font-medium capitalize text-slate-800">
                            {p.refund.status} ·{" "}
                            {money(p.refund.amount, p.currency)}
                          </p>
                          {p.refund.reference && (
                            <p>Ref {p.refund.reference}</p>
                          )}
                          {p.refund.reason && <p>{p.refund.reason}</p>}
                        </>
                      )}
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex justify-end gap-2">
                        {p.invoice && (
                          <button
                            type="button"
                            className={buttonClass("secondary")}
                            onClick={() => void download(p)}
                            title={`Download ${p.invoice.number}`}
                          >
                            <DownloadIcon className="size-4" />
                            Invoice
                          </button>
                        )}
                        {(p.status === "success" || p.status === "review") &&
                          p.refund.status !== "processed" && (
                            <button
                              type="button"
                              className={buttonClass("secondary")}
                              onClick={() => setRefunding(p)}
                            >
                              Refund
                            </button>
                          )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {info && info.lastPage > 1 && <Pagination {...info} onPage={setPage} />}
      </Card>

      {refunding && (
        <RefundModal
          payment={refunding}
          onClose={() => setRefunding(null)}
          onDone={(text) => {
            setRefunding(null);
            setNotice({ tone: "success", text });
            reload();
          }}
        />
      )}
    </div>
  );
}

function GatewayCard({ gateway }: { gateway: GatewayStatus }) {
  return (
    <Card className="p-4">
      <div className="flex flex-wrap items-start justify-between gap-3 text-sm">
        <div className="flex items-start gap-2">
          {gateway.enabled ? (
            <CheckIcon className="mt-0.5 size-4 text-emerald-600" />
          ) : (
            <AlertIcon className="mt-0.5 size-4 text-amber-600" />
          )}
          <div>
            <p className="font-medium text-slate-900">
              {gateway.name} ·{" "}
              <span
                className={
                  gateway.mode === "live"
                    ? "text-emerald-700"
                    : "text-amber-700"
                }
              >
                {gateway.mode === "live" ? "Live mode" : "Test mode"}
              </span>
            </p>
            <p className="text-slate-600">
              {gateway.enabled
                ? "Businesses can pay requests online with UPI."
                : gateway.problem}
            </p>
          </div>
        </div>
        <div className="text-xs text-slate-500">
          Callback URL to set in WebsikhPay:
          <code className="mt-0.5 block rounded bg-slate-100 px-2 py-1 text-slate-700">
            {gateway.callback_url}
          </code>
        </div>
      </div>
    </Card>
  );
}

function RefundModal({
  payment,
  onClose,
  onDone,
}: {
  payment: AdminPayment;
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const [status, setStatus] = useState<"pending" | "processed" | "failed">(
    payment.refund.status === "pending" ? "processed" : "pending",
  );
  const [amount, setAmount] = useState(
    String(payment.refund.amount || payment.amount),
  );
  const [reference, setReference] = useState(payment.refund.reference ?? "");
  const [reason, setReason] = useState(payment.refund.reason ?? "");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    setError(null);
    try {
      const { message } = await adminBillingService.recordRefund(payment.id, {
        status,
        amount: Number(amount),
        reference: reference.trim() || undefined,
        reason: reason.trim(),
      });
      onDone(message);
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      else setError(getErrorMessage(err));
      setSaving(false);
    }
  };

  return (
    <Modal title={`Refund for ${payment.order_number}`} open onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-slate-700">
          Send the money back through WebsikhPay or your bank first, then record
          it here. {payment.tenant?.name} sees the refund status on their
          Billing page.
        </p>
        <FormField
          id="refund_status"
          label="Refund status"
          error={errors.status}
        >
          <select
            id="refund_status"
            value={status}
            onChange={(e) => setStatus(e.target.value as typeof status)}
            className={`${selectClass} w-full`}
          >
            <option value="pending">Pending — refund started</option>
            <option value="processed">Processed — money sent back</option>
            <option value="failed">Failed</option>
          </select>
        </FormField>
        <FormField
          id="refund_amount"
          label={`Amount (paid ${money(payment.amount, payment.currency)})`}
          error={errors.amount}
        >
          <input
            id="refund_amount"
            type="number"
            min={0.01}
            step="0.01"
            max={payment.amount}
            required
            value={amount}
            onChange={(e) => setAmount(e.target.value)}
            className={inputClass(Boolean(errors.amount))}
          />
        </FormField>
        <FormField
          id="refund_reference"
          label={
            status === "processed"
              ? "Refund reference (UTR)"
              : "Refund reference (optional)"
          }
          error={errors.reference}
        >
          <input
            id="refund_reference"
            required={status === "processed"}
            maxLength={191}
            value={reference}
            onChange={(e) => setReference(e.target.value)}
            className={inputClass(Boolean(errors.reference))}
          />
        </FormField>
        <FormField
          id="refund_reason"
          label="Reason"
          error={errors.reason}
          hint="The business sees this reason."
        >
          <input
            id="refund_reason"
            required
            minLength={3}
            maxLength={255}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            className={inputClass(Boolean(errors.reason))}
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
            disabled={saving}
          >
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            Save refund
          </button>
        </div>
      </form>
    </Modal>
  );
}
