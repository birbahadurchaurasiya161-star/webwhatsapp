import { useState, type FormEvent } from "react";
import {
  AlertIcon,
  ChatBubbleIcon,
  CheckIcon,
  CloseIcon,
  RefreshIcon,
  SpinnerIcon,
} from "@/components/icons";
import { Card, ErrorBlock, LoadingBlock, Modal } from "@/components/ui/panel";
import { useApiData } from "@/hooks/useApiData";
import { getErrorMessage } from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import {
  EmbeddedSignupCancelled,
  startEmbeddedSignup,
} from "@/lib/metaEmbeddedSignup";
import { buttonClass } from "@/lib/uiStyles";
import { whatsappService } from "@/services/whatsappService";
import type {
  WhatsAppAccount,
  WhatsAppApiLog,
  WhatsAppNumber,
  WhatsAppResult,
  WhatsAppWebhookEvents,
} from "@/types/whatsapp";

const ACCOUNT_STATUS: Record<
  WhatsAppAccount["status"],
  { label: string; tone: string }
> = {
  active: {
    label: "Connected",
    tone: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  },
  error: {
    label: "Needs reconnect",
    tone: "bg-amber-50 text-amber-700 ring-amber-200",
  },
  restricted: {
    label: "Restricted by Meta",
    tone: "bg-rose-50 text-rose-700 ring-rose-200",
  },
  banned: {
    label: "Banned by Meta",
    tone: "bg-rose-50 text-rose-700 ring-rose-200",
  },
  pending: {
    label: "Pending",
    tone: "bg-slate-100 text-slate-700 ring-slate-200",
  },
  disconnected: {
    label: "Disconnected",
    tone: "bg-slate-100 text-slate-700 ring-slate-200",
  },
};

const QUALITY: Record<WhatsAppNumber["quality_rating"], string> = {
  green: "text-emerald-700",
  yellow: "text-amber-700",
  red: "text-rose-700",
  unknown: "text-slate-500",
};

