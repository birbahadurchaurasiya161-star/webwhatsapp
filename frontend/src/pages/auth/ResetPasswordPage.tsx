import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import type { LoginRedirectState } from '@/components/auth/RouteGuards'
import { FormField } from '@/components/forms/FormField'
import { PasswordStrength } from '@/components/forms/PasswordStrength'
import { AlertIcon, EyeIcon, EyeOffIcon, SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { validateNewPassword } from '@/lib/validation'
import { authService } from '@/services/authService'

type Errors = { password?: string; password_confirmation?: string }
type Status = 'checking' | 'ready' | 'invalid'

/**
 * /reset-password/:token?email=…  (email वाला link यहीं खुलता है)
 * 1. पहले backend से पूछो कि link valid है (expired/इस्तेमाल हो चुका → "Link expired" screen)
 * 2. नया password + confirm (strength meter, वही नियम जो server पर)
 * 3. सफल → /login पर "Password reset" message
 */
export function ResetPasswordPage() {
  const { token = '' } = useParams()
  const [params] = useSearchParams()
  const email = params.get('email') ?? ''
  const navigate = useNavigate()
  const { session, logout } = useAuth()

  const [status, setStatus] = useState<Status>(() => (token && email ? 'checking' : 'invalid'))
  const [invalidMessage, setInvalidMessage] = useState('This password reset link is incomplete. Please request a new one.')
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [errors, setErrors] = useState<Errors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const checked = useRef(false)

  useEffect(() => {
    if (!token || !email || checked.current) return
    checked.current = true // StrictMode में effect दो बार चलता है

    authService
      .validateResetToken(token, email)
      .then(() => setStatus('ready'))
      .catch((error) => {
        setInvalidMessage(getErrorMessage(error))
        setStatus('invalid')
      })
  }, [token, email])

  async function handleSubmit(e: FormEvent) {
    e.preventDefault()
    setFormError(null)

    const clientErrors = validateNewPassword(password, confirmation)
    setErrors(clientErrors)
    if (Object.keys(clientErrors).length > 0) {
      document.getElementById(Object.keys(clientErrors)[0])?.focus()
      return
    }

    setSubmitting(true)
    try {
      const data = await authService.resetPassword({ token, email, password, password_confirmation: confirmation })

      // कोई और account login था (shared computer) तो उसे भी बाहर करो
      // (उसकी session server पर पहले ही अमान्य हो चुकी हो सकती है — 401 को ignore करो)
      if (session) await logout().catch(() => undefined)

      const state: LoginRedirectState = { reason: 'password-reset', message: data.message, email }
      navigate('/login', { replace: true, state })
    } catch (error) {
      const fieldErrors = getValidationErrors(error)
      if (fieldErrors?.token) {
        setInvalidMessage(fieldErrors.token)
        setStatus('invalid')
      } else if (fieldErrors) {
        setErrors(fieldErrors)
      } else {
        setFormError(getErrorMessage(error))
      }
    } finally {
      setSubmitting(false)
    }
  }

  if (status === 'checking') {
    return (
      <div className="text-center" role="status">
        <SpinnerIcon className="mx-auto size-10 animate-spin text-brand-600" />
        <h1 className="mt-6 text-xl font-semibold text-slate-900">Checking your reset link…</h1>
      </div>
    )
  }

  if (status === 'invalid') {
    return (
      <div className="text-center">
        <span className="mx-auto grid size-14 place-items-center rounded-full bg-red-50 text-red-600">
          <AlertIcon className="size-7" />
        </span>
        <h1 className="mt-6 text-2xl font-semibold tracking-tight text-slate-900">Link expired</h1>
        <p className="mt-3 text-sm text-slate-600" role="alert">{invalidMessage}</p>
        <Link
          to="/forgot-password"
          className="mt-8 inline-flex items-center rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700"
        >
          Request a new link
        </Link>
        <p className="mt-6 text-sm">
          <Link to="/login" className="font-medium text-brand-700 hover:text-brand-800">
            Back to log in
          </Link>
        </p>
      </div>
    )
  }

  return (
    <div>
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Set a new password</h1>
      <p className="mt-2 text-sm text-slate-600">
        For <span className="font-medium text-slate-900">{email}</span>. After resetting, you’ll be logged out of all
        other devices.
      </p>

      {formError && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{formError}</span>
        </div>
      )}

      <form onSubmit={handleSubmit} noValidate className="mt-8 space-y-5">
        {/* Password managers के लिए छिपा username field */}
        <input type="email" name="email" value={email} autoComplete="username" readOnly hidden />

        <FormField id="password" label="New password" error={errors.password}>
          <div className="relative">
            <input
              id="password"
              type={showPassword ? 'text' : 'password'}
              autoComplete="new-password"
              autoFocus
              placeholder="Create a strong password"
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
          <PasswordStrength password={password} />
        </FormField>

        <FormField id="password_confirmation" label="Confirm new password" error={errors.password_confirmation}>
          <input
            id="password_confirmation"
            type={showPassword ? 'text' : 'password'}
            autoComplete="new-password"
            placeholder="Re-enter your new password"
            value={confirmation}
            onChange={(e) => {
              setConfirmation(e.target.value)
              if (errors.password_confirmation) setErrors((prev) => ({ ...prev, password_confirmation: undefined }))
            }}
            aria-invalid={!!errors.password_confirmation}
            aria-describedby={errors.password_confirmation ? 'password_confirmation-error' : undefined}
            className={inputClass(!!errors.password_confirmation)}
          />
        </FormField>

        <button
          type="submit"
          disabled={submitting}
          className="flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:cursor-not-allowed disabled:opacity-70"
        >
          {submitting && <SpinnerIcon className="size-4 animate-spin" />}
          {submitting ? 'Resetting…' : 'Reset password'}
        </button>
      </form>
    </div>
  )
}
