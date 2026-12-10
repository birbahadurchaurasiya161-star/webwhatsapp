/** Billing / subscription types — backend: BillingController (docs/BILLING.md) */
export type BillingCycle = "monthly" | "yearly";
export type LimitKey =
  | "max_users"
  | "max_whatsapp_numbers"
  | "max_contacts"
  | "max_leads"
  | "max_campaigns_per_month";

export interface BillingPlan {
  id: number;
  slug: string;
  name: string;
  description: string | null;
  price_monthly: number;
  price_yearly: number;
  currency: string;
  trial_days: number;
  is_free: boolean;
  is_active: boolean;
  /** null = unlimited, 0 = not included */
  limits: Record<LimitKey, number | null>;
  features: Record<string, boolean>;
}

export interface BillingSubscription {
  plan: { id: number; name: string; slug: string } | null;
  status: "trialing" | "active" | "past_due" | "canceled" | "expired";
  billing_cycle: BillingCycle;
  amount: number;
  currency: string;
  trial_ends_at: string | null;
  current_period_start: string | null;
  current_period_end: string | null;
  grace_ends_at: string | null;
  scheduled_change: {
    plan: { id: number; name: string };
    billing_cycle: BillingCycle;
    at: string | null;
  } | null;
}

export interface BillingOrder {
  id: string;
  number: string;
  kind: "new" | "upgrade" | "renewal" | "downgrade";
  plan: { id: number; name: string } | null;
  billing_cycle: BillingCycle;
  plan_price: number;
  credit: number;
  amount: number;
  currency: string;
  status: "pending" | "paid" | "canceled" | "expired";
  expires_at: string | null;
  payment_method: string | null;
  payment_reference: string | null;
  paid_at: string | null;
  cancel_reason: string | null;
  created_at: string | null;
}

export interface BillingOverview {
  subscription: BillingSubscription | null;
  effective_plan: BillingPlan;
  usage: { key: LimitKey; label: string; used: number; limit: number | null }[];
  features: {
    key: string;
    label: string;
    description: string;
    enabled: boolean;
  }[];
  plans: BillingPlan[];
  open_order: BillingOrder | null;
  orders: BillingOrder[];
  payment_instructions: string | null;
  /** Online (UPI) payment — WebsikhPay configured हो तो enabled; mobile = profile / workspace से */
  online_payment: {
    enabled: boolean;
    mode: "test" | "live";
    mobile: string | null;
  };
  payments: BillingPayment[];
  invoices: BillingInvoice[];
  grace_days: number;
  can_manage: boolean;
}

export interface PlanQuote {
  action: "switch_now" | "schedule" | "order";
  kind: BillingOrder["kind"] | null;
  plan_price: string;
  credit: string;
  amount: string;
  currency: string;
  effective_at: string | null;
  message: string;
}

export interface AdminBillingOrder extends BillingOrder {
  tenant: { id: string; name: string; email: string | null } | null;
  confirmed_by: string | null;
}

export type OnlinePaymentResult =
  "paid" | "pending" | "failed" | "not_found" | "needs_review";

export type RefundStatus = "none" | "pending" | "processed" | "failed";

/** हर payment कोशिश (gateway / manual) — card / UPI details कभी नहीं, सिर्फ़ UTR */
export interface BillingPayment {
  id: string;
  order_number: string | null;
  gateway: "websikhpay" | "manual";
  mode: "test" | "live" | null;
  method: string | null;
  amount: number;
  currency: string;
  status: "created" | "pending" | "success" | "failed" | "review";
  reference: string | null;
  failure_reason: string | null;
  paid_at: string | null;
  created_at: string | null;
  refund: {
    status: RefundStatus;
    amount: number;
    reference: string | null;
    reason: string | null;
    refunded_at: string | null;
  };
}

export interface BillingInvoice {
  id: string;
  number: string;
  mode: "test" | "live";
  issued_at: string | null;
  description: string | null;
  total: number;
  currency: string;
}

export interface AdminPayment extends BillingPayment {
  gateway_order_id: string | null;
  tenant: { id: string; name: string; email: string | null } | null;
  invoice: { id: string; number: string } | null;
}

export interface GatewayStatus {
  name: string;
  mode: "test" | "live";
  enabled: boolean;
  problem: string | null;
  callback_url: string;
}
