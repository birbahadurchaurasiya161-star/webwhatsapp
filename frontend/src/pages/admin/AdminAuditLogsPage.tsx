import { Fragment, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, PageHeader, Pagination } from '@/components/admin/ui'
import { SearchIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { buttonClass, selectClass } from '@/lib/adminStyles'
import { formatDateTime, humanizeEvent, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'

/**
 * /admin/audit-logs — पूरे platform का activity log (सिर्फ़ पढ़ना)।
 * Filters: event, business (?tenant=ulid), user search, date range। Secrets server पर ही छिप जाते हैं।
 */
export function AdminAuditLogsPage() {
  const [params, setParams] = useSearchParams()
  const filters = {
    event: params.get('event') ?? '',
    tenant: params.get('tenant') ?? '',
    user: params.get('user') ?? '',
    from: params.get('from') ?? '',
    to: params.get('to') ?? '',
    page: Number(params.get('page') ?? 1),
  }
  const [userInput, setUserInput] = useState(filters.user)
  const [expanded, setExpanded] = useState<number | null>(null)

  const { data, error, loading, reload } = useApiData(() => adminService.auditLogs(filters), params.toString())

  useEffect(() => {
    if (userInput === filters.user) return
    const t = setTimeout(() => update({ user: userInput }), 350)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [userInput])

  function update(next: Record<string, string>) {
    const merged = new URLSearchParams(params)
    Object.entries(next).forEach(([k, v]) => (v ? merged.set(k, v) : merged.delete(k)))
    if (!('page' in next)) merged.delete('page')
    setParams(merged, { replace: true })
  }

  const info = data ? pageInfo(data) : null
  const hasFilters = ['event', 'tenant', 'user', 'from', 'to'].some((k) => params.get(k))

  return (
    <div className="space-y-6">
      <PageHeader title="Audit logs" description="Who did what, and when — across every business. Logs cannot be edited or deleted." />

      <Card>
        <div className="grid gap-3 border-b border-slate-100 p-4 sm:grid-cols-2 lg:grid-cols-5">
          <label className="relative lg:col-span-2">
            <span className="sr-only">Search by user</span>
            <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
            <input
              type="search"
              value={userInput}
              onChange={(e) => setUserInput(e.target.value)}
              placeholder="User name or email…"
              className={`${inputClass(false)} pl-9`}
            />
          </label>
          <select value={filters.event} onChange={(e) => update({ event: e.target.value })} className={selectClass} aria-label="Event">
            <option value="">All events</option>
            {data?.events.map((ev) => (
              <option key={ev} value={ev}>
                {ev}
              </option>
            ))}
          </select>
          <input
            type="date"
            value={filters.from}
            max={filters.to || undefined}
            onChange={(e) => update({ from: e.target.value })}
            className={selectClass}
            aria-label="From date"
          />
          <input
            type="date"
            value={filters.to}
            min={filters.from || undefined}
            onChange={(e) => update({ to: e.target.value })}
            className={selectClass}
            aria-label="To date"
          />
        </div>
        {hasFilters && (
          <div className="flex items-center justify-between gap-3 border-b border-slate-100 bg-slate-50 px-4 py-2 text-sm text-slate-600">
            <span>{filters.tenant ? 'Filtered to one business' : 'Filters applied'}</span>
            <button
              type="button"
              onClick={() => {
                setUserInput('')
                setParams(new URLSearchParams(), { replace: true })
              }}
              className={buttonClass('secondary')}
            >
              Clear filters
            </button>
          </div>
        )}

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock />
        ) : data && data.data.length === 0 ? (
          <EmptyBlock title="No activity found" description={hasFilters ? 'Try different filters.' : undefined} />
        ) : (
          data && (
            <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`}>
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <th className="px-5 py-3">When</th>
                    <th className="px-5 py-3">Event</th>
                    <th className="px-5 py-3">User</th>
                    <th className="hidden px-5 py-3 md:table-cell">Business</th>
                    <th className="hidden px-5 py-3 lg:table-cell">IP address</th>
                    <th className="px-5 py-3 text-right">Details</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {data.data.map((log) => {
                    const hasDetails = Boolean(log.old_values || log.new_values || log.subject || log.user_agent)
                    return (
                      <Fragment key={log.id}>
                        <tr className="hover:bg-slate-50">
                          <td className="px-5 py-3 whitespace-nowrap text-slate-500">{formatDateTime(log.created_at)}</td>
                          <td className="px-5 py-3">
                            <p className="font-medium text-slate-900">{humanizeEvent(log.event)}</p>
                            <p className="font-mono text-xs text-slate-400">{log.event}</p>
                          </td>
                          <td className="px-5 py-3">
                            {log.user ? (
                              <>
                                <p className="text-slate-900">{log.user.name}</p>
                                <p className="text-xs text-slate-500">{log.user.email}</p>
                              </>
                            ) : (
                              <span className="text-slate-400">System / guest</span>
                            )}
                          </td>
                          <td className="hidden px-5 py-3 md:table-cell">
                            {log.business ? (
                              <Link to={`/admin/businesses/${log.business.id}`} className="text-slate-700 hover:text-brand-700">
                                {log.business.name}
                              </Link>
                            ) : (
                              <span className="text-xs text-slate-400">Platform</span>
                            )}
                          </td>
                          <td className="hidden px-5 py-3 font-mono text-xs text-slate-500 lg:table-cell">{log.ip_address ?? '—'}</td>
                          <td className="px-5 py-3 text-right">
                            {hasDetails && (
                              <button
                                type="button"
                                onClick={() => setExpanded(expanded === log.id ? null : log.id)}
                                aria-expanded={expanded === log.id}
                                className="text-sm font-medium text-brand-700 hover:text-brand-800"
                              >
                                {expanded === log.id ? 'Hide' : 'View'}
                              </button>
                            )}
                          </td>
                        </tr>
                        {expanded === log.id && (
                          <tr className="bg-slate-50">
                            <td colSpan={6} className="px-5 py-4">
                              <div className="grid gap-4 text-xs md:grid-cols-2">
                                <ValuesBlock title="Before" values={log.old_values} />
                                <ValuesBlock title="After" values={log.new_values} />
                              </div>
                              <p className="mt-3 text-xs text-slate-500">
                                {log.subject && <>Record: {log.subject} · </>}
                                {log.user_agent && <>Browser: {log.user_agent}</>}
                              </p>
                            </td>
                          </tr>
                        )}
                      </Fragment>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )
        )}
        {info && <Pagination {...info} onPage={(p) => update({ page: String(p) })} />}
      </Card>
    </div>
  )
}

function ValuesBlock({ title, values }: { title: string; values: Record<string, unknown> | null }) {
  return (
    <div>
      <p className="mb-1 font-medium text-slate-600">{title}</p>
      <pre className="overflow-x-auto rounded-lg bg-white p-3 text-slate-700 ring-1 ring-slate-200">
        {values ? JSON.stringify(values, null, 2) : '—'}
      </pre>
    </div>
  )
}
