import { useEffect, useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { authService } from '@/services/authService'
import type { WorkspaceMember } from '@/types/auth'

/**
 * /dashboard — Protected page (login + verified email ज़रूरी)।
 * पूरा dashboard अगले steps में बनेगा; अभी: workspace की जानकारी, team members और session settings।
 */
export function DashboardPage() {
  const { session } = useAuth()

  if (!session) return null
  const { user, tenant, role } = session

  return (
    <section className="mx-auto max-w-5xl px-4 py-10 sm:px-6">
      <p className="text-sm font-medium text-brand-700">{tenant?.name}</p>
      <h1 className="mt-1 text-2xl font-semibold tracking-tight text-slate-900">Welcome, {user.name.split(' ')[0]} 👋</h1>
      <p className="mt-2 text-sm text-slate-600">Your workspace is ready. Inbox, contacts and campaigns are coming next.</p>

      <div className="mt-8 grid gap-6 lg:grid-cols-3">
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 className="text-sm font-semibold text-slate-900">Workspace</h2>
          <dl className="mt-4 space-y-3 text-sm">
            <Row label="Business" value={tenant?.name ?? '—'} />
            <Row label="Your role" value={role ? role[0].toUpperCase() + role.slice(1) : '—'} />
            <Row label="Plan status" value={tenant?.status === 'trialing' ? 'Free trial' : (tenant?.status ?? '—')} />
            {tenant?.trial_ends_at && <Row label="Trial ends" value={new Date(tenant.trial_ends_at).toLocaleDateString()} />}
          </dl>
        </div>

        <MembersCard />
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

/** GET /api/v1/workspace — tenant-scoped API: सिर्फ़ इसी workspace के members */
function MembersCard() {
  const [members, setMembers] = useState<WorkspaceMember[] | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let active = true
    authService
      .workspace()
      .then((data) => active && setMembers(data.members))
      .catch((err) => active && setError(getErrorMessage(err)))
    return () => {
      active = false
    }
  }, [])

  return (
    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
      <h2 className="text-sm font-semibold text-slate-900">Team members</h2>
      {error && <p className="mt-4 text-sm text-red-600">{error}</p>}
      {!members && !error && <SpinnerIcon className="mt-4 size-5 animate-spin text-slate-400" />}
      {members && (
        <ul className="mt-4 divide-y divide-slate-100">
          {members.map((m) => (
            <li key={m.id} className="flex items-center justify-between gap-3 py-2.5 text-sm">
              <div className="min-w-0">
                <p className="truncate font-medium text-slate-900">{m.name}</p>
                <p className="truncate text-xs text-slate-500">{m.email}</p>
              </div>
              <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium capitalize text-slate-700">{m.role}</span>
            </li>
          ))}
        </ul>
      )}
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
    <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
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
