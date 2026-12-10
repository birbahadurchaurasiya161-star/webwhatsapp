import { useEffect, useRef, useState } from "react";
import { useSearchParams } from "react-router";
import {
  CheckIcon,
  CloseIcon,
  DownloadIcon,
  SpinnerIcon,
} from "@/components/icons";
import {
  Card,
  CardHeader,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  Modal,
  Notice,
  PageHeader,
  StatusBadge,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { useAuth } from "@/hooks/useAuth";
import { getErrorMessage } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";
import { buttonClass } from "@/lib/uiStyles";
import { billingService } from "@/services/billingService";
import type {
  BillingInvoice,
  BillingPayment,
  BillingCycle,
  BillingOrder,
  BillingOverview,
  BillingPlan,
  LimitKey,
  PlanQuote,
} from "@/types/billing";

/**
 * Billing — plan, usage, payment requests (docs/BILLING.md)।
 * सारे numbers API से (असली DB data)। Plan सिर्फ़ payment confirm होने पर बदलता है — कोई fake "paid" नहीं।
 */

const LIMIT_LABELS: Record<LimitKey, string> = {
  max_users: "team members",
  max_whatsapp_numbers: "WhatsApp numbers",
  max_contacts: "contacts",
  max_leads: "leads",
  max_campaigns_per_month: "campaigns / month",
};

function money(value: number, currency = "INR"): string {
  return new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency,
    maximumFractionDigits: Number.isInteger(value) ? 0 : 2,
  }).format(value);
}

function limitText(limit: number | null): string {
  if (limit === null) return "Unlimited";
  if (limit === 0) return "Not included";
  return formatNumber(limit);
}

