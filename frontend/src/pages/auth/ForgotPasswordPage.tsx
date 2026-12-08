import { useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { AlertIcon, MailIcon, SpinnerIcon } from '@/components/icons'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { authService } from '@/services/authService'

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/
const RESEND_SECONDS = 60

/**
 * /forgot-password — email डालो, reset link पाओ।
 * Server हमेशा एक ही message देता है (email registered हो या न हो) —
 * ताकि कोई यह पता न लगा सके कि किसका account है।
 */
export function ForgotPasswordPage() {
  const [email, setEmail] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [formError, setFormError] = useState<string | null>(null)
  const [sentMessage, setSentMessage] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [cooldown, setCooldown] = useState(0)

  // "Resend" बटन 60 सेकंड बाद (server भी एक user को 60 सेकंड में एक ही email भेजता है)
  useEffect(() => {
    if (cooldown <= 0) return
    const timer = setTimeout(() => setCooldown((s) => s - 1), 1000)
    return () => clearTimeout(timer)
  }, [cooldown])

  async function send(e?: FormEvent) {
    e?.preventDefault()
    setFormError(null)

    if (!EMAIL_RE.test(email.trim())) {
      setError('Please enter a valid email address.')
      document.getElementById('email')?.focus()
      return
    }
    setError(null)

    setSubmitting(true)
    try {
      const data = await authService.forgotPassword(email.trim())
      setSentMessage(data.message)
      setCooldown(RESEND_SECONDS)
    } catch (err) {
      const fieldErrors = getValidationErrors(err)
      if (fieldErrors?.email) setError(fieldErrors.email)
      else setFormError(getErrorMessage(err))
    } finally {
      setSubmitting(false)
    }
  }

  if (sentMessage) {
    return (
      <div className="text-center">
        <span className="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
          <MailIcon className="size-7" />
        </span>
        <h1 className="mt-6 text-2xl font-semibold tracking-tight text-slate-900">Check your email</h1>
        <p className="mt-3 text-sm text-slate-600" role="status">{sentMessage}</p>
        <p className="mt-2 text-xs text-slate-500">
          Sent to <span className="font-medium text-slate-700">{email.trim()}</span>. The link expires in 60 minutes and
          works only once. Check your spam folder if you don’t see it.
        </p>

        {formError && <p className="mt-6 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">{formError}</p>}

        <button
          type="button"
          onClick={() => send()}
          disabled={cooldown > 0 || submitting}
          className="mt-8 inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {submitting && <SpinnerIcon className="size-4 animate-spin" />}
          {cooldown > 0 ? `Resend link in ${cooldown}s` : 'Resend link'}
        </button>

        <p className="mt-6 text-sm text-slate-600">
          <button type="button" onClick={() => setSentMessage(null)} className="font-medium text-brand-700 hover:text-brand-800">
            Use a different email
          </button>
          <span className="mx-2 text-slate-300">·</span>
          <Link to="/login" className="font-medium text-brand-700 hover:text-brand-800">
            Back to log in
          </Link>
        </p>
      </div>
    )
  }

  return (
    <div>
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Forgot your password?</h1>
      <p className="mt-2 text-sm text-slate-600">
        Enter the email you use for your account and we’ll send you a link to reset your password.
      </p>

      {formError && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{formError}</span>
        </div>
      )}

      <form onSubmit={send} noValidate className="mt-8 space-y-5">
        <FormField id="email" label="Email" error={error ?? undefined}>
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
              if (error) setError(null)
            }}
            aria-invalid={!!error}
            aria-describedby={error ? 'email-error' : undefined}
            className={inputClass(!!error)}
          />
        </FormField>

        <button
          type="submit"
          disabled={submitting}
          className="flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:cursor-not-allowed disabled:opacity-70"
        >
          {submitting && <SpinnerIcon className="size-4 animate-spin" />}
          {submitting ? 'Sending…' : 'Send reset link'}
        </button>
      </form>

      <p className="mt-8 text-center text-sm text-slate-600">
        Remembered it?{' '}
        <Link to="/login" className="font-medium text-brand-700 hover:text-brand-800">
          Back to log in
        </Link>
      </p>
    </div>
  )
}
