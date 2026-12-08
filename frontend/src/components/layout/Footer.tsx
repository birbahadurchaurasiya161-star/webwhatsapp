import { config } from '@/lib/config'

const currentYear = new Date().getFullYear()

export function Footer() {
  return (
    <footer className="border-t border-slate-200 bg-slate-50">
      <div className="mx-auto flex max-w-6xl flex-col items-center justify-between gap-3 px-4 py-8 text-sm text-slate-500 sm:flex-row sm:px-6">
        <p>
          © {currentYear} {config.appName}. All rights reserved.
        </p>
        <p>Built on the official WhatsApp Business Platform.</p>
      </div>
    </footer>
  )
}
