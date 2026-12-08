import { CheckIcon, CloseIcon, RefreshIcon } from '@/components/icons'
import { useHealth } from '@/hooks/useHealth'
import { config } from '@/lib/config'

type Tone = 'ok' | 'warn' | 'down' | 'loading'

const toneStyles: Record<Tone, { dot: string; badge: string; label: string }> = {
  ok: { dot: 'bg-brand-500', badge: 'bg-brand-50 text-brand-700 ring-brand-600/20', label: 'All systems operational' },
  warn: { dot: 'bg-amber-500', badge: 'bg-amber-50 text-amber-700 ring-amber-600/20', label: 'Degraded performance' },
  down: { dot: 'bg-rose-500', badge: 'bg-rose-50 text-rose-700 ring-rose-600/20', label: 'API unreachable' },
  loading: { dot: 'bg-slate-400', badge: 'bg-slate-100 text-slate-600 ring-slate-500/20', label: 'Checking…' },
}

const checkLabels: Record<string, string> = {
  database: 'Database (MySQL)',
  redis: 'Redis',
  cache: 'Cache',
}

interface Props {
  /** true = हर 30 सेकंड में अपने-आप refresh */
  autoRefresh?: boolean
}

/** Laravel /api/v1/health को call करके backend की हालत दिखाने वाला card। */
export function SystemStatusCard({ autoRefresh = false }: Props) {
  const { status, data, error, latencyMs, checkedAt, refresh } = useHealth({
    refreshInterval: autoRefresh ? 30_000 : 0,
  })

  const tone: Tone =
    status === 'error' ? 'down' : !data ? 'loading' : data.status === 'ok' ? 'ok' : 'warn'
  const styles = toneStyles[tone]
  const isLoading = status === 'loading'

  return (
    <section
      className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
      aria-live="polite"
      data-testid="system-status"
      data-status={tone}
    >
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h2 className="text-base font-semibold text-slate-900">Backend connection</h2>
          <p className="mt-1 font-mono text-xs text-slate-500">{config.apiUrl}/health</p>
        </div>

        <div className="flex items-center gap-2">
          <span className={`inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset ${styles.badge}`}>
            <span className={`size-2 rounded-full ${styles.dot} ${tone === 'ok' ? 'animate-pulse' : ''}`} />
            {styles.label}
          </span>
          <button
            type="button"
            onClick={() => void refresh()}
            disabled={isLoading}
            className="grid size-8 place-items-center rounded-lg text-slate-500 ring-1 ring-slate-200 transition hover:bg-slate-50 hover:text-slate-700 disabled:opacity-50"
            aria-label="Check again"
            title="Check again"
          >
            <RefreshIcon className={`size-4 ${isLoading ? 'animate-spin' : ''}`} />
          </button>
        </div>
      </div>

      {/* Checks की list */}
      {data && (
        <ul className="mt-5 divide-y divide-slate-100 rounded-xl border border-slate-100">
          {Object.entries(data.checks).map(([name, check]) => (
            <li key={name} className="flex items-center justify-between gap-4 px-4 py-3 text-sm">
              <span className="flex items-center gap-2.5 font-medium text-slate-700">
                {check.status === 'ok' ? (
                  <CheckIcon className="size-4 text-brand-600" />
                ) : (
                  <CloseIcon className="size-4 text-rose-600" />
                )}
                {checkLabels[name] ?? name}
              </span>
              <span className="text-right text-xs text-slate-500">
                {check.status === 'ok' ? `${check.time_ms} ms` : (check.error ?? 'Failed')}
              </span>
            </li>
          ))}
        </ul>
      )}

      {/* Backend तक पहुँच ही नहीं हुई */}
      {status === 'error' && (
        <div className="mt-5 rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
          <p className="font-medium">{error}</p>
          <p className="mt-1 text-rose-700">
            Start it with <code className="rounded bg-rose-100 px-1.5 py-0.5 font-mono text-xs">php artisan serve</code> inside the{' '}
            <code className="rounded bg-rose-100 px-1.5 py-0.5 font-mono text-xs">backend</code> folder, then check again.
          </p>
        </div>
      )}

      {/* पहली बार loading */}
      {!data && status === 'loading' && (
        <div className="mt-5 space-y-2" aria-hidden="true">
          {[0, 1, 2].map((i) => (
            <div key={i} className="h-11 animate-pulse rounded-lg bg-slate-100" />
          ))}
        </div>
      )}

      {checkedAt && (
        <p className="mt-4 text-xs text-slate-400">
          Last checked {checkedAt.toLocaleTimeString()}
          {latencyMs !== null && ` · round trip ${latencyMs} ms`}
          {autoRefresh && ' · auto-refreshes every 30s'}
        </p>
      )}
    </section>
  )
}