export function BillingPage() {
  const { data, error, loading, reload } = useApiData(
    billingService.overview,
    "billing",
  );
  const { refresh } = useAuth();
  const [cycle, setCycle] = useState<BillingCycle>("monthly");
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [choosing, setChoosing] = useState<BillingPlan | null>(null);
  const [busy, setBusy] = useState<string | null>(null);

  // Gateway से लौटे (?payment=<order id>) → server से असली status पूछो (URL पर भरोसा नहीं)
  const [params, setParams] = useSearchParams();
  const returnedOrder = params.get("payment");
  const checkedReturn = useRef<string | null>(null);
  useEffect(() => {
    if (!returnedOrder || checkedReturn.current === returnedOrder) return;
    checkedReturn.current = returnedOrder;
    setParams(
      (p) => {
        p.delete("payment");
        return p;
      },
      { replace: true },
    );
    setBusy("verify");
    billingService
      .verifyPayment(returnedOrder)
      .then(({ message, result }) => {
        setNotice({
          tone: result === "paid" ? "success" : "error",
          text: message,
        });
        reload();
        if (result === "paid") void refresh?.();
      })
      .catch((e) => setNotice({ tone: "error", text: getErrorMessage(e) }))
      .finally(() => setBusy(null));
  }, [returnedOrder, setParams, reload, refresh]);

  if (loading && !data) return <LoadingBlock label="Loading billing…" />;
  if (error && !data) return <ErrorBlock message={error} onRetry={reload} />;
  if (!data) return null;

  const run = async (key: string, action: () => Promise<string>) => {
    setBusy(key);
    setNotice(null);
    try {
      setNotice({ tone: "success", text: await action() });
      window.scrollTo({ top: 0, behavior: "smooth" });
      reload();
      void refresh?.();
    } catch (e) {
      setNotice({ tone: "error", text: getErrorMessage(e) });
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Billing"
        description="Your plan, what you are using, and payment requests for this workspace."
      />
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <CurrentPlanCard
        data={data}
        busy={busy === "scheduled"}
        onCancelScheduled={() =>
          run("scheduled", billingService.cancelScheduledChange)
        }
      />

      {data.open_order && (
        <OpenOrderCard
          order={data.open_order}
          instructions={data.payment_instructions}
          online={data.online_payment}
          canManage={data.can_manage}
          busy={busy === "order"}
          paying={busy === "pay"}
          checking={busy === "verify"}
          onCancel={() =>
            run("order", () => billingService.cancelOrder(data.open_order!.id))
          }
          onPay={async (mobile) => {
            setBusy("pay");
            setNotice(null);
            try {
              const url = await billingService.payOnline(
                data.open_order!.id,
                mobile,
              );
              window.location.assign(url);
            } catch (e) {
              setNotice({ tone: "error", text: getErrorMessage(e) });
              setBusy(null);
            }
          }}
          onCheck={() =>
            run("verify", async () => {
              const r = await billingService.verifyPayment(data.open_order!.id);
              if (r.result !== "paid") throw new Error(r.message);
              return r.message;
            })
          }
        />
      )}

      <UsageCard data={data} />

      <PlansSection
        data={data}
        cycle={cycle}
        onCycle={setCycle}
        onChoose={setChoosing}
      />

      <OrdersCard orders={data.orders} />

      <PaymentsCard payments={data.payments} />

      <InvoicesCard
        invoices={data.invoices}
        onError={(text) => setNotice({ tone: "error", text })}
      />

      {choosing && (
        <ChangePlanModal
          plan={choosing}
          cycle={cycle}
          onClose={() => setChoosing(null)}
          onDone={(message) => {
            setChoosing(null);
            setNotice({ tone: "success", text: message });
            window.scrollTo({ top: 0, behavior: "smooth" });
            reload();
            void refresh?.();
          }}
        />
      )}
    </div>
  );
}

function CurrentPlanCard({
  data,
  busy,
  onCancelScheduled,
}: {
  data: BillingOverview;
  busy: boolean;
  onCancelScheduled: () => void;
}) {
  const sub = data.subscription;
  const effective = data.effective_plan;
  // Trial / grace ख़त्म हो गया पर scheduler अभी नहीं चला — जो सच में लागू है वही दिखाओ
  const lapsed = sub?.plan && sub.plan.id !== effective.id;

  return (
    <Card>
      <CardHeader title="Current plan" />
      <div className="grid gap-5 p-5 sm:grid-cols-3">
        <div>
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
            Plan
          </p>
          <p className="mt-1 text-xl font-semibold text-slate-900">
            {effective.name}
          </p>
          {sub && !lapsed && (
            <div className="mt-1.5 flex items-center gap-2">
              <StatusBadge status={sub.status} />
              {!effective.is_free && sub.status !== "trialing" && (
                <span className="text-xs text-slate-500">
                  {money(sub.amount, sub.currency)} /{" "}
                  {sub.billing_cycle === "yearly" ? "year" : "month"}
                </span>
              )}
            </div>
          )}
        </div>

        <div className="sm:col-span-2 space-y-1.5 text-sm text-slate-700">
          {lapsed && (
            <p>
              Your {sub?.status === "trialing" ? "trial" : "plan"} of{" "}
              <strong>{sub?.plan?.name}</strong> has ended, so the Free plan
              applies now. All your data is kept.
            </p>
          )}
          {!lapsed && sub?.status === "trialing" && (
            <p>
              Free trial ends on{" "}
              <strong>{formatDate(sub.trial_ends_at)}</strong>. To keep{" "}
              {effective.name} after that, choose it below and pay. Otherwise
              the workspace moves to the Free plan — nothing is deleted.
            </p>
          )}
          {!lapsed && sub?.status === "active" && sub.current_period_end && (
            <p>
              Current period:{" "}
              <strong>{formatDate(sub.current_period_start)}</strong> to{" "}
              <strong>{formatDate(sub.current_period_end)}</strong>.
            </p>
          )}
          {!lapsed && sub?.status === "active" && effective.is_free && (
            <p>
              You are on the Free plan. Upgrade any time to unlock more users,
              numbers and features.
            </p>
          )}
          {!lapsed && sub?.status === "past_due" && (
            <p className="text-amber-800">
              Your billing period ended on{" "}
              <strong>{formatDate(sub.current_period_end)}</strong>. Pay before{" "}
              <strong>{formatDate(sub.grace_ends_at)}</strong> to keep{" "}
              {effective.name}; after that the workspace moves to Free.
            </p>
          )}
          {sub?.scheduled_change && (
            <div className="flex flex-wrap items-center gap-3 rounded-lg bg-slate-50 px-3 py-2">
              <span>
                Changes to <strong>{sub.scheduled_change.plan.name}</strong> (
                {sub.scheduled_change.billing_cycle}) on{" "}
                {formatDate(sub.scheduled_change.at)}.
              </span>
              {data.can_manage && (
                <button
                  type="button"
                  className="text-sm font-medium text-brand-700 hover:underline disabled:opacity-60"
                  disabled={busy}
                  onClick={onCancelScheduled}
                >
                  {busy ? "Canceling…" : "Keep current plan"}
                </button>
              )}
            </div>
          )}
        </div>
      </div>
    </Card>
  );
}

function OpenOrderCard({
  order,
  instructions,
  online,
  canManage,
  busy,
  paying,
  checking,
  onCancel,
  onPay,
  onCheck,
}: {
  order: BillingOrder;
  instructions: string | null;
  online: BillingOverview["online_payment"];
  canManage: boolean;
  busy: boolean;
  paying: boolean;
  checking: boolean;
  onCancel: () => void;
  onPay: (mobile: string) => void;
  onCheck: () => void;
}) {
  const [mobile, setMobile] = useState(online.mobile ?? "");
  const validMobile = /^[6-9]\d{9}$/.test(mobile);
  const showOnline = online.enabled && canManage && order.amount > 0;

  return (
    <Card className="border-amber-200">
      <CardHeader
        title={`Payment request ${order.number}`}
        description={`Waiting for payment · expires ${formatDate(order.expires_at)}`}
        actions={
          canManage && (
            <button
              type="button"
              className={buttonClass("secondary")}
              disabled={busy}
              onClick={onCancel}
            >
              {busy && <SpinnerIcon className="size-4 animate-spin" />}
              Cancel request
            </button>
          )
        }
      />
      <div className="grid gap-5 p-5 md:grid-cols-2">
        <dl className="space-y-1.5 text-sm">
          <Row
            label="Plan"
            value={`${order.plan?.name ?? "—"} (${order.billing_cycle})`}
          />
          <Row
            label="Plan price"
            value={money(order.plan_price, order.currency)}
          />
          {order.credit > 0 && (
            <Row
              label="Credit for unused days"
              value={`− ${money(order.credit, order.currency)}`}
            />
          )}
          <Row
            label="Amount to pay"
            value={
              <strong className="text-base text-slate-900">
                {money(order.amount, order.currency)}
              </strong>
            }
          />
        </dl>
        <div className="space-y-4">
          {showOnline && (
            <form
              className="rounded-lg border border-brand-200 bg-brand-50/40 p-4 text-sm text-slate-700"
              onSubmit={(e) => {
                e.preventDefault();
                if (validMobile) onPay(mobile);
              }}
            >
              <p className="flex items-center gap-2 font-medium text-slate-900">
                Pay online (UPI)
                {online.mode === "test" && (
                  <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                    Test mode
                  </span>
                )}
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Pay with any UPI app. Your plan changes as soon as the payment
                is confirmed — no need to contact us.
              </p>
              <label
                htmlFor="pay-mobile"
                className="mt-3 block text-xs font-medium text-slate-600"
              >
                Mobile number
              </label>
              <div className="mt-1 flex flex-wrap gap-2">
                <input
                  id="pay-mobile"
                  type="tel"
                  inputMode="numeric"
                  autoComplete="tel-national"
                  maxLength={10}
                  placeholder="10-digit mobile"
                  value={mobile}
                  onChange={(e) =>
                    setMobile(e.target.value.replace(/\D/g, "").slice(0, 10))
                  }
                  className="block w-40 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm focus:border-brand-500 focus:outline-none focus:ring-4 focus:ring-brand-100"
                />
                <button
                  type="submit"
                  className={buttonClass("primary")}
                  disabled={!validMobile || paying || checking}
                >
                  {paying && <SpinnerIcon className="size-4 animate-spin" />}
                  Pay {money(order.amount, order.currency)}
                </button>
              </div>
              {mobile !== "" && !validMobile && (
                <p className="mt-1 text-xs text-rose-600">
                  Enter a valid 10-digit mobile number.
                </p>
              )}
              <button
                type="button"
                className="mt-3 inline-flex items-center gap-1.5 text-xs font-medium text-brand-700 hover:underline disabled:opacity-60"
                disabled={checking || paying}
                onClick={onCheck}
              >
                {checking && <SpinnerIcon className="size-3.5 animate-spin" />}
                Already paid? Check payment status
              </button>
            </form>
          )}
          <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-700">
            <p className="font-medium text-slate-900">
              {showOnline ? "Or pay by bank transfer / UPI ID" : "How to pay"}
            </p>
            {instructions ? (
              <p className="mt-1 whitespace-pre-line">{instructions}</p>
            ) : (
              <p className="mt-1">
                Payment details have not been set up yet. Please contact support
                to pay for this request.
              </p>
            )}
            <p className="mt-2 text-xs text-slate-500">
              Mention <strong>{order.number}</strong> with your payment. Your
              plan changes as soon as our team confirms the payment.
            </p>
          </div>
        </div>
      </div>
    </Card>
  );
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-slate-500">{label}</dt>
      <dd className="text-right text-slate-800">{value}</dd>
    </div>
  );
}

