import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, PageHeader, Pagination, StatusBadge } from '@/components/admin/ui'
import { SearchIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { selectClass } from '@/lib/adminStyles'
import { formatDate, formatNumber, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'

const STATUSES = ['trialing', 'active', 'suspended', 'canceled']

/**
 * /admin/businesses — customer (business) list: search, status/plan filter, pagination।
 * Filters URL में रहते हैं (?search=&status=&plan=&page=) ताकि refresh/back पर वही दिखे।
 */
export function AdminTenantsPage() {
  const [params, setParams] = useSearchParams()
  const search = params.get('search') ?? ''
  const status = params.get('status') ?? ''
  const plan = params.get('plan') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [searchInput, setSearchInput] = useState(search)

  const { data, error, loading, reload } = useApiData(
    () => adminService.tenants({ search, status, plan, page }),
    params.toString(),
  )
  const plans = useApiData(() => adminService.plans(), 'plans')

  // Search: रुककर टाइप करने के 350ms बाद
  useEffect(() => {
    if (searchInput === search) return
    const t = setTimeout(() => update({ search: searchInput }), 350)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchInput])

  function update(next: Record<string, string>) {
    const merged = new URLSearchParams(params)
    Object.entries(next).forEach(([k, v]) => (v ? merged.set(k, v) : merged.delete(k)))
    if (!('page' in next)) merged.delete('page')
    setParams(merged, { replace: true })
  }

  const info = data ? pageInfo(data) : null

  return (
    <div className="space-y-6">
      <PageHeader title="Businesses" description="Every business (tenant) on the platform, with plan, status and usage." />

      <Card>
        <div className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row">
          <label className="relative flex-1">
            <span className="sr-only">Search businesses</span>
            <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
            <input
              type="search"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Search by business, email or member email…"
              className={`${inputClass(false)} pl-9`}
            />
          </label>
          <select value={status} onChange={(e) => update({ status: e.target.value })} className={selectClass} aria-label="Status">
            <option value="">All statuses</option>
            {STATUSES.map((s) => (
              <option key={s} value={s}>
                {s.charAt(0).toUpperCase() + s.slice(1)}
              </option>
            ))}
          </select>
          <select value={plan} onChange={(e) => update({ plan: e.target.value })} className={selectClass} aria-label="Plan">
            <option value="">All plans</option>
            {plans.data?.data.map((p) => (
              <option key={p.slug} value={p.slug}>
                {p.name}
              </option>
            ))}
          </select>
        </div>

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock />
        ) : data && data.data.length === 0 ? (
          <EmptyBlock title="No businesses found" description="Try a different search or filter." />
        ) : (
          data && (
            <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`}>
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <th className="px-5 py-3">Business</th>
                    <th className="px-5 py-3">Plan</th>
                    <th className="px-5 py-3">Status</th>
                    <th className="hidden px-5 py-3 text-right md:table-cell">Users</th>
                    <th className="hidden px-5 py-3 text-right md:table-cell">Contacts</th>
                    <th className="hidden px-5 py-3 text-right lg:table-cell">Leads</th>
                    <th className="hidden px-5 py-3 text-right lg:table-cell">WhatsApp</th>
                    <th className="hidden px-5 py-3 xl:table-cell">Joined</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {data.data.map((t) => (
                    <tr key={t.id} className="hover:bg-slate-50">
                      <td className="px-5 py-3">
                        <Link to={`/admin/businesses/${t.id}`} className="font-medium text-slate-900 hover:text-brand-700">
                          {t.name}
                        </Link>
                        <p className="text-xs text-slate-500">{t.owner?.email ?? t.email ?? '—'}</p>
                      </td>
                      <td className="px-5 py-3">
                        {t.subscription ? (
                          <>
                            <p className="text-slate-900">{t.subscription.plan}</p>
                            <p className="text-xs text-slate-500 capitalize">{t.subscription.status.replace('_', ' ')}</p>
                          </>
                        ) : (
                          <span className="text-slate-400">No plan</span>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        <StatusBadge status={t.status} />
                      </td>
                      <td className="hidden px-5 py-3 text-right tabular-nums md:table-cell">{formatNumber(t.counts.users)}</td>
                      <td className="hidden px-5 py-3 text-right tabular-nums md:table-cell">{formatNumber(t.counts.contacts)}</td>
                      <td className="hidden px-5 py-3 text-right tabular-nums lg:table-cell">{formatNumber(t.counts.leads)}</td>
                      <td className="hidden px-5 py-3 text-right tabular-nums lg:table-cell">
                        {formatNumber(t.counts.whatsapp_accounts)}
                      </td>
                      <td className="hidden px-5 py-3 text-slate-500 xl:table-cell">{formatDate(t.created_at)}</td>
                    </tr>
                  ))}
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
