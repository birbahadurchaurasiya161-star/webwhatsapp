import { Outlet } from 'react-router'
import { CheckIcon } from '@/components/icons'
import { Logo } from '@/components/layout/Logo'

const highlights = [
  'Official WhatsApp Business API',
  'Shared team inbox & CRM',
  'Broadcast campaigns & chatbots',
  '14-day free trial — no card required',
]

/**
 * Sign up / verify email pages का ढाँचा:
 * बाईं ओर form, दाईं ओर (बड़ी screen पर) brand panel।
 */
export function AuthLayout() {
  return (
    <div className="grid min-h-dvh lg:grid-cols-[1fr_minmax(0,560px)]">
      <div className="flex flex-col px-4 py-6 sm:px-8">
        <Logo />
        <main className="flex flex-1 items-center justify-center py-10">
          <div className="w-full max-w-md">
            <Outlet />
          </div>
        </main>
      </div>

      <aside className="relative hidden overflow-hidden bg-gradient-to-br from-brand-700 via-brand-600 to-teal-600 p-12 text-white lg:flex lg:flex-col lg:justify-center">
        <div className="pointer-events-none absolute -top-24 -right-24 size-72 rounded-full bg-white/10 blur-2xl" />
        <div className="pointer-events-none absolute -bottom-32 -left-16 size-80 rounded-full bg-teal-300/20 blur-3xl" />
        <div className="relative">
          <h2 className="text-3xl font-semibold leading-tight tracking-tight">
            Grow your business on WhatsApp.
          </h2>
          <p className="mt-4 max-w-sm text-brand-50/90">
            Bring every customer conversation, campaign and lead into one simple workspace.
          </p>
          <ul className="mt-8 space-y-3">
            {highlights.map((item) => (
              <li key={item} className="flex items-center gap-3 text-sm">
                <span className="grid size-6 place-items-center rounded-full bg-white/15">
                  <CheckIcon className="size-3.5" />
                </span>
                {item}
              </li>
            ))}
          </ul>
        </div>
      </aside>
    </div>
  )
}