function UsageCard({ data }: { data: BillingOverview }) {
  return (
    <Card>
      <CardHeader
        title="Usage"
        description={`Limits of your ${data.effective_plan.name} plan. Data that comes in automatically (WhatsApp, Lead Ads, forms) is never blocked.`}
      />
      <ul className="grid gap-x-8 gap-y-5 p-5 sm:grid-cols-2 lg:grid-cols-3">
        {data.usage.map((u) => {
          const pct =
            u.limit === null || u.limit === 0
              ? 0
              : Math.min(100, (u.used / u.limit) * 100);
          const full = u.limit !== null && u.used >= u.limit;
          const near = !full && pct >= 80;
          return (
            <li key={u.key}>
              <div className="flex items-baseline justify-between gap-2 text-sm">
                <span className="font-medium text-slate-700">{u.label}</span>
                <span className="tabular-nums text-slate-600">
                  {formatNumber(u.used)}
                  {u.limit !== null && ` / ${formatNumber(u.limit)}`}
                </span>
              </div>
              <div
                className="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100"
                role="meter"
                aria-label={u.label}
                aria-valuemin={0}
                aria-valuemax={u.limit ?? undefined}
                aria-valuenow={u.used}
              >
                {u.limit !== null && u.limit > 0 && (
                  <div
                    className={`h-full rounded-full ${full ? "bg-rose-500" : near ? "bg-amber-500" : "bg-brand-500"}`}
                    style={{ width: `${Math.max(pct, u.used > 0 ? 2 : 0)}%` }}
                  />
                )}
              </div>
              <p
                className={`mt-1 text-xs ${full ? "text-rose-700" : "text-slate-500"}`}
              >
                {u.limit === null
                  ? "Unlimited"
                  : u.limit === 0
                    ? "Not included in this plan"
                    : full
                      ? "Limit reached — upgrade to add more"
                      : `${formatNumber(u.limit - u.used)} left`}
              </p>
            </li>
          );
        })}
      </ul>
    </Card>
  );
}

