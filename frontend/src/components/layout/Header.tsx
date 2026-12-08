import { useState } from 'react'
import { Link, NavLink, useNavigate } from 'react-router'
import { CloseIcon, MenuIcon } from '@/components/icons'
import { Logo } from '@/components/layout/Logo'
import { useAuth } from '@/hooks/useAuth'

const navItems = [
  { label: 'Home', to: '/' },
  { label: 'Features', to: '/#features' },
  { label: 'System Status', to: '/status' },
]

// "/#features" जैसे links किसी page section पर ले जाते हैं, इसलिए उन्हें "active" नहीं दिखाते
const navLinkClass =
  (to: string) =>
  ({ isActive }: { isActive: boolean }) =>
    `rounded-lg px-3 py-2 text-sm font-medium transition-colors ${
      isActive && !to.includes('#') ? 'text-brand-700' : 'text-slate-600 hover:text-slate-900'
    }`

export function Header() {
  const [open, setOpen] = useState(false)

  return (
    <header className="sticky top-0 z-40 border-b border-slate-200/70 bg-white/80 backdrop-blur">
      <div className="mx-auto flex h-16 max-w-6xl items-center justify-between px-4 sm:px-6">
        <Logo />

        {/* Desktop navigation */}
        <nav className="hidden items-center gap-1 md:flex" aria-label="Main">
          {navItems.map((item) => (
            <NavLink key={item.to} to={item.to} end className={navLinkClass(item.to)}>
              {item.label}
            </NavLink>
          ))}
        </nav>

        <div className="hidden md:block">
          <AccountActions />
        </div>

        {/* Mobile menu button */}
        <button
          type="button"
          className="grid size-10 place-items-center rounded-lg text-slate-600 hover:bg-slate-100 md:hidden"
          onClick={() => setOpen((v) => !v)}
          aria-expanded={open}
          aria-label={open ? 'Close menu' : 'Open menu'}
        >
          {open ? <CloseIcon className="size-5" /> : <MenuIcon className="size-5" />}
        </button>
      </div>

      {/* Mobile navigation */}
      {open && (
        <nav className="border-t border-slate-200 bg-white px-4 py-3 md:hidden" aria-label="Mobile">
          <div className="flex flex-col gap-1">
            {navItems.map((item) => (
              <NavLink key={item.to} to={item.to} end className={navLinkClass(item.to)} onClick={() => setOpen(false)}>
                {item.label}
              </NavLink>
            ))}
            <div className="mt-2 border-t border-slate-100 pt-3">
              <AccountActions onNavigate={() => setOpen(false)} />
            </div>
          </div>
        </nav>
      )}
    </header>
  )
}

/** Login नहीं → "Log in" + "Start free trial"; login है → Dashboard + नाम + Log out */
function AccountActions({ onNavigate }: { onNavigate?: () => void }) {
  const { session, loading, logout } = useAuth()
  const navigate = useNavigate()

  if (loading) return <span className="inline-block h-9 w-32" aria-hidden="true" />

  if (!session) {
    return (
      <div className="flex items-center gap-2">
        <Link
          to="/login"
          onClick={onNavigate}
          className="rounded-lg px-3 py-2 text-sm font-semibold text-slate-700 transition hover:text-slate-900"
        >
          Log in
        </Link>
        <Link
          to="/register"
          onClick={onNavigate}
          className="inline-flex items-center rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700"
        >
          Start free trial
        </Link>
      </div>
    )
  }

  return (
    <div className="flex items-center gap-3">
      {session.user.email_verified && (
        <Link
          to="/dashboard"
          onClick={onNavigate}
          className="rounded-lg bg-brand-600 px-3 py-1.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700"
        >
          Dashboard
        </Link>
      )}
      <div className="text-right leading-tight">
        <p className="text-sm font-medium text-slate-900">{session.user.name}</p>
        <p className="text-xs text-slate-500">{session.tenant?.name}</p>
      </div>
      {!session.user.email_verified && (
        <Link
          to="/verify-email/notice"
          onClick={onNavigate}
          className="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 ring-1 ring-amber-200"
        >
          Verify email
        </Link>
      )}
      <button
        type="button"
        onClick={() => {
          onNavigate?.()
          void logout().then(() => navigate('/login', { replace: true }))
        }}
        className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
      >
        Log out
      </button>
    </div>
  )
}
