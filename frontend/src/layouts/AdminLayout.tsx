import { useState } from 'react'
import { Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import {
  AlertIcon,
  BuildingIcon,
  CalendarIcon,
  ChartIcon,
  ChatBubbleIcon,
  CardIcon,
  CheckIcon,
  CloseIcon,
  GridIcon,
  ListIcon,
  LogoutIcon,
  MenuIcon,
  SettingsIcon,
  ShieldIcon,
  SparkIcon,
  UsersIcon,
} from '@/components/icons'
import { useAdminAuth } from '@/hooks/useAdminAuth'
import { config } from '@/lib/config'

const NAV = [
  { to: '/admin', label: 'Dashboard', icon: GridIcon, end: true },
  { to: '/admin/businesses', label: 'Businesses', icon: BuildingIcon },
  { to: '/admin/users', label: 'Users', icon: UsersIcon },
  { to: '/admin/subscriptions', label: 'Subscriptions', icon: CalendarIcon },
  { to: '/admin/plans', label: 'Plans & pricing', icon: CardIcon },
  { to: '/admin/payments', label: 'Payments', icon: CheckIcon },
  { to: '/admin/reports', label: 'Reports', icon: ChartIcon },
  { to: '/admin/whatsapp', label: 'WhatsApp', icon: ChatBubbleIcon },
  { to: '/admin/library', label: 'Asset library', icon: SparkIcon },
  { to: '/admin/system', label: 'System & logs', icon: AlertIcon },
  { to: '/admin/audit-logs', label: 'Audit logs', icon: ListIcon },
  { to: '/admin/security', label: 'Security', icon: ShieldIcon },
  { to: '/admin/settings', label: 'Settings', icon: SettingsIcon },
]

/**
 * Super Admin layout — बाएँ sidebar (mobile पर drawer), ऊपर admin + logout।
 */
export function AdminLayout() {
  const { admin, logout } = useAdminAuth()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const [open, setOpen] = useState(false)
  const [loggingOut, setLoggingOut] = useState(false)

  async function handleLogout() {
    setLoggingOut(true)
    try {
      await logout()
    } finally {
      navigate('/admin/login', { replace: true })
    }
  }

  const sidebar = (
    <nav className="flex h-full flex-col bg-slate-900 text-slate-300" aria-label="Admin">
      <div className="flex h-16 items-center gap-2.5 px-5">
        <span className="grid size-8 place-items-center rounded-lg bg-brand-500 text-white">
          <ShieldIcon className="size-5" />
        </span>
        <div className="leading-tight">
          <p className="text-sm font-semibold text-white">{config.appName}</p>
          <p className="text-xs text-slate-400">Super Admin</p>
        </div>
      </div>
      <ul className="flex-1 space-y-1 px-3 py-4">
        {NAV.map(({ to, label, icon: Icon, end }) => (
          <li key={to}>
            <NavLink
              to={to}
              end={end}
              onClick={() => setOpen(false)}
              className={({ isActive }) =>
                `flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition ${
                  isActive ? 'bg-slate-800 text-white' : 'hover:bg-slate-800/60 hover:text-white'
                }`
              }
            >
              <Icon className="size-5 shrink-0" />
              {label}
            </NavLink>
          </li>
        ))}
      </ul>
      <div className="border-t border-slate-800 p-4 text-xs text-slate-500">Platform administration · restricted access</div>
    </nav>
  )

  return (
    <div className="min-h-screen bg-slate-50">
      {/* Desktop sidebar */}
      <aside className="fixed inset-y-0 left-0 hidden w-64 lg:block">{sidebar}</aside>

      {/* Mobile drawer */}
      {open && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setOpen(false)} />
          <aside className="absolute inset-y-0 left-0 w-64 shadow-xl">
            {sidebar}
            <button
              type="button"
              onClick={() => setOpen(false)}
              className="absolute top-4 -right-11 rounded-md bg-slate-900 p-1.5 text-white"
              aria-label="Close menu"
            >
              <CloseIcon className="size-5" />
            </button>
          </aside>
        </div>
      )}

      <div className="lg:pl-64">
        <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-4 border-b border-slate-200 bg-white/90 px-4 backdrop-blur sm:px-6">
          <button
            type="button"
            onClick={() => setOpen(true)}
            className="rounded-md p-1.5 text-slate-600 hover:bg-slate-100 lg:hidden"
            aria-label="Open menu"
          >
            <MenuIcon className="size-6" />
          </button>
          <div className="ml-auto flex items-center gap-3">
            <div className="hidden text-right sm:block">
              <p className="text-sm font-medium text-slate-900">{admin?.name}</p>
              <p className="text-xs text-slate-500">{admin?.email}</p>
            </div>
            <span className="grid size-9 place-items-center rounded-full bg-slate-900 text-sm font-semibold text-white">
              {admin?.name.charAt(0).toUpperCase()}
            </span>
            <button
              type="button"
              onClick={handleLogout}
              disabled={loggingOut}
              className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
            >
              <LogoutIcon className="size-4" />
              <span className="hidden sm:inline">Log out</span>
            </button>
          </div>
        </header>

        <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:py-8">
          {/* 2FA ज़रूरी पर setup नहीं → सिर्फ़ Security page (API भी यही रोकता है) */}
          {admin?.two_factor_required && !admin.two_factor_enabled && pathname !== '/admin/security' ? (
            <Navigate to="/admin/security" replace />
          ) : (
            <Outlet />
          )}
        </main>
      </div>
    </div>
  )
}