function PlansSection({
  data,
  cycle,
  onCycle,
  onChoose,
}: {
  data: BillingOverview;
  cycle: BillingCycle;
  onCycle: (c: BillingCycle) => void;
  onChoose: (p: BillingPlan) => void;
}) {
  const sub = data.subscription;
  const featureLabels = Object.fromEntries(
    data.features.map((f) => [f.key, f.label]),
  );
  const visible = data.plans.filter(
    (p) => p.is_active || p.id === sub?.plan?.id,
  );

  return (
    <section aria-labelledby="plans-heading" className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2
            id="plans-heading"
            className="text-lg font-semibold text-slate-900"
          >
            Plans
          </h2>
          <p className="text-sm text-slate-500">
            Prices in INR. Yearly billing costs less than 12 monthly payments.
          </p>
        </div>
        <div
          className="inline-flex rounded-lg border border-slate-300 bg-white p-0.5"
          role="group"
          aria-label="Billing cycle"
        >
          {(["monthly", "yearly"] as const).map((c) => (
            <button
              key={c}
              type="button"
              aria-pressed={cycle === c}
              onClick={() => onCycle(c)}
              className={`rounded-md px-3 py-1.5 text-sm font-medium capitalize ${cycle === c ? "bg-brand-600 text-white" : "text-slate-600 hover:bg-slate-50"}`}
            >
              {c}
            </button>
          ))}
        </div>
      </div>

      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        {visible.map((plan) => {
          const price =
            cycle === "yearly" ? plan.price_yearly : plan.price_monthly;
          const saving = plan.price_monthly * 12 - plan.price_yearly;
          const isCurrent =
            sub?.plan?.id === plan.id &&
            data.effective_plan.id === plan.id &&
            (plan.is_free || sub.billing_cycle === cycle);
          const label = isCurrent
            ? sub?.status === "trialing"
              ? `Pay for ${plan.name}`
              : sub?.status === "past_due"
                ? "Renew now"
                : "Current plan"
            : plan.is_free
              ? "Switch to Free"
              : `Choose ${plan.name}`;
          const disabled =
            !data.can_manage ||
            (isCurrent && sub?.status === "active") ||
            (!plan.is_active && sub?.plan?.id !== plan.id);

          return (
            <Card
              key={plan.id}
              className={`flex flex-col ${isCurrent ? "ring-2 ring-brand-500" : ""}`}
            >
              <div className="border-b border-slate-100 p-5">
                <div className="flex items-center justify-between gap-2">
                  <h3 className="text-base font-semibold text-slate-900">
                    {plan.name}
                  </h3>
                  {isCurrent && (
                    <span className="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700">
                      {sub?.status === "trialing" ? "On trial" : "Current"}
                    </span>
                  )}
                </div>
                {plan.description && (
                  <p className="mt-1 text-sm text-slate-500">
                    {plan.description}
                  </p>
                )}
                <p className="mt-3">
                  <span className="text-2xl font-semibold text-slate-900">
                    {money(price, plan.currency)}
                  </span>
                  {!plan.is_free && (
                    <span className="text-sm text-slate-500">
                      {" "}
                      / {cycle === "yearly" ? "year" : "month"}
                    </span>
                  )}
                </p>
                {!plan.is_free && cycle === "yearly" && saving > 0 && (
                  <p className="mt-0.5 text-xs text-emerald-700">
                    Save {money(saving, plan.currency)} a year
                  </p>
                )}
                {!plan.is_free && plan.trial_days > 0 && !sub && (
                  <p className="mt-0.5 text-xs text-slate-500">
                    {plan.trial_days}-day free trial
                  </p>
                )}
              </div>
              <div className="flex-1 space-y-4 p-5 text-sm">
                <ul className="space-y-1.5">
                  {(Object.keys(LIMIT_LABELS) as LimitKey[]).map((k) => (
                    <li key={k} className="flex justify-between gap-2">
                      <span className="text-slate-500">{LIMIT_LABELS[k]}</span>
                      <span className="font-medium tabular-nums text-slate-800">
                        {limitText(plan.limits[k])}
                      </span>
                    </li>
                  ))}
                </ul>
                <ul className="space-y-1.5 border-t border-slate-100 pt-4">
                  {Object.entries(plan.features).map(([key, on]) => (
                    <li
                      key={key}
                      className={`flex items-center gap-2 ${on ? "text-slate-800" : "text-slate-400"}`}
                    >
                      {on ? (
                        <CheckIcon
                          className="size-4 shrink-0 text-brand-600"
                          aria-hidden
                        />
                      ) : (
                        <CloseIcon className="size-4 shrink-0" aria-hidden />
                      )}
                      <span>
                        {featureLabels[key] ?? key}
                        <span className="sr-only">
                          {on ? " — included" : " — not included"}
                        </span>
                      </span>
                    </li>
                  ))}
                </ul>
              </div>
              <div className="p-5 pt-0">
                <button
                  type="button"
                  className={`w-full ${buttonClass(isCurrent || plan.is_free ? "secondary" : "primary")}`}
                  disabled={disabled}
                  onClick={() => onChoose(plan)}
                >
                  {label}
                </button>
              </div>
            </Card>
          );
        })}
      </div>
      {!data.can_manage && (
        <p className="text-sm text-slate-500">
          Only the workspace owner can change the plan.
        </p>
      )}
    </section>
  );
}

