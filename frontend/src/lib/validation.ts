/**
 * Registration form की browser-side जाँच।
 * नियम backend (RegisterRequest + Password::defaults) जैसे ही हैं — ताकि user को
 * तुरंत error दिखे। असली सुरक्षा फिर भी server पर होती है (browser की जाँच bypass हो सकती है)।
 */

export interface RegisterForm {
  name: string
  business_name: string
  email: string
  country_code: string
  mobile: string
  password: string
  password_confirmation: string
}

export type RegisterErrors = Partial<Record<keyof RegisterForm | 'phone', string>>

export const countryCodes = [
  { code: '+91', label: 'IN +91' },
  { code: '+977', label: 'NP +977' },
  { code: '+971', label: 'AE +971' },
  { code: '+1', label: 'US +1' },
  { code: '+44', label: 'GB +44' },
  { code: '+65', label: 'SG +65' },
  { code: '+61', label: 'AU +61' },
] as const

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/
const E164_RE = /^\+[1-9]\d{7,14}$/

/** "+91" + "98765 43210" → "+919876543210" (E.164 format — WhatsApp यही इस्तेमाल करता है) */
export function toE164(countryCode: string, mobile: string): string {
  return countryCode + mobile.replace(/\D/g, '').replace(/^0+/, '')
}

export function passwordChecks(password: string) {
  return [
    { label: 'At least 8 characters', ok: password.length >= 8 },
    { label: 'Upper & lowercase letters', ok: /[a-z]/.test(password) && /[A-Z]/.test(password) },
    { label: 'At least one number', ok: /\d/.test(password) },
    { label: 'A symbol (recommended)', ok: /[^A-Za-z0-9]/.test(password) },
  ]
}

/** 0–4 — strength meter के लिए */
export function passwordScore(password: string): number {
  if (!password) return 0
  const passed = passwordChecks(password).filter((c) => c.ok).length
  return password.length >= 12 && passed === 4 ? 4 : Math.min(passed, 3)
}

/** नया password + confirm — register और reset password दोनों में एक ही नियम */
export function validateNewPassword(password: string, confirmation: string) {
  const errors: { password?: string; password_confirmation?: string } = {}
  const [length, cases, number] = passwordChecks(password)

  if (!password) errors.password = 'Please create a password.'
  else if (!length.ok || !cases.ok || !number.ok)
    errors.password = 'Use 8+ characters with upper & lowercase letters and a number.'
  else if (password.length > 72) errors.password = 'Password must not be longer than 72 characters.'

  if (!confirmation) errors.password_confirmation = 'Please confirm your password.'
  else if (password !== confirmation) errors.password_confirmation = 'Passwords do not match.'

  return errors
}

export function validateRegister(form: RegisterForm): RegisterErrors {
  const errors: RegisterErrors = {}
  const name = form.name.trim()
  const business = form.business_name.trim()

  if (name.length < 2) errors.name = 'Please enter your full name.'
  else if (name.length > 100) errors.name = 'Name must not be longer than 100 characters.'

  if (business.length < 2) errors.business_name = 'Please enter your business name.'
  else if (business.length > 150) errors.business_name = 'Business name must not be longer than 150 characters.'

  if (!EMAIL_RE.test(form.email.trim())) errors.email = 'Please enter a valid email address.'

  if (!form.mobile.trim()) errors.mobile = 'Please enter your mobile number.'
  else if (!E164_RE.test(toE164(form.country_code, form.mobile))) errors.mobile = 'Please enter a valid mobile number.'

  Object.assign(errors, validateNewPassword(form.password, form.password_confirmation))

  return errors
}
