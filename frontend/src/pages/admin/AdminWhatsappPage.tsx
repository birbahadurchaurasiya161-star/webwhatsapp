import { useState } from "react";
import { Link, useSearchParams } from "react-router";
import { AlertIcon } from "@/components/icons";
import {
  Card,
  EmptyBlock,
  ErrorBlock,
  LoadingBlock,
  PageHeader,
  Pagination,
} from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import {
  formatDate,
  formatDateTime,
  formatNumber,
  pageInfo,
} from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { selectClass } from "@/lib/uiStyles";
import { adminOpsService } from "@/services/adminOpsService";
import type { AdminWhatsappAccount } from "@/types/adminOps";

/**
 * Super Admin → WhatsApp: हर business का Meta WhatsApp Cloud API connection — सिर्फ़ देखना।
 * Status, quality और template status वही जो Meta से sync हुआ; token कभी नहीं दिखता।
 */

const ACCOUNT_STYLE: Record<string, string> = {
  active: "bg-emerald-50 text-emerald-700 ring-emerald-600/20",
  pending: "bg-slate-100 text-slate-700 ring-slate-500/20",
  disconnected: "bg-slate-100 text-slate-700 ring-slate-500/20",
  restricted: "bg-amber-50 text-amber-800 ring-amber-600/20",
  banned: "bg-rose-50 text-rose-700 ring-rose-600/20",
  error: "bg-rose-50 text-rose-700 ring-rose-600/20",
};

const QUALITY_STYLE: Record<string, string> = {
  green: "text-emerald-700",
  yellow: "text-amber-700",
  red: "text-rose-700",
  unknown: "text-slate-500",
};

function problems(a: AdminWhatsappAccount): string[] {
  const out: string[] = [];
  if (a.status === "error") out.push("Needs reconnect");
  if (a.status === "restricted" || a.status === "banned")
    out.push(`Account ${a.status} by Meta`);
  if (a.token_expiring)
    out.push(`Token expires ${formatDate(a.token_expires_at)}`);
  if (!a.webhook_subscribed_at) out.push("Webhooks not subscribed");
  if (a.api_errors_24h > 0) out.push(`${a.api_errors_24h} API error(s) in 24h`);
  return out;
}

