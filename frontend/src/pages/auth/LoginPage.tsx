import { useState, type FormEvent } from 'react'
import { Link, useLocation, useNavigate } from 'react-router'
import type { LoginRedirectState } from '@/components/auth/RouteGuards'
import { FormField } from '@/components/forms/FormField'
import { AlertIcon, CheckIcon, EyeIcon, EyeOffIcon, SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'

interface LoginErrors {
  email?: string
  password?: string
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/

/**
 * /login — Email + Password + Remember me
 *  - गलत email/password → एक ही message (कौन-सा email registered है, यह नहीं बताते)
 *  - 5 गलत कोशिशें → server 60 सेकंड रोक देता है (message में सेकंड)
 *  - सफल → जिस protected page से आए थे वहीं वापस, नहीं तो /dashboard
 */
export function LoginPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const redirect = (location.state as LoginRedirectState | null) ?? {}
  const { login, sessionExpired } = useAuth()

  const [email, setEmail] = useState(redirect.email ?? '')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(false)
  const [showPassword, setShowPassword] = useState(false)
  const [errors, setErrors] = useState<LoginErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)

  const showExpiredNotice = (redirect.reason === 'expired' || sessionExpired) && !formError
  const successMessage = redirect.reason === 'password-reset' && !formError ? redirect.message : undefined

  async function handleSubmit(e: FormEvent) {
    e.preventDefault()
    setFormError(null)

    const clientErrors: LoginErrors = {}
    if (!EMAIL_RE.test(email.trim())) clientErrors.email = 'Please enter a valid email address.'
    if (!password) clientErrors.password = 'Please enter your password.'
    setErrors(clientErrors)
    if (Object.keys(clientErrors).length > 0) {
      document.getElementById(Object.keys(clientErrors)[0])?.focus()
      return
    }

    setSubmitting(true)
    try {
      const session = await login({ email: email.trim(), password, remember })
      const target = !session.user.email_verified ? '/verify-email/notice' : redirect.from || '/dashboard'
      navigate(target, { replace: true })
    } catch (error) {
      const fieldErrors = getValidationErrors(error)
      if (fieldErrors?.email && Object.keys(fieldErrors).length === 1 && !fieldErrors.email.includes('valid')) {
        // "These credentials do not match our records." — पूरे form के ऊपर दिखाओ
        setFormError(fieldErrors.email)
        setPassword('')
      } else if (fieldErrors) {
        setErrors(fieldErrors)
      } else {
        // 429 (बहुत कोशिशें), 403 (account/workspace बंद), network error
        setFormError(getErrorMessage(error))
      }
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div>
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Welcome back</h1>
      <p className="mt-2 text-sm text-slate-600">Log in to your workspace to continue.</p>

      {showExpiredNotice && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800" role="status">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>Your session has expired. Please log in again.</span>
        </div>
      )}

      {successMessage && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-brand-200 bg-brand-50 p-3 text-sm text-brand-800" role="status">
          <CheckIcon className="mt-0.5 size-4 shrink-0" />
          <span>{successMessage}</span>
        </div>
      )}

      {formError && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{formError}</span>
        </div>
      )}

      <form onSubmit={handleSubmit} noValidate className="mt-8 space-y-5">
        <FormField id="email" label="Email" error={errors.email}>
          <input
            id="email"
            type="email"
            autoComplete="email"
            inputMode="email"
            autoFocus
            placeholder="you@company.com"
            value={email}
            onChange={(e) => {
              setEmail(e.target.value)
              if (errors.email) setErrors((prev) => ({ ...prev, email: undefined }))
            }}
            aria-invalid={!!errors.email}
            aria-describedby={errors.email ? 'email-error' : undefined}
            className={inputClass(!!errors.email)}
          />
        </FormField>

        <FormField id="password" label="Password" error={errors.password}>
          <div className="relative">
            <input
              id="password"
              type={showPassword ? 'text' : 'password'}
              autoComplete="current-password"
              placeholder="Enter your password"
              value={password}
              onChange={(e) => {
                setPassword(e.target.value)
                if (errors.password) setErrors((prev) => ({ ...prev, password: undefined }))
              }}
              aria-invalid={!!errors.password}
              aria-describedby={errors.password ? 'password-error' : undefined}
              className={`${inputClass(!!errors.password)} pr-11`}
            />
            <button
              type="button"
              onClick={() => setShowPassword((v) => !v)}
              className="absolute inset-y-0 right-0 grid w-11 place-items-center text-slate-500 hover:text-slate-700"
              aria-label={showPassword ? 'Hide password' : 'Show password'}
            >
              {showPassword ? <EyeOffIcon className="size-4.5" /> : <EyeIcon className="size-4.5" />}
            </button>
          </div>
        </FormField>

        <div className="flex items-center justify-between gap-4">
          <label className="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
            <input
              type="checkbox"
              checked={remember}
              onChange={(e) => setRemember(e.target.checked)}
              className="size-4 rounded border-slate-300 accent-brand-600"
            />
            Remember me for 30 days
          </label>
          <Link to="/forgot-password" className="text-sm font-medium text-brand-700 hover:text-brand-800">
            Forgot password?
          </Link>
        </div>

        <button
          type="submit"
          disabled={submitting}
          className="flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:cursor-not-allowed disabled:opacity-70"
        >
          {submitting && <SpinnerIcon className="size-4 animate-spin" />}
          {submitting ? 'Logging in…' : 'Log in'}
        </button>
      </form>

      <p className="mt-8 text-center text-sm text-slate-600">
        Don’t have an account?{' '}
        <Link to="/register" className="font-medium text-brand-700 hover:text-brand-800">
          Start your free trial
        </Link>
      </p>
    </div>
  )
}
