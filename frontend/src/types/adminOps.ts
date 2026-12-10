/** Super Admin (Step 36): subscriptions, payment reports, WhatsApp status, system monitoring */

export interface PageMeta {
  current_page: number;
  last_page: number;
  total: number;
  from: number | null;
  to: number | null;
}

export type SubscriptionStatusValue =
  "trialing" | "active" | "past_due" | "canceled" | "expired";

export interface AdminSubscriptionRow {
  id: number;
  tenant: {
    id: string;
    name: string;
    email: string | null;
    status: string | null;
  } | null;
  plan: { name: string; slug: string } | null;
  status: SubscriptionStatusValue;
  billing_cycle: "monthly" | "yearly" | null;
  amount: number;
  currency: string;
  trial_ends_at: string | null;
  current_period_end: string | null;
  canceled_at: string | null;
  scheduled_change: {
    plan: string;
    billing_cycle: string | null;
    at: string | null;
  } | null;
  open_order: { number: string; amount: number } | null;
}

export interface AdminSubscriptionsResponse {
  data: AdminSubscriptionRow[];
  meta: PageMeta;
  summary: {
    by_status: Record<SubscriptionStatusValue, number>;
    expiring_7d: number;
    open_orders: number;
  };
}

export interface ReportGroup {
  label: string;
  amount: number;
  payments: number;
}

export interface PaymentReport {
  range: { from: string; to: string; timezone: string };
  currency: string;
  totals: {
    collected: number;
    refunded: number;
    net: number;
    payments: number;
    average: number;
    failed: number;
    review: { count: number; amount: number };
    refunds_pending: { count: number; amount: number };
    test_payments_excluded: number;
  };
  by_month: {
    month: string;
    collected: number;
    refunded: number;
    net: number;
    payments: number;
  }[];
  by_plan: ReportGroup[];
  by_method: ReportGroup[];
  by_kind: ReportGroup[];
  top_businesses: {
    id: string | null;
    name: string;
    amount: number;
    payments: number;
  }[];
}

export interface AdminWhatsappAccount {
  id: number;
  tenant: { id: string; name: string; status: string | null } | null;
  name: string | null;
  waba_id: string | null;
  connection_method: string | null;
  status: string | null;
  account_review_status: string | null;
  business_verification_status: string | null;
  token_expires_at: string | null;
  token_expiring: boolean;
  webhook_subscribed_at: string | null;
  last_webhook_at: string | null;
  last_health_check_at: string | null;
  last_synced_at: string | null;
  last_error: string | null;
  api_errors_24h: number;
  templates: {
    approved: number;
    pending: number;
    rejected: number;
    other: number;
  };
  numbers: {
    display_phone_number: string | null;
    verified_name: string | null;
    status: string | null;
    quality_rating: string | null;
    messaging_limit_tier: string | null;
    is_test_number: boolean;
  }[];
}

export interface AdminWhatsappResponse {
  data: AdminWhatsappAccount[];
  meta: PageMeta;
  summary: {
    accounts_by_status: Record<string, number>;
    numbers_by_quality: Record<string, number>;
    numbers_total: number;
    token_expiring_7d: number;
    webhook_not_subscribed: number;
    api_errors_24h: number;
    last_webhook_at: string | null;
  };
}

export type CheckStatus = "ok" | "warning" | "error";

export interface SystemOverview {
  checks: { key: string; label: string; status: CheckStatus; detail: string }[];
  errors: {
    log_errors_24h: number;
    failed_jobs_total: number;
    failed_jobs_24h: number;
    webhooks_failed_24h: number;
    webhooks_invalid_signature_24h: number;
    whatsapp_api_errors_24h: number;
    payments_failed_7d: number;
    payments_review: number;
  };
  recent_webhook_failures: {
    id: number;
    source: string;
    event_type: string | null;
    status: string | null;
    signature_valid: boolean;
    attempts: number;
    error: string;
    tenant: { id: string; name: string } | null;
    received_at: string | null;
  }[];
  recent_api_errors: {
    id: number;
    operation: string | null;
    http_status: number | null;
    error_kind: string | null;
    error_code: string | number | null;
    error_message: string;
    tenant: { id: string; name: string } | null;
    created_at: string | null;
  }[];
  generated_at: string;
}

export interface LogEntry {
  time: string | null;
  level: string;
  environment: string;
  message: string;
  trace: string;
}

export interface LogsResponse {
  data: LogEntry[];
  meta: {
    file: string | null;
    size: number;
    modified_at: string | null;
    scanned_bytes: number;
    truncated: boolean;
  };
}

export interface FailedJob {
  id: string;
  job: string;
  queue: string;
  connection: string;
  attempts: number | null;
  exception: string;
  failed_at: string;
}
