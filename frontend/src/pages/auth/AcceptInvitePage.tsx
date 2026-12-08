import { useState, type FormEvent } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import type { LoginRedirectState } from '@/components/auth/RouteGuards'
import { FormField } from '@/components/forms/FormField'
import { PasswordStrength } from '@/components/forms/PasswordStrength'
import { AlertIcon, SpinnerIcon, UsersIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { buttonClass } from '@/lib/uiStyles'
import { validateNewPassword } from '@/lib/validation'
import { teamService } from '@/services/teamService'

/**
 * /invite/:token — email वाला invite link।
 *  - नया व्यक्ति: name + password → account + workspace में join (email verified, क्योंकि link उसी inbox में गया)
 *  - पहले से account: उसी email से login → वापस यहीं → "Join"
 *  - कोई और account login: पहले logout
 */
export function AcceptInvitePage() {
  const { token = '' } = useParams()
  const navigate = useNavigate()
  const { session, setSession, logout } = useAuth()
  const { data: invite, error, loading, reload } = useApiData(() => teamService.invitation(token), `invite-${token}-${session?.user.email ?? ''}`)

  const [name, setName] = useState('')
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const nameValue = name || invite?.name || ''
  const sameAccount = !!session && !!invite && session.user.email.toLowerCase() === invite.email.toLowerCase()
  const wrongAccount = !!session && !!invite && !sameAccount

  async function accept(e?: FormEvent) {
    e?.preventDefault()
    setFormError(null)
    if (!session) {
      const clientErrors: Record<string, string> = { ...validateNewPassword(password, confirmation) }
      if (nameValue.trim().length < 2) clientErrors.name = 'Please enter your name.'
      setErrors(clientErrors as Record<string, string>)
      if (Object.keys(clientErrors).length > 0) return
    }

    setBusy(true)
    try {
      const res = await teamService.acceptInvitation(
        token,
        session ? {} : { name: nameValue.trim(), password, password_confirmation: confirmation },
      )
      setSession({ user: res.user, tenant: res.tenant, role: res.role })
      navigate('/dashboard', { replace: true })
    } catch (err) {
      const fields = getValidationErrors(err)
      if (fields && !fields.token) setErrors(fields)
      else setFormError(fields?.token ?? getErrorMessage(err))
      setBusy(false)
    }
  }

  function goToLogin() {
    const state: LoginRedirectState = { from: `/invite/${token}`, email: invite?.email }
    navigate('/login', { state })
  }

  if (loading && !invite) {
    return (
      <div className="grid min-h-[30vh] place-items-center" role="status">
        <SpinnerIcon className="size-8 animate-spin text-brand-600" />
      </div>
    )
  }

  if (error || !invite) {
    return (
      <div>
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Invitation unavailable</h1>
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{error ?? 'This invitation link is invalid.'}</span>
        </div>
        <div className="mt-6 flex gap-3 text-sm">
          <button type="button" onClick={reload} className={buttonClass('secondary')}>
            Try again
          </button>
          <Link to={session ? '/dashboard' : '/login'} className={buttonClass('primary')}>
            {session ? 'Go to dashboard' : 'Log in'}
          </Link>
        </div>
      </div>
    )
  }

  return (
    <div>
      <span className="grid size-12 place-items-center rounded-full bg-brand-50 text-brand-700">
        <UsersIcon className="size-6" />
      </span>
      <h1 className="mt-4 text-2xl font-semibold tracking-tight text-slate-900">Join {invite.business}</h1>
      <p className="mt-2 text-sm text-slate-600">
        {invite.invited_by ? `${invite.invited_by} invited you` : 'You have been invited'} to join as{' '}
        <span className="font-medium text-slate-900">{invite.role ?? 'a team member'}</span>. Invitation for{' '}
        <span className="font-medium text-slate-900">{invite.email}</span>.
      </p>

      {formError && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{formError}</span>
        </div>
      )}

      {wrongAccount ? (
        <div className="mt-6 space-y-4">
          <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800" role="status">
            You're logged in as <span className="font-medium">{session.user.email}</span>. Log out to accept this invitation with{' '}
            <span className="font-medium">{invite.email}</span>.
          </div>
          <button type="button" onClick={() => void logout()} className={buttonClass('primary')}>
            Log out
          </button>
        </div>
      ) : sameAccount ? (
        <div className="mt-6">
          <button type="button" onClick={() => void accept()} disabled={busy} className={`${buttonClass('primary')} w-full`}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Join {invite.business}
          </button>
        </div>
      ) : invite.account_exists ? (
        <div className="mt-6 space-y-4">
          <p className="text-sm text-slate-600">You already have an account. Log in with {invite.email} to accept.</p>
          <button type="button" onClick={goToLogin} className={`${buttonClass('primary')} w-full`}>
            Log in to accept
          </button>
        </div>
      ) : (
        <form onSubmit={(e) => void accept(e)} noValidate className="mt-8 space-y-5">
          <FormField id="name" label="Your name" error={errors.name}>
            <input id="name" autoComplete="name" value={nameValue} onChange={(e) => setName(e.target.value)} className={inputClass(!!errors.name)} />
          </FormField>
          <FormField id="password" label="Create password" error={errors.password}>
            <input
              id="password"
              type="password"
              autoComplete="new-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className={inputClass(!!errors.password)}
            />
          </FormField>
          {password && <PasswordStrength password={password} />}
          <FormField id="password_confirmation" label="Confirm password" error={errors.password_confirmation}>
            <input
              id="password_confirmation"
              type="password"
              autoComplete="new-password"
              value={confirmation}
              onChange={(e) => setConfirmation(e.target.value)}
              className={inputClass(!!errors.password_confirmation)}
            />
          </FormField>
          <button type="submit" disabled={busy} className={`${buttonClass('primary')} w-full`}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Create account & join
          </button>
        </form>
      )}
    </div>
  )
}