export function AdminWhatsappPage() {
  const [params, setParams] = useSearchParams();
  const status = params.get("status") ?? "";
  const search = params.get("search") ?? "";
  const page = Number(params.get("page") ?? 1);
  const [searchText, setSearchText] = useState(search);

  const { data, error, loading, reload } = useApiData(
    () => adminOpsService.whatsapp({ status, search, page }),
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
  const info = data ? pageInfo(data) : null;
  const s = data?.summary;

  return (
    <div className="space-y-6">
      <PageHeader
        title="WhatsApp integrations"
        description="Every business's WhatsApp Business (Cloud API) connection, as last reported by Meta. Read-only — businesses reconnect from their own Integrations page."
      />

      {s && (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <Card className="p-5">
            <p className="text-sm font-medium text-slate-500">
              Connected accounts
            </p>
            <p className="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">
              {formatNumber(s.accounts_by_status.active ?? 0)}
              <span className="text-base font-normal text-slate-500">
                {" "}
                /{" "}
                {formatNumber(
                  Object.values(s.accounts_by_status).reduce(
                    (a, b) => a + b,
                    0,
                  ),
                )}
              </span>
            </p>
            <p className="mt-2 text-xs text-slate-500">
              {(s.accounts_by_status.error ?? 0) +
                (s.accounts_by_status.restricted ?? 0) +
                (s.accounts_by_status.banned ?? 0)}{" "}
              need reconnect or are restricted
            </p>
          </Card>
          <Card className="p-5">
            <p className="text-sm font-medium text-slate-500">Phone numbers</p>
            <p className="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">
              {formatNumber(s.numbers_total)}
            </p>
            <p className="mt-2 text-xs text-slate-500">
              Quality:{" "}
              <span className={QUALITY_STYLE.green}>
                {s.numbers_by_quality.green ?? 0} green
              </span>{" "}
              ·{" "}
              <span className={QUALITY_STYLE.yellow}>
                {s.numbers_by_quality.yellow ?? 0} yellow
              </span>{" "}
              ·{" "}
              <span className={QUALITY_STYLE.red}>
                {s.numbers_by_quality.red ?? 0} red
              </span>
            </p>
          </Card>
          <Card className="p-5">
            <p className="text-sm font-medium text-slate-500">
              API errors (24 h)
            </p>
            <p className="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">
              {formatNumber(s.api_errors_24h)}
            </p>
            <p className="mt-2 text-xs text-slate-500">
              Failed calls to the Meta Graph API
            </p>
          </Card>
          <Card className="p-5">
            <p className="text-sm font-medium text-slate-500">
              Last webhook from Meta
            </p>
            <p className="mt-2 text-lg font-semibold text-slate-900">
              {s.last_webhook_at ? formatDateTime(s.last_webhook_at) : "Never"}
            </p>
            <p className="mt-2 text-xs text-slate-500">
              {s.webhook_not_subscribed} account(s) without webhooks ·{" "}
              {s.token_expiring_7d} token(s) expiring in 7 days
            </p>
          </Card>
        </div>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Account status"
          value={status}
          onChange={(e) => update({ status: e.target.value })}
          className={selectClass}
        >
          <option value="">All accounts</option>
          <option value="attention">Needs attention</option>
          <option value="active">Active</option>
          <option value="error">Needs reconnect</option>
          <option value="restricted">Restricted</option>
          <option value="banned">Banned</option>
          <option value="disconnected">Disconnected</option>
          <option value="pending">Pending</option>
        </select>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            update({ search: searchText.trim() });
          }}
        >
          <input
            type="search"
            aria-label="Search WhatsApp accounts"
            placeholder="Business, account name or WABA ID"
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
            title="No WhatsApp accounts"
            description="Accounts appear here once businesses connect WhatsApp."
          />
        ) : (
          <ul className="divide-y divide-slate-100">
            {data.data.map((a) => {
              const issues = problems(a);
              return (
                <li
                  key={a.id}
                  className="grid gap-4 px-5 py-4 text-sm lg:grid-cols-[1.2fr_1fr_1fr]"
                >
                  <div>
                    <div className="flex flex-wrap items-center gap-2">
                      {a.tenant ? (
                        <Link
                          to={`/admin/businesses/${a.tenant.id}`}
                          className="font-medium text-brand-700 hover:underline"
                        >
                          {a.tenant.name}
                        </Link>
                      ) : (
                        <span className="font-medium">—</span>
                      )}
                      <span
                        className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${ACCOUNT_STYLE[a.status ?? ""] ?? ACCOUNT_STYLE.pending}`}
                      >
                        {a.status === "error" ? "needs reconnect" : a.status}
                      </span>
                    </div>
                    <p className="text-slate-700">
                      {a.name ?? "Unnamed account"}
                    </p>
                    <p className="text-xs text-slate-500">
                      WABA {a.waba_id ?? "—"} ·{" "}
                      {a.connection_method ?? "manual"}
                      {a.account_review_status &&
                        ` · review ${a.account_review_status.toLowerCase()}`}
                      {a.business_verification_status &&
                        ` · verification ${a.business_verification_status.toLowerCase()}`}
                    </p>
                    {issues.length > 0 && (
                      <ul className="mt-2 space-y-0.5 text-xs text-amber-800">
                        {issues.map((i) => (
                          <li key={i} className="flex items-center gap-1">
                            <AlertIcon className="size-3.5" />
                            {i}
                          </li>
                        ))}
                      </ul>
                    )}
                    {a.last_error && (
                      <p className="mt-1 text-xs text-rose-700">
                        {a.last_error}
                      </p>
                    )}
                  </div>
                  <div>
                    <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
                      Numbers
                    </p>
                    {a.numbers.length === 0 ? (
                      <p className="text-slate-500">None</p>
                    ) : (
                      <ul className="mt-1 space-y-1">
                        {a.numbers.map((n, i) => (
                          <li key={`${n.display_phone_number}-${i}`}>
                            <span className="text-slate-800">
                              {n.display_phone_number ?? "—"}
                            </span>
                            {n.is_test_number && (
                              <span className="ml-1 text-xs text-slate-500">
                                (test)
                              </span>
                            )}
                            <span className="block text-xs text-slate-500">
                              {n.status} · quality{" "}
                              <span
                                className={
                                  QUALITY_STYLE[
                                    n.quality_rating ?? "unknown"
                                  ] ?? QUALITY_STYLE.unknown
                                }
                              >
                                {n.quality_rating ?? "unknown"}
                              </span>
                              {n.messaging_limit_tier &&
                                ` · ${n.messaging_limit_tier}`}
                            </span>
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                  <div className="text-xs text-slate-600">
                    <p className="font-medium uppercase tracking-wide text-slate-500">
                      Templates (from Meta)
                    </p>
                    <p className="mt-1 text-sm text-slate-800">
                      {a.templates.approved} approved · {a.templates.pending}{" "}
                      pending · {a.templates.rejected} rejected
                    </p>
                    <p className="mt-2">
                      Last webhook:{" "}
                      {a.last_webhook_at
                        ? formatDateTime(a.last_webhook_at)
                        : "never"}
                    </p>
                    <p>
                      Health check:{" "}
                      {a.last_health_check_at
                        ? formatDateTime(a.last_health_check_at)
                        : "not yet"}
                    </p>
                    <p>
                      Token:{" "}
                      {a.token_expires_at
                        ? `expires ${formatDate(a.token_expires_at)}`
                        : "no expiry"}
                    </p>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
        {info && info.lastPage > 1 && (
          <Pagination {...info} onPage={(p) => update({ page: String(p) })} />
        )}
      </Card>
    </div>
  );
}
