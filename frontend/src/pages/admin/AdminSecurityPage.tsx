import { useState, type FormEvent } from "react";
import { FormField } from "@/components/forms/FormField";
import {
  CheckIcon,
  CopyIcon,
  ShieldIcon,
  SpinnerIcon,
} from "@/components/icons";
import {
  Card,
  CardHeader,
  ErrorBlock,
  LoadingBlock,
  Notice,
  PageHeader,
} from "@/components/ui/panel";
import { useAdminAuth } from "@/hooks/useAdminAuth";
import { useApiData } from "@/hooks/useApiData";
import {
  api,
  ensureCsrfCookie,
  getErrorMessage,
  getValidationErrors,
} from "@/lib/api";
import { formatDateTime } from "@/lib/format";
import { inputClass } from "@/lib/formStyles";
import { buttonClass } from "@/lib/uiStyles";

/**
 * Super Admin → Security: अपने account के लिए two-factor sign-in (authenticator app)।
 * Required होने पर (production default) setup होने तक panel के बाकी pages बंद रहते हैं।
 */

interface TwoFactorState {
  enabled: boolean;
  required: boolean;
  confirmed_at: string | null;
  recovery_codes_left: number;
}

interface SetupData {
  secret: string;
  otpauth_uri: string;
  qr_svg: string;
}

async function call<T>(
  method: "get" | "post" | "delete",
  url: string,
  body?: object,
): Promise<{ message?: string; data: T }> {
  if (method !== "get") await ensureCsrfCookie();
  const { data } =
    method === "delete"
      ? await api.delete<{ message?: string; data: T }>(url, { data: body })
      : method === "post"
        ? await api.post<{ message?: string; data: T }>(url, body)
        : await api.get<{ message?: string; data: T }>(url);
  return data;
}

export function AdminSecurityPage() {
  const { admin, refresh } = useAdminAuth();
  const { data, error, loading, reload } = useApiData(
    () => call<TwoFactorState>("get", "/admin/security").then((r) => r.data),
    "security",
  );
  const [setup, setSetup] = useState<SetupData | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);

  if (loading && !data) return <LoadingBlock />;
  if (error && !data) return <ErrorBlock message={error} onRetry={reload} />;
  if (!data) return null;

  const after = async (message: string | undefined, recovery?: string[]) => {
    setNotice({ tone: "success", text: message ?? "Saved." });
    if (recovery) setCodes(recovery);
    setSetup(null);
    reload();
    await refresh();
  };

  return (
    <div className="max-w-2xl space-y-6">
      <PageHeader
        title="Security"
        description={`Sign-in protection for ${admin?.email ?? "your admin account"}.`}
      />

      {data.required && !data.enabled && (
        <Notice tone="error">
          Two-factor sign-in is required for administrators. Turn it on below to
          use the admin panel.
        </Notice>
      )}
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {codes && <RecoveryCodes codes={codes} onDone={() => setCodes(null)} />}

      <Card>
        <CardHeader
          title="Two-factor sign-in"
          description="After your password, enter a 6-digit code from an authenticator app (Google Authenticator, Microsoft Authenticator, Authy…)."
        />
        <div className="space-y-4 px-5 pb-5 text-sm">
          <p className="flex items-center gap-2">
            {data.enabled ? (
              <>
                <CheckIcon className="size-4 text-emerald-600" />
                <span className="font-medium text-emerald-700">On</span>
                <span className="text-slate-500">
                  since {formatDateTime(data.confirmed_at)} ·{" "}
                  {data.recovery_codes_left} recovery code(s) left
                </span>
              </>
            ) : (
              <>
                <ShieldIcon className="size-4 text-amber-600" />
                <span className="font-medium text-amber-700">Off</span>
              </>
            )}
          </p>

          {!data.enabled && !setup && <StartSetup onStarted={setSetup} />}
          {!data.enabled && setup && (
            <ConfirmSetup
              setup={setup}
              onDone={(m, c) => void after(m, c)}
              onCancel={() => setSetup(null)}
            />
          )}
          {data.enabled && (
            <div className="grid gap-6 sm:grid-cols-2">
              <RegenerateCodes onDone={(m, c) => void after(m, c)} />
              <Disable onDone={(m) => void after(m)} required={data.required} />
            </div>
          )}
        </div>
      </Card>
    </div>
  );
}

function PasswordForm({
  label,
  submitLabel,
  withCode,
  danger,
  onSubmit,
}: {
  label: string;
  submitLabel: string;
  withCode?: boolean;
  danger?: boolean;
  onSubmit: (input: { password: string; code?: string }) => Promise<void>;
}) {
  const idBase = submitLabel.toLowerCase().replace(/[^a-z0-9]+/g, "-");
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      await onSubmit({ password, code: withCode ? code : undefined });
    } catch (err) {
      setErrors(getValidationErrors(err) ?? { password: getErrorMessage(err) });
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={submit} className="space-y-3">
      <p className="font-medium text-slate-900">{label}</p>
      <FormField
        id={`${idBase}-password`}
        label="Your password"
        error={errors.password}
      >
        <input
          id={`${idBase}-password`}
          type="password"
          autoComplete="current-password"
          required
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          className={inputClass(Boolean(errors.password))}
        />
      </FormField>
      {withCode && (
        <FormField
          id={`${idBase}-code`}
          label="Authenticator or recovery code"
          error={errors.code}
        >
          <input
            id={`${idBase}-code`}
            autoComplete="one-time-code"
            required
            value={code}
            onChange={(e) => setCode(e.target.value)}
            className={inputClass(Boolean(errors.code))}
          />
        </FormField>
      )}
      <button
        type="submit"
        className={buttonClass(danger ? "danger" : "primary")}
        disabled={busy}
      >
        {busy && <SpinnerIcon className="size-4 animate-spin" />}
        {submitLabel}
      </button>
    </form>
  );
}

