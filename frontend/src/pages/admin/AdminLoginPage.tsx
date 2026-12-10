import { useState, type FormEvent } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { AlertIcon, EyeIcon, EyeOffIcon, ShieldIcon, SpinnerIcon } from '@/components/icons'
import { useAdminAuth } from '@/hooks/useAdminAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'

/**
 * /admin/login — सिर्फ़ super administrators।
 * Business user का सही password भी यहाँ "credentials do not match" ही देता है (server तय करता है)।
 */
export function AdminLoginPage() {
  const { login, verifyTwoFactor, sessionExpired } = useAdminAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const state = (location.state as { from?: string; expired?: boolean } | null) ?? {}

  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  // 2FA: password सही → authenticator / recovery code माँगो
  const [step, setStep] = useState<'password' | 'code'>('password')
  const [code, setCode] = useState('')
  const [useRecovery, setUseRecovery] = useState(false)

  const goNext = () => navigate(state.from?.startsWith('/admin') ? state.from : '/admin', { replace: true })

  async function handleCode(e: FormEvent) {
    e.preventDefault()
    setError(null)
    if (!code.trim()) {
      setError(useRecovery ? 'Enter one of your recovery codes.' : 'Enter the 6-digit code from your authenticator app.')
      return
    }
    setSubmitting(true)
    try {
      await verifyTwoFactor(useRecovery ? { recovery_code: code.trim() } : { code: code.replace(/\s/g, '') })
      goNext()
    } catch (err) {
      const fields = getValidationErrors(err)
      const message = fields ? Object.values(fields)[0] : getErrorMessage(err)
      setError(message)
      setCode('')
      // Server ने फिर से password से शुरू करने को कहा
      if (/email and password again/i.test(message)) {
        setStep('password')
        setPassword('')
      }
    } finally {
      setSubmitting(false)
    }
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    if (!email.trim() || !password) {
      setError('Please enter your email and password.')
      return
    }

    setSubmitting(true)
    try {
      const result = await login(email.trim(), password)
      if (result === 'two_factor') {
        setStep('code')
        setCode('')
        return
      }
      goNext()
    } catch (err) {
      const fields = getValidationErrors(err)
      setError(fields ? Object.values(fields)[0] : getErrorMessage(err))
      setPassword('')
    } finally {
      setSubmitting(false)
    }
  }

  const expired = (state.expired || sessionExpired) && !error

  return (
    <div className="flex min-h-screen items-center justify-center bg-slate-900 px-4 py-12">
      <div className="w-full max-w-sm">
        <div className="mb-8 flex flex-col items-center text-center">
          <span className="grid size-12 place-items-center rounded-xl bg-brand-500 text-white shadow-lg shadow-brand-500/30">
            <ShieldIcon className="size-6" />
          </span>
          <h1 className="mt-4 text-xl font-semibold text-white">Super Admin</h1>
          <p className="mt-1 text-sm text-slate-400">Restricted to platform administrators</p>
        </div>

        {step === 'code' ? (
          <form onSubmit={handleCode} noValidate className="space-y-5 rounded-2xl bg-white p-6 shadow-xl sm:p-8">
            <div>
              <h2 className="text-base font-semibold text-slate-900">Two-factor sign-in</h2>
              <p className="mt-1 text-sm text-slate-600">
                {useRecovery
                  ? 'Enter one of the recovery codes you saved when you turned on two-factor sign-in.'
                  : 'Open your authenticator app and enter the 6-digit code for this account.'}
              </p>
            </div>
            {error && (
              <p className="flex gap-2 rounded-lg bg-rose-50 px-3 py-2.5 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">
                <AlertIcon className="mt-0.5 size-4 shrink-0" />
                {error}
              </p>
            )}
            <FormField id="admin-code" label={useRecovery ? 'Recovery code' : 'Authentication code'}>
              <input
                id="admin-code"
                autoFocus
                autoComplete="one-time-code"
                inputMode={useRecovery ? 'text' : 'numeric'}
                maxLength={useRecovery ? 20 : 7}
                placeholder={useRecovery ? 'xxxxx-xxxxx' : '123456'}
                value={code}
                onChange={(e) => setCode(e.target.value)}
                className={`${inputClass(false)} tracking-widest`}
              />
            </FormField>
            <button
              type="submit"
              disabled={submitting}
              className="flex w-full items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60"
            >
              {submitting && <SpinnerIcon className="size-4 animate-spin" />}
              Verify
            </button>
            <div className="flex justify-between text-xs">
              <button
                type="button"
                className="font-medium text-brand-700 hover:underline"
                onClick={() => {
                  setUseRecovery((v) => !v)
                  setCode('')
                  setError(null)
                }}
              >
                {useRecovery ? 'Use authenticator code' : 'Use a recovery code'}
              </button>
              <button
                type="button"
                className="text-slate-500 hover:underline"
                onClick={() => {
                  setStep('password')
                  setPassword('')
                  setError(null)
                }}
              >
                Back
              </button>
            </div>
          </form>
        ) : (
        <form onSubmit={handleSubmit} noValidate className="space-y-5 rounded-2xl bg-white p-6 shadow-xl sm:p-8">
          {expired && (
            <p className="rounded-lg bg-amber-50 px-3 py-2.5 text-sm text-amber-800 ring-1 ring-amber-200" role="status">
              Your admin session has expired. Please log in again.
            </p>
          )}
          {error && (
            <p className="flex gap-2 rounded-lg bg-rose-50 px-3 py-2.5 text-sm text-rose-800 ring-1 ring-rose-200" role="alert">
              <AlertIcon className="mt-0.5 size-4 shrink-0" />
              {error}
            </p>
          )}

          <FormField id="admin-email" label="Email">
            <input
              id="admin-email"
              type="email"
              autoComplete="username"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className={inputClass(false)}
              required
            />
          </FormField>

          <FormField id="admin-password" label="Password">
            <div className="relative">
              <input
                id="admin-password"
                type={showPassword ? 'text' : 'password'}
                autoComplete="current-password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                className={`${inputClass(false)} pr-10`}
                required
              />
              <button
                type="button"
                onClick={() => setShowPassword((v) => !v)}
                className="absolute inset-y-0 right-0 grid w-10 place-items-center text-slate-400 hover:text-slate-600"
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? <EyeOffIcon className="size-4" /> : <EyeIcon className="size-4" />}
              </button>
            </div>
          </FormField>

          <button
            type="submit"
            disabled={submitting}
            className="flex w-full items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60"
          >
            {submitting && <SpinnerIcon className="size-4 animate-spin" />}
            {submitting ? 'Signing in…' : 'Sign in'}
          </button>
        </form>
        )}

        <p className="mt-6 text-center text-xs text-slate-500">All admin activity is recorded in the audit log.</p>
      </div>
    </div>
  )
}
