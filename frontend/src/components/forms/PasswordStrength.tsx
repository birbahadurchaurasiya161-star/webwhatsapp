import { CheckIcon } from '@/components/icons'
import { passwordChecks, passwordScore } from '@/lib/validation'

const levels = [
  { label: '', bar: 'bg-slate-200', text: 'text-slate-500' },
  { label: 'Weak', bar: 'bg-red-500', text: 'text-red-600' },
  { label: 'Fair', bar: 'bg-amber-500', text: 'text-amber-600' },
  { label: 'Good', bar: 'bg-brand-500', text: 'text-brand-700' },
  { label: 'Strong', bar: 'bg-brand-600', text: 'text-brand-700' },
]

/** Password कितना मज़बूत है — 4 bars + checklist */
export function PasswordStrength({ password }: { password: string }) {
  const score = passwordScore(password)
  const level = levels[score]

  return (
    <div className="mt-2" aria-live="polite">
      <div className="flex items-center gap-3">
        <div className="flex flex-1 gap-1">
          {[1, 2, 3, 4].map((i) => (
            <span key={i} className={`h-1.5 flex-1 rounded-full transition-colors ${i <= score ? level.bar : 'bg-slate-200'}`} />
          ))}
        </div>
        {password && <span className={`w-12 text-right text-xs font-medium ${level.text}`}>{level.label}</span>}
      </div>
      <ul className="mt-2 grid grid-cols-1 gap-1 sm:grid-cols-2">
        {passwordChecks(password).map((check) => (
          <li key={check.label} className={`flex items-center gap-1.5 text-xs ${check.ok ? 'text-brand-700' : 'text-slate-500'}`}>
            <CheckIcon className={`size-3.5 ${check.ok ? 'opacity-100' : 'opacity-30'}`} />
            {check.label}
          </li>
        ))}
      </ul>
    </div>
  )
}
