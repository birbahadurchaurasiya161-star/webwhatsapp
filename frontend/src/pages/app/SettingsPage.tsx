import { useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { authService } from '@/services/authService'

/**
 * /settings — workspace की जानकारी + sessions (इस device / बाकी सारे devices से logout)।
 */
export function SettingsPage() {
  const { session } = useAuth()

  if (!session) return null
  const { user, tenant, role } = session

  return (
    <section>
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Settings</h1>
      <p className="mt-1 text-sm text-slate-500">Your workspace and sign-in sessions.</p>

      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 className="text-sm font-semibold text-slate-900">Workspace</h2>
          <dl className="mt-4 space-y-3 text-sm">
            <Row label="Business" value={tenant?.name ?? '—'} />
            <Row label="Signed in as" value={user.email} />
            <Row label="Timezone" value={tenant?.timezone ?? '—'} />
            <Row label="Your role" value={role ? role[0].toUpperCase() + role.slice(1) : '—'} />
            <Row label="Plan status" value={tenant?.status === 'trialing' ? 'Free trial' : (tenant?.status ?? '—')} />
            {tenant?.trial_ends_at && <Row label="Trial ends" value={new Date(tenant.trial_ends_at).toLocaleDateString()} />}
          </dl>
        </div>

        <SecurityCard />
      </div>
    </section>
  )
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-slate-500">{label}</dt>
      <dd className="text-right font-medium text-slate-900">{value}</dd>
    </div>
  )
}

/** Session management: इस device से logout + बाकी सारे devices से logout */
function SecurityCard() {
  const { logout } = useAuth()
  const navigate = useNavigate()
  const [password, setPassword] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function logoutOthers(e: FormEvent) {
    e.preventDefault()
    setError(null)
    setDone(null)
    if (!password) {
      setError('Please enter your password.')
      return
    }
    setBusy(true)
    try {
      const data = await authService.logoutOtherDevices(password)
      setDone(data.message)
      setPassword('')
    } catch (err) {
      setError(getValidationErrors(err)?.password ?? getErrorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
      <h2 className="text-sm font-semibold text-slate-900">Sessions</h2>
      <p className="mt-1 text-xs text-slate-500">Signed in on a shared or lost device? Log out everywhere else.</p>

      <form onSubmit={logoutOthers} noValidate className="mt-4 space-y-3">
        <FormField id="confirm-password" label="Confirm password" error={error ?? undefined}>
          <input
            id="confirm-password"
            type="password"
            autoComplete="current-password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            className={inputClass(!!error)}
          />
        </FormField>
        {done && <p className="text-sm text-brand-700" role="status">{done}</p>}
        <button
          type="submit"
          disabled={busy}
          className="flex w-full items-center justify-center gap-2 rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 disabled:opacity-60"
        >
          {busy && <SpinnerIcon className="size-4 animate-spin" />}
          Log out other devices
        </button>
      </form>

      <button
        type="button"
        onClick={async () => {
          await logout()
          navigate('/login', { replace: true })
        }}
        className="mt-3 w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
      >
        Log out
      </button>
    </div>
  )
}
