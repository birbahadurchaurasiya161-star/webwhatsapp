import { useState, type ComponentType, type SVGProps } from 'react'
import { Link, NavLink, Outlet, useMatch, useNavigate } from 'react-router'
import {
  BotIcon,
  CardIcon,
  ChartIcon,
  ChatBubbleIcon,
  CloseIcon,
  ContactsIcon,
  GridIcon,
  InboxIcon,
  InstagramIcon,
  YouTubeIcon,
  LogoutIcon,
  MegaphoneIcon,
  MenuIcon,
  PlugIcon,
  SettingsIcon,
  TargetIcon,
  TaskIcon,
  TemplateIcon,
  SparkIcon,
  PencilIcon,
  UsersIcon,
} from '@/components/icons'
import { useAuth } from '@/hooks/useAuth'
import { config } from '@/lib/config'

type NavItem = { to: string; label: string; icon: ComponentType<SVGProps<SVGSVGElement>> }

const NAV_GROUPS: { title?: string; items: NavItem[] }[] = [
  {
    items: [
      { to: '/dashboard', label: 'Dashboard', icon: GridIcon },
      { to: '/inbox', label: 'WhatsApp Inbox', icon: InboxIcon },
      { to: '/instagram', label: 'Instagram DMs', icon: InstagramIcon },
      { to: '/contacts', label: 'Contacts', icon: ContactsIcon },
      { to: '/leads', label: 'Leads', icon: TargetIcon },
      { to: '/tasks', label: 'Tasks', icon: TaskIcon },
    ],
  },
  {
    title: 'Engage',
    items: [
      { to: '/campaigns', label: 'Campaigns', icon: MegaphoneIcon },
      { to: '/automation', label: 'Automation', icon: BotIcon },
      { to: '/templates', label: 'Templates', icon: TemplateIcon },
      { to: '/designs', label: 'Design editor', icon: PencilIcon },
      { to: '/library', label: 'Asset library', icon: SparkIcon },
      { to: '/reports', label: 'Reports', icon: ChartIcon },
      { to: '/youtube', label: 'YouTube Tracking', icon: YouTubeIcon },
    ],
  },
  {
    title: 'Workspace',
    items: [
      { to: '/integrations', label: 'Integrations', icon: PlugIcon },
      { to: '/team', label: 'Team', icon: UsersIcon },
      { to: '/billing', label: 'Billing', icon: CardIcon },
      { to: '/settings', label: 'Settings', icon: SettingsIcon },
    ],
  },
]

/**
 * Customer app का ढाँचा: बाएँ sidebar (mobile पर drawer), ऊपर workspace + user menu।
 * सिर्फ़ login + verified users (router में ProtectedRoute)।
 */