function ChangePlanModal({
  plan,
  cycle,
  onClose,
  onDone,
}: {
  plan: BillingPlan;
  cycle: BillingCycle;
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const quoteData = useApiData<PlanQuote>(
    () => billingService.quote(plan.id, cycle),
    `quote-${plan.id}-${cycle}`,
  );
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const q = quoteData.data;

  const confirm = async () => {
    setSaving(true);
    setError(null);
    try {
      onDone(await billingService.change(plan.id, cycle));
    } catch (e) {
      setError(getErrorMessage(e));
      setSaving(false);
    }
  };

  return (
    <Modal title={`Change to ${plan.name}`} open onClose={onClose}>
      {quoteData.loading && !q && <LoadingBlock label="Checking…" />}
      {quoteData.error && <Notice tone="error">{quoteData.error}</Notice>}
      {q && (
        <div className="space-y-4 text-sm">
          <p className="text-slate-700">{q.message}</p>
          {q.action === "order" && (
            <dl className="space-y-1.5 rounded-lg bg-slate-50 p-4">
              <Row
                label={`${plan.name} (${cycle})`}
                value={money(Number(q.plan_price), q.currency)}
              />
              {Number(q.credit) > 0 && (
                <Row
                  label="Credit for unused days"
                  value={`− ${money(Number(q.credit), q.currency)}`}
                />
              )}
              <Row
                label="Amount to pay"
                value={
                  <strong className="text-slate-900">
                    {money(Number(q.amount), q.currency)}
                  </strong>
                }
              />
            </dl>
          )}
          {q.action === "order" && (
            <p className="text-xs text-slate-500">
              This creates a payment request. Nothing is charged automatically.
            </p>
          )}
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
              type="button"
              className={buttonClass("primary")}
              disabled={saving}
              onClick={confirm}
            >
              {saving && <SpinnerIcon className="size-4 animate-spin" />}
              {q.action === "order"
                ? "Create payment request"
                : q.action === "schedule"
                  ? "Schedule change"
                  : "Switch now"}
            </button>
          </div>
        </div>
      )}
    </Modal>
  );
}

function OrdersCard({ orders }: { orders: BillingOrder[] }) {
  return (
    <Card>
      <CardHeader
        title="Payment requests"
        description="The last 20 requests for this workspace."
      />
      {orders.length === 0 ? (
        <EmptyBlock
          title="No payment requests yet"
          description="A request appears here when you choose a paid plan."
        />
      ) : (
        <div className="overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
              <tr>
                <th className="px-5 py-2.5">Number</th>
                <th className="px-5 py-2.5">Plan</th>
                <th className="px-5 py-2.5 text-right">Amount</th>
                <th className="px-5 py-2.5">Status</th>
                <th className="px-5 py-2.5">Date</th>
                <th className="px-5 py-2.5">Reference</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {orders.map((o) => (
                <tr key={o.id}>
                  <td className="px-5 py-3 font-medium text-slate-900">
                    {o.number}
                  </td>
                  <td className="px-5 py-3 text-slate-700">
                    {o.plan?.name ?? "—"}{" "}
                    <span className="text-slate-500">
                      ({o.billing_cycle}, {o.kind})
                    </span>
                  </td>
                  <td className="px-5 py-3 text-right tabular-nums text-slate-800">
                    {money(o.amount, o.currency)}
                  </td>
                  <td className="px-5 py-3">
                    <StatusBadge status={o.status} />
                  </td>
                  <td className="px-5 py-3 text-slate-600">
                    {formatDate(o.paid_at ?? o.created_at)}
                  </td>
                  <td className="px-5 py-3 text-slate-600">
                    {o.payment_reference ?? o.cancel_reason ?? "—"}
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

const PAYMENT_STATUS: Record<BillingPayment["status"], string> = {
  created: "Started",
  pending: "Waiting",
  success: "Paid",
  failed: "Failed",
  review: "Under review",
};

const METHOD_LABEL: Record<string, string> = {
  upi: "UPI",
  bank_transfer: "Bank transfer",
  cash: "Cash",
  cheque: "Cheque",
  other: "Other",
};

function PaymentsCard({ payments }: { payments: BillingPayment[] }) {
  return (
    <Card>
      <CardHeader
        title="Payment history"
        description="Every payment attempt for this workspace, including failed ones and refunds."
      />
      {payments.length === 0 ? (
        <EmptyBlock
          title="No payments yet"
          description="Payments appear here once you pay a request."
        />
      ) : (
        <div className="overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
              <tr>
                <th className="px-5 py-2.5">Date</th>
                <th className="px-5 py-2.5">Request</th>
                <th className="px-5 py-2.5">Method</th>
                <th className="px-5 py-2.5 text-right">Amount</th>
                <th className="px-5 py-2.5">Status</th>
                <th className="px-5 py-2.5">Reference / note</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {payments.map((p) => (
                <tr key={p.id} className="align-top">
                  <td className="whitespace-nowrap px-5 py-3 text-slate-600">
                    {formatDate(p.paid_at ?? p.created_at)}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3 text-slate-700">
                    {p.order_number ?? "—"}
                  </td>
                  <td className="px-5 py-3 text-slate-700">
                    {p.gateway === "websikhpay"
                      ? "UPI (online)"
                      : (METHOD_LABEL[p.method ?? ""] ?? p.method ?? "—")}
                    {p.mode === "test" && (
                      <span className="ml-1.5 rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-800">
                        Test
                      </span>
                    )}
                  </td>
                  <td className="px-5 py-3 text-right tabular-nums text-slate-800">
                    {money(p.amount, p.currency)}
                  </td>
                  <td className="px-5 py-3">
                    <span
                      className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${
                        p.status === "success"
                          ? "bg-emerald-50 text-emerald-700 ring-emerald-600/20"
                          : p.status === "failed"
                            ? "bg-rose-50 text-rose-700 ring-rose-600/20"
                            : p.status === "review"
                              ? "bg-amber-50 text-amber-800 ring-amber-600/20"
                              : "bg-slate-100 text-slate-700 ring-slate-500/20"
                      }`}
                    >
                      {PAYMENT_STATUS[p.status]}
                    </span>
                    {p.refund.status !== "none" && (
                      <p className="mt-1 text-xs text-slate-600">
                        Refund{" "}
                        {p.refund.status === "processed"
                          ? `of ${money(p.refund.amount, p.currency)} sent ${formatDate(p.refund.refunded_at)}`
                          : p.refund.status === "pending"
                            ? `of ${money(p.refund.amount, p.currency)} in progress`
                            : "failed — our team will contact you"}
                      </p>
                    )}
                  </td>
                  <td className="px-5 py-3 text-slate-600">
                    {p.reference && <p>{p.reference}</p>}
                    {p.status !== "success" && p.failure_reason && (
                      <p className="text-xs text-slate-500">
                        {p.status === "review"
                          ? "Our team is checking this payment and will update your plan or refund it."
                          : p.failure_reason}
                      </p>
                    )}
                    {p.refund.status === "processed" && p.refund.reference && (
                      <p className="text-xs text-slate-500">
                        Refund ref {p.refund.reference}
                      </p>
                    )}
                    {!p.reference && !p.failure_reason && "—"}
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

function InvoicesCard({
  invoices,
  onError,
}: {
  invoices: BillingInvoice[];
  onError: (message: string) => void;
}) {
  const [downloading, setDownloading] = useState<string | null>(null);

  const download = async (inv: BillingInvoice) => {
    setDownloading(inv.id);
    try {
      await billingService.downloadInvoice(inv.id, inv.number);
    } catch (e) {
      onError(getErrorMessage(e));
    } finally {
      setDownloading(null);
    }
  };

  return (
    <Card>
      <CardHeader
        title="Invoices"
        description="An invoice is created for every confirmed payment."
      />
      {invoices.length === 0 ? (
        <EmptyBlock
          title="No invoices yet"
          description="Your first invoice appears after a payment is confirmed."
        />
      ) : (
        <ul className="divide-y divide-slate-100">
          {invoices.map((inv) => (
            <li
              key={inv.id}
              className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm"
            >
              <div>
                <p className="font-medium text-slate-900">
                  {inv.number}
                  {inv.mode === "test" && (
                    <span className="ml-2 rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-800">
                      Test — not valid
                    </span>
                  )}
                </p>
                <p className="text-xs text-slate-500">
                  {formatDate(inv.issued_at)} · {inv.description}
                </p>
              </div>
              <div className="flex items-center gap-4">
                <span className="tabular-nums font-medium text-slate-900">
                  {money(inv.total, inv.currency)}
                </span>
                <button
                  type="button"
                  className={buttonClass("secondary")}
                  disabled={downloading === inv.id}
                  onClick={() => void download(inv)}
                >
                  {downloading === inv.id ? (
                    <SpinnerIcon className="size-4 animate-spin" />
                  ) : (
                    <DownloadIcon className="size-4" />
                  )}
                  PDF
                </button>
              </div>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