function StartSetup({ onStarted }: { onStarted: (s: SetupData) => void }) {
  return (
    <PasswordForm
      label="Confirm your password to start"
      submitLabel="Set up"
      onSubmit={async ({ password }) =>
        onStarted(
          (
            await call<SetupData>("post", "/admin/security/two-factor", {
              password,
            })
          ).data,
        )
      }
    />
  );
}

function ConfirmSetup({
  setup,
  onDone,
  onCancel,
}: {
  setup: SetupData;
  onDone: (message: string | undefined, codes: string[]) => void;
  onCancel: () => void;
}) {
  const [code, setCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const r = await call<TwoFactorState & { recovery_codes: string[] }>(
        "post",
        "/admin/security/two-factor/confirm",
        { code },
      );
      onDone(r.message, r.data.recovery_codes);
    } catch (err) {
      const v = getValidationErrors(err);
      setError(v ? Object.values(v)[0] : getErrorMessage(err));
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <ol className="list-decimal space-y-1 pl-5 text-slate-700">
        <li>Open your authenticator app and add an account.</li>
        <li>Scan this QR code, or type the key by hand.</li>
        <li>Enter the 6-digit code the app shows.</li>
      </ol>
      <div className="flex flex-wrap items-center gap-6">
        <img
          src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(setup.qr_svg)}`}
          alt="QR code for your authenticator app"
          className="size-48 rounded-lg border border-slate-200 bg-white p-2"
        />
        <div>
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
            Setup key
          </p>
          <code className="mt-1 block rounded bg-slate-100 px-2 py-1 font-mono text-sm text-slate-800">
            {setup.secret}
          </code>
          <p className="mt-1 text-xs text-slate-500">
            Time-based, 6 digits, 30 seconds.
          </p>
        </div>
      </div>
      <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
        <FormField
          id="confirm-code"
          label="Code from the app"
          error={error ?? undefined}
        >
          <input
            id="confirm-code"
            inputMode="numeric"
            autoComplete="one-time-code"
            maxLength={7}
            required
            value={code}
            onChange={(e) => setCode(e.target.value)}
            className={`${inputClass(Boolean(error))} w-36 tracking-widest`}
          />
        </FormField>
        <button
          type="submit"
          className={buttonClass("primary")}
          disabled={busy}
        >
          {busy && <SpinnerIcon className="size-4 animate-spin" />}
          Turn on
        </button>
        <button
          type="button"
          className={buttonClass("secondary")}
          onClick={onCancel}
        >
          Cancel
        </button>
      </form>
    </div>
  );
}

function RegenerateCodes({
  onDone,
}: {
  onDone: (message: string | undefined, codes: string[]) => void;
}) {
  return (
    <PasswordForm
      label="New recovery codes"
      submitLabel="Create new codes"
      onSubmit={async ({ password }) => {
        const r = await call<TwoFactorState & { recovery_codes: string[] }>(
          "post",
          "/admin/security/two-factor/recovery-codes",
          { password },
        );
        onDone(r.message, r.data.recovery_codes);
      }}
    />
  );
}

function Disable({
  onDone,
  required,
}: {
  onDone: (message: string | undefined) => void;
  required: boolean;
}) {
  return (
    <PasswordForm
      label={
        required
          ? "Turn off (you must set it up again to keep using the panel)"
          : "Turn off two-factor sign-in"
      }
      submitLabel="Turn off"
      withCode
      danger
      onSubmit={async ({ password, code }) => {
        const r = await call<TwoFactorState>(
          "delete",
          "/admin/security/two-factor",
          { password, code },
        );
        onDone(r.message);
      }}
    />
  );
}

function RecoveryCodes({
  codes,
  onDone,
}: {
  codes: string[];
  onDone: () => void;
}) {
  const [copied, setCopied] = useState(false);
  return (
    <Card className="border-amber-300">
      <CardHeader
        title="Your recovery codes"
        description="Each code works once if you lose your phone. Save them in a password manager now — they will not be shown again."
      />
      <div className="px-5 pb-5">
        <ul className="grid grid-cols-2 gap-2 font-mono text-sm text-slate-800">
          {codes.map((c) => (
            <li key={c} className="rounded bg-slate-100 px-2 py-1">
              {c}
            </li>
          ))}
        </ul>
        <div className="mt-4 flex gap-2">
          <button
            type="button"
            className={buttonClass("secondary")}
            onClick={() => {
              void navigator.clipboard?.writeText(codes.join("\n"));
              setCopied(true);
            }}
          >
            <CopyIcon className="size-4" />
            {copied ? "Copied" : "Copy"}
          </button>
          <button
            type="button"
            className={buttonClass("primary")}
            onClick={onDone}
          >
            I have saved them
          </button>
        </div>
      </div>
    </Card>
  );
}