export function DashboardLayout() {
  const { session, logout } = useAuth()
  const navigate = useNavigate()
  // Design editor पूरी चौड़ाई लेता है (canvas + panels)
  const designEditor = useMatch('/designs/:id') !== null
  const flowBuilder = useMatch('/automation/flow/:id') !== null
  const fullBleed = designEditor || flowBuilder
  const [menuOpen, setMenuOpen] = useState(false)
  const [userOpen, setUserOpen] = useState(false)

  if (!session) return null
  const { user, tenant, role } = session

  async function handleLogout() {
    try {
      await logout()
    } finally {
      navigate('/login', { replace: true })
    }
  }

  const sidebar = (
    <nav className="flex h-full flex-col border-r border-slate-200 bg-white" aria-label="Main">
      <div className="flex h-16 shrink-0 items-center gap-2.5 border-b border-slate-100 px-5">
        <span className="grid size-8 place-items-center rounded-lg bg-brand-600 text-white shadow-sm shadow-brand-600/30">
          <ChatBubbleIcon className="size-4.5" />
        </span>
        <span className="text-base font-semibold tracking-tight text-slate-900">{config.appName}</span>
      </div>

      <div className="flex-1 space-y-6 overflow-y-auto px-3 py-5">
        {NAV_GROUPS.map((group, i) => (
          <div key={group.title ?? i}>
            {group.title && <p className="mb-2 px-3 text-xs font-semibold tracking-wide text-slate-400 uppercase">{group.title}</p>}
            <ul className="space-y-0.5">
              {group.items.map(({ to, label, icon: Icon }) => (
                <li key={to}>
                  <NavLink
                    to={to}
                    onClick={() => setMenuOpen(false)}
                    className={({ isActive }) =>
                      `flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition ${
                        isActive ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                      }`
                    }
                  >
                    <Icon className="size-5 shrink-0" />
                    {label}
                  </NavLink>
                </li>
              ))}
            </ul>
          </div>
        ))}
      </div>

      {tenant?.status === 'trialing' && tenant.trial_ends_at && (
        <Link to="/billing" className="m-3 block rounded-lg bg-brand-50 p-3 text-xs text-brand-800 hover:bg-brand-100">
          <p className="font-semibold">Free trial</p>
          <p className="mt-0.5">Ends on {new Date(tenant.trial_ends_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })}</p>
          <p className="mt-1 font-medium underline">See plans</p>
        </Link>
      )}
    </nav>
  )

  return (
    <div className="min-h-dvh bg-slate-50">
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-64 lg:block">{sidebar}</aside>

      {menuOpen && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-slate-900/40" onClick={() => setMenuOpen(false)} />
          <aside className="absolute inset-y-0 left-0 w-64 shadow-xl">
            {sidebar}
            <button
              type="button"
              onClick={() => setMenuOpen(false)}
              className="absolute top-4 -right-11 rounded-md bg-white p-1.5 text-slate-700 shadow"
              aria-label="Close menu"
            >
              <CloseIcon className="size-5" />
            </button>
          </aside>
        </div>
      )}

      <div className="lg:pl-64">
        <header className="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/90 px-4 backdrop-blur sm:px-6">
          <button
            type="button"
            onClick={() => setMenuOpen(true)}
            className="rounded-md p-1.5 text-slate-600 hover:bg-slate-100 lg:hidden"
            aria-label="Open menu"
          >
            <MenuIcon className="size-6" />
          </button>

          <div className="min-w-0">
            <p className="truncate text-sm font-semibold text-slate-900">{tenant?.name}</p>
            <p className="truncate text-xs text-slate-500 capitalize">{role ?? 'member'}</p>
          </div>

          <div className="relative ml-auto">
            <button
              type="button"
              onClick={() => setUserOpen((v) => !v)}
              aria-expanded={userOpen}
              aria-haspopup="menu"
              className="flex items-center gap-2.5 rounded-full p-0.5 pr-2 hover:bg-slate-100"
            >
              <span className="grid size-9 place-items-center rounded-full bg-brand-600 text-sm font-semibold text-white">
                {user.name.charAt(0).toUpperCase()}
              </span>
              <span className="hidden text-left sm:block">
                <span className="block text-sm font-medium text-slate-900">{user.name}</span>
                <span className="block text-xs text-slate-500">{user.email}</span>
              </span>
            </button>
            {userOpen && (
              <>
                <div className="fixed inset-0 z-10" onClick={() => setUserOpen(false)} />
                <div role="menu" className="absolute right-0 z-20 mt-2 w-52 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg">
                  <NavLink
                    to="/settings"
                    role="menuitem"
                    onClick={() => setUserOpen(false)}
                    className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-50"
                  >
                    <SettingsIcon className="size-4" /> Settings
                  </NavLink>
                  <button
                    type="button"
                    role="menuitem"
                    onClick={handleLogout}
                    className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-rose-600 hover:bg-rose-50"
                  >
                    <LogoutIcon className="size-4" /> Log out
                  </button>
                </div>
              </>
            )}
          </div>
        </header>

        <main className={fullBleed ? '' : 'mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:py-8'}>
          <Outlet />
        </main>
      </div>
    </div>
  )
}