function Badge({
  className,
  children,
}: {
  className: string;
  children: React.ReactNode;
}) {
  return (
    <span
      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ${className}`}
    >
      {children}
    </span>
  );
}

function Check({ ok, children }: { ok: boolean; children: React.ReactNode }) {
  return (
    <li className="flex items-start gap-2">
      {ok ? (
        <CheckIcon className="mt-0.5 size-4 shrink-0 text-emerald-600" />
      ) : (
        <CloseIcon className="mt-0.5 size-4 shrink-0 text-rose-500" />
      )}
      <span>{children}</span>
    </li>
  );
}

/**
 * Integrations → WhatsApp Business (Cloud API)।
 * Meta developer test setup / system user token से connect; health, reconnect, disconnect, API logs।
 * कोई Meta approval अपने-आप नहीं माना जाता — जो status Meta दे वही दिखता है।
 */
export function WhatsAppCard({
  onNotice,
}: {
  onNotice: (tone: "success" | "error", text: string) => void;
}) {
  const { data, error, loading, reload, setData } = useApiData(
    () => whatsappService.overview(),
    "whatsapp-connection",
  );
  const [busy, setBusy] = useState<string | null>(null);
  const [connectOpen, setConnectOpen] = useState(false);
  const [reconnecting, setReconnecting] = useState<WhatsAppAccount | null>(
    null,
  );
  const [disconnecting, setDisconnecting] = useState<WhatsAppAccount | null>(
    null,
  );
  const [registering, setRegistering] = useState<WhatsAppNumber | null>(null);
  const [logsFor, setLogsFor] = useState<WhatsAppAccount | null>(null);
  const [showGuide, setShowGuide] = useState(false);
  const [eventsOpen, setEventsOpen] = useState(false);

  async function run(
    key: string,
    action: () => Promise<WhatsAppResult>,
  ): Promise<boolean> {
    setBusy(key);
    try {
      const res = await action();
      setData((d) => (d ? { ...d, accounts: res.data } : d));
      onNotice(res.tone ?? "success", res.message);
      return true;
    } catch (e) {
      onNotice("error", getErrorMessage(e));
      return false;
    } finally {
      setBusy(null);
    }
  }

  const setup = data?.setup;
  const canManage = Boolean(data?.canManage);
  const signupReady = Boolean(
    setup?.provider_configured &&
    setup.embedded_signup_configured &&
    setup.app_id &&
    setup.embedded_signup_config_id,
  );

  /** Meta's official Embedded Signup popup → backend code exchange */
  async function connectWithFacebook() {
    if (!setup?.app_id || !setup.embedded_signup_config_id) return;
    setBusy("signup");
    try {
      const result = await startEmbeddedSignup({
        appId: setup.app_id,
        configId: setup.embedded_signup_config_id,
        graphVersion: setup.graph_version,
      });
      const res = await whatsappService.signup(result);
      setData((d) => (d ? { ...d, accounts: res.data } : d));
      onNotice(
        res.tone ?? "success",
        `${res.message} Register each new number with a 6-digit PIN to start sending.`,
      );
    } catch (e) {
      if (e instanceof EmbeddedSignupCancelled) onNotice("error", e.message);
      else onNotice("error", getErrorMessage(e));
    } finally {
      setBusy(null);
    }
  }

  return (
    <Card>
      <div className="flex flex-col gap-4 border-b border-slate-100 p-5 lg:flex-row lg:items-start lg:justify-between">
        <div className="flex min-w-0 gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600">
            <ChatBubbleIcon className="size-5" />
          </span>
          <div>
            <h2 className="text-base font-semibold text-slate-900">
              WhatsApp Business (Cloud API)
            </h2>
            <p className="mt-0.5 text-sm text-slate-600">
              Connect your WhatsApp Business Account through Meta’s official
              Cloud API. Each workspace uses its own account and numbers.
            </p>
          </div>
        </div>
        <div className="flex shrink-0 gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={() => setShowGuide((v) => !v)}
          >
            {showGuide ? "Hide setup guide" : "Setup guide"}
          </button>
          {canManage && (data?.accounts.length ?? 0) > 0 && (
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={() => setEventsOpen(true)}
            >
              Webhook events
            </button>
          )}
          {canManage && signupReady && (
            <button
              type="button"
              className={buttonClass("primary")}
              onClick={() => void connectWithFacebook()}
              disabled={busy !== null}
            >
              {busy === "signup" && (
                <SpinnerIcon className="size-4 animate-spin" />
              )}
              Connect with Facebook
            </button>
          )}
          {canManage && (
            <button
              type="button"
              className={buttonClass(signupReady ? "secondary" : "primary")}
              onClick={() => setConnectOpen(true)}
              disabled={!setup?.provider_configured}
            >
              {signupReady ? "Use access token" : "Connect account"}
            </button>
          )}
        </div>
      </div>

      <div className="space-y-4 p-5">
        {loading && !data ? (
          <LoadingBlock label="Loading WhatsApp…" />
        ) : error || !data || !setup ? (
          <ErrorBlock
            message={error ?? "Could not load WhatsApp."}
            onRetry={reload}
          />
        ) : (
          <>
            {!setup.provider_configured && (
              <p className="flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                <AlertIcon className="mt-0.5 size-4 shrink-0" />
                The platform’s Meta app is not configured yet (META_APP_ID /
                META_APP_SECRET). WhatsApp cannot be connected until the
                platform owner sets it up.
              </p>
            )}

            {showGuide && (
              <div className="grid gap-4 rounded-lg bg-slate-50 p-4 text-sm text-slate-700 lg:grid-cols-2">
                <div>
                  <h3 className="font-semibold text-slate-900">
                    Platform Meta app
                  </h3>
                  <ul className="mt-2 space-y-1">
                    <Check ok={Boolean(setup.app_id)}>
                      App ID{" "}
                      {setup.app_id ? (
                        <span className="font-mono">{setup.app_id}</span>
                      ) : (
                        "not set"
                      )}
                    </Check>
                    <Check ok={setup.app_secret_set}>
                      App secret {setup.app_secret_set ? "set" : "not set"}{" "}
                      (never shown)
                    </Check>
                    <Check ok={setup.webhook_verify_token_set}>
                      Webhook verify token{" "}
                      {setup.webhook_verify_token_set ? "set" : "not set"}
                    </Check>
                    <Check ok={setup.webhooks_ready}>
                      Receiving incoming messages:{" "}
                      {setup.webhooks_ready ? "ready" : "not enabled yet"}
                    </Check>
                    <Check ok={setup.embedded_signup_configured}>
                      Self-service signup (Embedded Signup):{" "}
                      {setup.embedded_signup_configured
                        ? "configured"
                        : "not available yet"}
                    </Check>
                  </ul>
                  <p className="mt-2 text-xs text-slate-500">
                    Graph API {setup.graph_version} · required permissions:{" "}
                    {setup.required_permissions.join(", ")}
                  </p>
                  <h3 className="mt-4 font-semibold text-slate-900">
                    Webhook (App Dashboard → WhatsApp → Configuration)
                  </h3>
                  <p className="mt-1 text-xs text-slate-600">Callback URL</p>
                  <p className="font-mono text-xs break-all text-slate-800">
                    {setup.webhook_callback_url}
                  </p>
                  <p className="mt-1 text-xs text-slate-600">
                    Subscribe to fields: {setup.webhook_fields.join(", ")}
                  </p>
                </div>
                <div>
                  {signupReady && (
                    <>
                      <h3 className="font-semibold text-slate-900">
                        Connect with Facebook (recommended)
                      </h3>
                      <ol className="mt-2 mb-4 list-decimal space-y-1 pl-5">
                        <li>
                          Click Connect with Facebook and sign in with the
                          Facebook account that manages your business.
                        </li>
                        <li>
                          Choose or create your business portfolio and WhatsApp
                          Business Account, then add and verify your number with
                          the code Meta sends.
                        </li>
                        <li>
                          Back here, register the number with a 6-digit PIN to
                          start sending messages.
                        </li>
                        <li>
                          Add a payment method for the WhatsApp Business Account
                          in Meta Business Settings — Meta bills conversations
                          directly.
                        </li>
                      </ol>
                    </>
                  )}
                  <h3 className="font-semibold text-slate-900">
                    Connect with the Meta test setup
                  </h3>
                  <ol className="mt-2 list-decimal space-y-1 pl-5">
                    <li>
                      In the platform’s Meta app, open WhatsApp → API Setup.
                    </li>
                    <li>
                      Copy the WhatsApp Business Account ID and the test phone
                      number ID.
                    </li>
                    <li>
                      Add up to 5 recipient numbers you can test with (the test
                      number can only message these).
                    </li>
                    <li>
                      Paste a token here. The temporary token works for about 24
                      hours; for longer use, create a System User token with
                      both permissions.
                    </li>
                  </ol>
                  <p className="mt-2 text-xs text-slate-500">
                    Business verification, display name approval and App Review
                    are done in Meta — this page only shows the status Meta
                    reports.
                  </p>
                </div>
              </div>
            )}

            {data.accounts.length === 0 ? (
              <p className="py-4 text-center text-sm text-slate-500">
                No WhatsApp Business Account connected yet.
              </p>
            ) : (
              data.accounts.map((a) => (
                <div key={a.id} className="rounded-lg border border-slate-200">
                  <div className="flex flex-col gap-3 p-4 lg:flex-row lg:items-start lg:justify-between">
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-semibold text-slate-900">
                          {a.name ?? "WhatsApp Business Account"}
                        </span>
                        <Badge className={ACCOUNT_STATUS[a.status].tone}>
                          {ACCOUNT_STATUS[a.status].label}
                        </Badge>
                      </div>
                      <p className="mt-1 text-xs text-slate-500">
                        WABA <span className="font-mono">{a.waba_id}</span> ·
                        business verification:{" "}
                        {a.business_verification_status ?? "unknown"} · account
                        review: {a.account_review_status ?? "unknown"}
                      </p>
                      <p className="mt-0.5 text-xs text-slate-500">
                        Token: {a.token_type?.replace("_", " ") ?? "—"}
                        {a.token_expires_at
                          ? ` · expires ${formatDateTime(a.token_expires_at)}`
                          : " · does not expire"}{" "}
                        · webhooks{" "}
                        {a.webhook_subscribed_at
                          ? "subscribed"
                          : "not subscribed"}{" "}
                        · checked{" "}
                        {a.last_health_check_at
                          ? formatDateTime(a.last_health_check_at)
                          : "never"}
                      </p>
                    </div>
                    {canManage && (
                      <div className="flex shrink-0 flex-wrap gap-2">
                        <button
                          type="button"
                          className={buttonClass("secondary")}
                          onClick={() =>
                            run(`check-${a.id}`, () =>
                              whatsappService.healthCheck(a.id),
                            )
                          }
                          disabled={busy !== null}
                        >
                          {busy === `check-${a.id}` ? (
                            <SpinnerIcon className="size-4 animate-spin" />
                          ) : (
                            <RefreshIcon className="size-4" />
                          )}
                          Check now
                        </button>
                        <button
                          type="button"
                          className={buttonClass(
                            a.status === "error" ? "primary" : "secondary",
                          )}
                          onClick={() => setReconnecting(a)}
                        >
                          Reconnect
                        </button>
                        <button
                          type="button"
                          className={buttonClass("secondary")}
                          onClick={() => setLogsFor(a)}
                        >
                          API logs
                        </button>
                        <button
                          type="button"
                          className={buttonClass("secondary")}
                          onClick={() => setDisconnecting(a)}
                        >
                          Disconnect
                        </button>
                      </div>
                    )}
                  </div>
                  {a.last_error && (
                    <p className="mx-4 mb-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                      <AlertIcon className="mt-0.5 size-4 shrink-0" />
                      {a.last_error}
                    </p>
                  )}
                  <div className="overflow-x-auto border-t border-slate-100">
                    <table className="w-full text-sm">
                      <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                        <tr>
                          <th className="px-4 py-2 whitespace-nowrap">
                            Number
                          </th>
                          <th className="px-3 py-2 whitespace-nowrap">
                            Status
                          </th>
                          <th className="px-3 py-2 whitespace-nowrap">
                            Quality
                          </th>
                          <th className="px-3 py-2 whitespace-nowrap">Limit</th>
                          <th className="px-3 py-2 whitespace-nowrap">
                            Display name
                          </th>
                          <th className="px-4 py-2" />
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {a.numbers.map((n) => (
                          <tr key={n.id}>
                            <td className="px-4 py-2.5">
                              <div className="flex flex-wrap items-center gap-1.5 font-medium text-slate-900">
                                {n.display_phone_number}
                                {n.is_default && (
                                  <Badge className="bg-brand-50 text-brand-700 ring-brand-200">
                                    Default
                                  </Badge>
                                )}
                                {n.is_test_number && (
                                  <Badge className="bg-violet-50 text-violet-700 ring-violet-200">
                                    Meta test number
                                  </Badge>
                                )}
                              </div>
                              <div className="text-xs text-slate-500">
                                ID{" "}
                                <span className="font-mono">
                                  {n.phone_number_id}
                                </span>
                              </div>
                            </td>
                            <td className="px-3 py-2.5 capitalize">
                              {n.status}
                            </td>
                            <td
                              className={`px-3 py-2.5 capitalize ${QUALITY[n.quality_rating]}`}
                            >
                              {n.quality_rating}
                            </td>
                            <td className="px-3 py-2.5 text-slate-600">
                              {n.messaging_limit_tier?.replace("TIER_", "") ??
                                "—"}
                            </td>
                            <td className="px-3 py-2.5 text-slate-600">
                              {n.verified_name ?? "—"}
                              {n.name_status && (
                                <span className="block text-xs text-slate-500">
                                  {n.name_status
                                    .replaceAll("_", " ")
                                    .toLowerCase()}
                                </span>
                              )}
                            </td>
                            <td className="px-4 py-2.5 text-right whitespace-nowrap">
                              {canManage &&
                                !n.is_default &&
                                n.status !== "disconnected" && (
                                  <button
                                    type="button"
                                    className="text-sm font-medium text-brand-700 hover:underline"
                                    onClick={() =>
                                      run(`default-${n.id}`, () =>
                                        whatsappService.makeDefault(n.id),
                                      )
                                    }
                                    disabled={busy !== null}
                                  >
                                    Make default
                                  </button>
                                )}
                              {canManage &&
                                !n.is_test_number &&
                                !n.is_registered && (
                                  <button
                                    type="button"
                                    className="ml-3 text-sm font-medium text-brand-700 hover:underline"
                                    onClick={() => setRegistering(n)}
                                  >
                                    Register
                                  </button>
                                )}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              ))
            )}
          </>
        )}
      </div>

      {connectOpen && (
        <TokenModal
          mode="connect"
          onClose={() => setConnectOpen(false)}
          onSubmit={(input) =>
            run("connect", () => whatsappService.connect(input))
          }
        />
      )}
      {reconnecting && (
        <TokenModal
          mode="reconnect"
          account={reconnecting}
          onClose={() => setReconnecting(null)}
          onSubmit={(input) =>
            run("reconnect", () =>
              whatsappService.reconnect(reconnecting.id, input.access_token),
            )
          }
        />
      )}
      {registering && (
        <PinModal
          number={registering}
          onClose={() => setRegistering(null)}
          onSubmit={(pin) =>
            run("register", () =>
              whatsappService.registerNumber(registering.id, pin),
            )
          }
        />
      )}
      {logsFor && (
        <LogsModal account={logsFor} onClose={() => setLogsFor(null)} />
      )}
      {eventsOpen && (
        <WebhookEventsModal
          onClose={() => setEventsOpen(false)}
          onNotice={onNotice}
        />
      )}

      <Modal
        title="Disconnect WhatsApp?"
        open={disconnecting !== null}
        onClose={() => setDisconnecting(null)}
      >
        <p className="text-sm text-slate-600">
          We will stop webhooks for WABA {disconnecting?.waba_id} and
          permanently delete the saved access token. You will not be able to
          send WhatsApp messages from its numbers until you connect again. Past
          conversations are kept.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={() => setDisconnecting(null)}
          >
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass("danger")}
            disabled={busy !== null}
            onClick={async () =>
              disconnecting &&
              (await run("disconnect", () =>
                whatsappService.disconnect(disconnecting.id),
              )) &&
              setDisconnecting(null)
            }
          >
            {busy === "disconnect" && (
              <SpinnerIcon className="size-4 animate-spin" />
            )}
            Disconnect
          </button>
        </div>
      </Modal>
    </Card>
  );
}

function TokenModal({
  mode,
  account,
  onClose,
  onSubmit,
}: {
  mode: "connect" | "reconnect";
  account?: WhatsAppAccount;
  onClose: () => void;
  onSubmit: (input: {
    waba_id: string;
    phone_number_id?: string;
    access_token: string;
  }) => Promise<boolean>;
}) {
  const [waba, setWaba] = useState(account?.waba_id ?? "");
  const [phoneId, setPhoneId] = useState("");
  const [token, setToken] = useState("");
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    const ok = await onSubmit({
      waba_id: waba.trim(),
      phone_number_id: phoneId.trim() || undefined,
      access_token: token.trim(),
    });
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal
      title={
        mode === "connect"
          ? "Connect WhatsApp Business Account"
          : `Reconnect ${account?.name ?? "WhatsApp"}`
      }
      open
      onClose={onClose}
    >
      <form onSubmit={submit} className="space-y-4 text-sm" autoComplete="off">
        {mode === "connect" && (
          <>
            <div>
              <label
                htmlFor="wa-waba"
                className="block font-medium text-slate-700"
              >
                WhatsApp Business Account ID
              </label>
              <input
                id="wa-waba"
                inputMode="numeric"
                value={waba}
                onChange={(e) => setWaba(e.target.value)}
                required
                placeholder="e.g. 102345678901234"
                className={`${inputClass(false)} mt-1 font-mono`}
              />
            </div>
            <div>
              <label
                htmlFor="wa-phone"
                className="block font-medium text-slate-700"
              >
                Phone number ID{" "}
                <span className="font-normal text-slate-500">
                  (optional, to double-check)
                </span>
              </label>
              <input
                id="wa-phone"
                inputMode="numeric"
                value={phoneId}
                onChange={(e) => setPhoneId(e.target.value)}
                placeholder="from WhatsApp → API Setup"
                className={`${inputClass(false)} mt-1 font-mono`}
              />
            </div>
          </>
        )}
        <div>
          <label
            htmlFor="wa-token"
            className="block font-medium text-slate-700"
          >
            Access token
          </label>
          <input
            id="wa-token"
            type="password"
            value={token}
            onChange={(e) => setToken(e.target.value)}
            required
            minLength={20}
            autoComplete="new-password"
            spellCheck={false}
            className={`${inputClass(false)} mt-1 font-mono`}
          />
          <p className="mt-1 text-xs text-slate-500">
            Needs whatsapp_business_management and whatsapp_business_messaging.
            It is checked with Meta, stored encrypted and never shown again.
            Temporary tokens stop working after about 24 hours — use a System
            User token for ongoing use.
          </p>
        </div>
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
            {mode === "connect" ? "Check & connect" : "Check & reconnect"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

function PinModal({
  number,
  onClose,
  onSubmit,
}: {
  number: WhatsAppNumber;
  onClose: () => void;
  onSubmit: (pin: string) => Promise<boolean>;
}) {
  const [pin, setPin] = useState("");
  const [saving, setSaving] = useState(false);

  return (
    <Modal
      title={`Register ${number.display_phone_number}`}
      open
      onClose={onClose}
    >
      <form
        className="space-y-4 text-sm"
        autoComplete="off"
        onSubmit={async (e) => {
          e.preventDefault();
          setSaving(true);
          const ok = await onSubmit(pin);
          setSaving(false);
          if (ok) onClose();
        }}
      >
        <p className="text-slate-600">
          Registering turns this number on for the Cloud API. Enter the 6-digit
          two-step verification PIN (or choose a new one if the number has
          none). It is stored encrypted.
        </p>
        <input
          type="password"
          inputMode="numeric"
          pattern="\d{6}"
          maxLength={6}
          value={pin}
          onChange={(e) => setPin(e.target.value)}
          required
          aria-label="Two-step verification PIN"
          className={`${inputClass(false)} font-mono tracking-widest`}
        />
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
            Register number
          </button>
        </div>
      </form>
    </Modal>
  );
}

function LogsModal({
  account,
  onClose,
}: {
  account: WhatsAppAccount;
  onClose: () => void;
}) {
  const [failedOnly, setFailedOnly] = useState(false);
  const { data, error, loading } = useApiData<WhatsAppApiLog[]>(
    () => whatsappService.logs(account.id, failedOnly),
    `wa-logs-${account.id}-${failedOnly}`,
  );

  return (
    <Modal
      title={`API logs – ${account.name ?? account.waba_id}`}
      open
      onClose={onClose}
      wide
    >
      <label className="mb-3 flex items-center gap-2 text-sm text-slate-700">
        <input
          type="checkbox"
          checked={failedOnly}
          onChange={(e) => setFailedOnly(e.target.checked)}
          className="size-4 rounded border-slate-300"
        />
        Errors only
      </label>
      {loading && !data ? (
        <LoadingBlock />
      ) : error || !data ? (
        <ErrorBlock message={error ?? "Could not load logs."} />
      ) : data.length === 0 ? (
        <p className="py-6 text-center text-sm text-slate-500">
          No API calls logged in the last 30 days.
        </p>
      ) : (
        <div className="max-h-96 overflow-auto">
          <table className="w-full text-xs">
            <thead className="sticky top-0 bg-slate-50 text-left font-medium text-slate-500 uppercase">
              <tr>
                <th className="px-2 py-2">Time</th>
                <th className="px-2 py-2">Operation</th>
                <th className="px-2 py-2">Request</th>
                <th className="px-2 py-2">Result</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {data.map((l) => (
                <tr key={l.id} className="align-top">
                  <td className="px-2 py-2 whitespace-nowrap text-slate-500">
                    {formatDateTime(l.created_at)}
                  </td>
                  <td className="px-2 py-2 whitespace-nowrap">
                    {l.operation.replaceAll("_", " ")}
                  </td>
                  <td className="px-2 py-2 font-mono break-all text-slate-600">
                    {l.method} {l.endpoint}
                  </td>
                  <td className="px-2 py-2">
                    {l.success ? (
                      <span className="text-emerald-700">
                        {l.http_status} OK · {l.duration_ms} ms
                      </span>
                    ) : (
                      <span className="text-rose-700">
                        {l.http_status ?? "network"} · {l.error_kind}
                        {l.error_code && ` #${l.error_code}`}
                        <span className="block text-slate-600">
                          {l.error_message}
                        </span>
                        {l.fbtrace_id && (
                          <span className="block text-slate-400">
                            fbtrace {l.fbtrace_id}
                          </span>
                        )}
                      </span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}

const EVENT_TONE: Record<string, string> = {
  processed: "text-emerald-700",
  failed: "text-rose-700",
  ignored: "text-slate-500",
  received: "text-amber-700",
  processing: "text-amber-700",
};

function WebhookEventsModal({
  onClose,
  onNotice,
}: {
  onClose: () => void;
  onNotice: (tone: "success" | "error", text: string) => void;
}) {
  const [failedOnly, setFailedOnly] = useState(false);
  const [retrying, setRetrying] = useState<number | null>(null);
  const { data, error, loading, reload } = useApiData<WhatsAppWebhookEvents>(
    () => whatsappService.webhookEvents(failedOnly),
    `wa-webhooks-${failedOnly}`,
  );

  async function retry(id: number) {
    setRetrying(id);
    try {
      const res = await whatsappService.retryWebhookEvent(id);
      onNotice(res.tone, res.message);
      reload();
    } catch (e) {
      onNotice("error", getErrorMessage(e));
    } finally {
      setRetrying(null);
    }
  }

  return (
    <Modal title="WhatsApp webhook events" open onClose={onClose} wide>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm">
        <label className="flex items-center gap-2 text-slate-700">
          <input
            type="checkbox"
            checked={failedOnly}
            onChange={(e) => setFailedOnly(e.target.checked)}
            className="size-4 rounded border-slate-300"
          />
          Failed only
        </label>
        {data && (
          <span className="text-xs text-slate-500">
            Last 24h: {data.last24h.processed ?? 0} processed ·{" "}
            {data.last24h.failed ?? 0} failed · {data.last24h.ignored ?? 0}{" "}
            ignored · last received{" "}
            {data.lastReceivedAt
              ? formatDateTime(data.lastReceivedAt)
              : "never"}
          </span>
        )}
      </div>
      {loading && !data ? (
        <LoadingBlock />
      ) : error || !data ? (
        <ErrorBlock message={error ?? "Could not load webhook events."} />
      ) : data.events.length === 0 ? (
        <p className="py-6 text-center text-sm text-slate-500">
          No webhook events yet. Messages and delivery updates from Meta will
          appear here.
        </p>
      ) : (
        <div className="max-h-96 overflow-auto">
          <table className="w-full text-xs">
            <thead className="sticky top-0 bg-slate-50 text-left font-medium text-slate-500 uppercase">
              <tr>
                <th className="px-2 py-2">Received</th>
                <th className="px-2 py-2">Type</th>
                <th className="px-2 py-2">Result</th>
                <th className="px-2 py-2" />
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {data.events.map((ev) => (
                <tr key={ev.id} className="align-top">
                  <td className="px-2 py-2 whitespace-nowrap text-slate-500">
                    {formatDateTime(ev.received_at)}
                  </td>
                  <td className="px-2 py-2 whitespace-nowrap">
                    {ev.type.replaceAll("_", " ")}
                  </td>
                  <td className="px-2 py-2">
                    <span
                      className={`font-medium capitalize ${EVENT_TONE[ev.status] ?? ""}`}
                    >
                      {ev.status}
                    </span>
                    {ev.attempts > 1 && (
                      <span className="text-slate-500">
                        {" "}
                        · {ev.attempts} attempts
                      </span>
                    )}
                    {ev.result && (
                      <span className="block text-slate-600">
                        {Object.entries(ev.result)
                          .map(([k, v]) => `${v} ${k.replaceAll("_", " ")}`)
                          .join(", ")}
                      </span>
                    )}
                    {ev.error && (
                      <span className="block text-slate-600">{ev.error}</span>
                    )}
                  </td>
                  <td className="px-2 py-2 text-right">
                    {ev.status === "failed" && (
                      <button
                        type="button"
                        className="font-medium text-brand-700 hover:underline"
                        onClick={() => retry(ev.id)}
                        disabled={retrying !== null}
                      >
                        {retrying === ev.id ? "Retrying…" : "Retry"}
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}
