import { useState, type ChangeEvent, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { PasswordStrength } from '@/components/forms/PasswordStrength'
import { AlertIcon, EyeIcon, EyeOffIcon, SpinnerIcon } from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { countryCodes, toE164, validateRegister, type RegisterErrors, type RegisterForm } from '@/lib/validation'
import { authService } from '@/services/authService'

const initialForm: RegisterForm = {
  name: '',
  business_name: '',
  email: '',
  country_code: '+91',
  mobile: '',
  password: '',
  password_confirmation: '',
}

/**
 * /register — नया business sign up
 * 1. Browser में जाँच (तुरंत error)  2. API call  3. Server के 422 errors field के नीचे
 * 4. सफल → session login + "check your email" page
 */
export function RegisterPage() {
  const navigate = useNavigate()
  const { session, setSession } = useAuth()
  const [form, setForm] = useState<RegisterForm>(initialForm)
  const [errors, setErrors] = useState<RegisterErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [showPassword, setShowPassword] = useState(false)
  const [submitted, setSubmitted] = useState(false)

  // पहले से login है (और यह form अभी submit नहीं हुआ) → सीधे आगे
  if (session && !submitting && !submitted) {
    return <Navigate to={session.user.email_verified ? '/dashboard' : '/verify-email/notice'} replace />
  }

  const update = (field: keyof RegisterForm) => (e: ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
    const value = e.target.value
    setForm((prev) => ({ ...prev, [field]: value }))
    // Type करते ही उस field का पुराना error हटाओ
    if (errors[field] || (field === 'mobile' && errors.phone)) {
      setErrors((prev) => ({ ...prev, [field]: undefined, ...(field === 'mobile' ? { phone: undefined } : {}) }))
    }
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault()
    setFormError(null)

    const clientErrors = validateRegister(form)
    setErrors(clientErrors)
    if (Object.keys(clientErrors).length > 0) {
      document.getElementById(Object.keys(clientErrors)[0])?.focus()
      return
    }

    setSubmitting(true)
    try {
      const data = await authService.register({
        name: form.name.trim(),
        business_name: form.business_name.trim(),
        email: form.email.trim(),
        phone: toE164(form.country_code, form.mobile),
        password: form.password,
        password_confirmation: form.password_confirmation,
      })
      setSubmitted(true)
      setSession({ user: data.user, tenant: data.tenant, role: data.role })
      navigate('/verify-email/notice', { replace: true, state: { email: data.user.email } })
    } catch (error) {
      const serverErrors = getValidationErrors(error)
      if (serverErrors) {
        // Server "phone" कहता है, हमारे form में field "mobile" है
        const { phone, ...rest } = serverErrors
        setErrors({ ...rest, ...(phone ? { mobile: phone } : {}) })
      } else {
        setFormError(getErrorMessage(error))
      }
    } finally {
      setSubmitting(false)
    }
  }

  const describedBy = (field: keyof RegisterForm) => (errors[field] ? `${field}-error` : undefined)

  return (
    <div>
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Create your account</h1>
      <p className="mt-2 text-sm text-slate-600">Start your 14-day free trial. No credit card required.</p>

      {formError && (
        <div className="mt-6 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          <span>{formError}</span>
        </div>
      )}

      <form onSubmit={handleSubmit} noValidate className="mt-8 space-y-5">
        <div className="grid gap-5 sm:grid-cols-2">
          <FormField id="name" label="Full name" error={errors.name}>
            <input
              id="name"
              type="text"
              autoComplete="name"
              placeholder="Ravi Sharma"
              value={form.name}
              onChange={update('name')}
              aria-invalid={!!errors.name}
              aria-describedby={describedBy('name')}
              className={inputClass(!!errors.name)}
            />
          </FormField>

          <FormField id="business_name" label="Business name" error={errors.business_name}>
            <input
              id="business_name"
              type="text"
              autoComplete="organization"
              placeholder="Sharma Electronics"
              value={form.business_name}
              onChange={update('business_name')}
              aria-invalid={!!errors.business_name}
              aria-describedby={describedBy('business_name')}
              className={inputClass(!!errors.business_name)}
            />
          </FormField>
        </div>

        <FormField id="email" label="Work email" error={errors.email}>
          <input
            id="email"
            type="email"
            autoComplete="email"
            inputMode="email"
            placeholder="you@company.com"
            value={form.email}
            onChange={update('email')}
            aria-invalid={!!errors.email}
            aria-describedby={describedBy('email')}
            className={inputClass(!!errors.email)}
          />
        </FormField>

        <FormField id="mobile" label="Mobile number" error={errors.mobile} hint="We'll use this to contact you about your account.">
          <div className="flex gap-2">
            <select
              aria-label="Country code"
              value={form.country_code}
              onChange={update('country_code')}
              className={`${inputClass(false).replace("w-full", "")} w-28 shrink-0 pr-2`}
            >
              {countryCodes.map((c) => (
                <option key={c.code} value={c.code}>
                  {c.label}
                </option>
              ))}
            </select>
            <input
              id="mobile"
              type="tel"
              autoComplete="tel-national"
              inputMode="tel"
              placeholder="98765 43210"
              value={form.mobile}
              onChange={update('mobile')}
              aria-invalid={!!errors.mobile}
              aria-describedby={describedBy('mobile')}
              className={inputClass(!!errors.mobile)}
            />
          </div>
        </FormField>

        <FormField id="password" label="Password" error={errors.password}>
          <div className="relative">
            <input
              id="password"
              type={showPassword ? 'text' : 'password'}
              autoComplete="new-password"
              placeholder="Create a strong password"
              value={form.password}
              onChange={update('password')}
              aria-invalid={!!errors.password}
              aria-describedby={describedBy('password')}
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
          <PasswordStrength password={form.password} />
        </FormField>

        <FormField id="password_confirmation" label="Confirm password" error={errors.password_confirmation}>
          <input
            id="password_confirmation"
            type={showPassword ? 'text' : 'password'}
            autoComplete="new-password"
            placeholder="Re-enter your password"
            value={form.password_confirmation}
            onChange={update('password_confirmation')}
            aria-invalid={!!errors.password_confirmation}
            aria-describedby={describedBy('password_confirmation')}
            className={inputClass(!!errors.password_confirmation)}
          />
        </FormField>

        <button
          type="submit"
          disabled={submitting}
          className="flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:cursor-not-allowed disabled:opacity-70"
        >
          {submitting && <SpinnerIcon className="size-4 animate-spin" />}
          {submitting ? 'Creating your account…' : 'Create account'}
        </button>

        <p className="text-center text-xs text-slate-500">
          By creating an account you agree to our Terms of Service and Privacy Policy.
        </p>
      </form>

      <p className="mt-8 text-center text-sm text-slate-600">
        Already have an account?{' '}
        <Link to="/login" className="font-medium text-brand-700 hover:text-brand-800">
          Log in
        </Link>
      </p>
    </div>
  )
}
