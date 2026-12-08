import { SystemStatusCard } from '@/components/SystemStatusCard'

/** /status — backend की हालत, हर 30 सेकंड में अपने-आप refresh। */
export function StatusPage() {
  return (
    <section className="mx-auto max-w-3xl px-4 py-16 sm:px-6">
      <h1 className="text-3xl font-bold tracking-tight text-slate-900">System status</h1>
      <p className="mt-2 text-slate-600">
        Real-time health of the WebWhatsApp API, database, Redis and cache.
      </p>
      <div className="mt-8">
        <SystemStatusCard autoRefresh />
      </div>
    </section>
  )
}
