import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { DeleteLeadModal } from '@/components/leads/DeleteLeadModal'
import { LeadFormModal } from '@/components/leads/LeadFormModal'
import { AlertIcon, ChartIcon, ClockIcon, CloseIcon, DownloadIcon, PencilIcon, PlusIcon, SearchIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, Notice, PageHeader, Pagination, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useLeadLookups } from '@/hooks/useLeadLookups'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime, formatMoney, formatNumber, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { LEAD_FIELD_LABELS, LEAD_STATUSES } from '@/lib/leads'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { leadService } from '@/services/leadService'
import type { Lead, LeadFilters } from '@/types/lead'

const FILTER_KEYS = ['search', 'status', 'assigned_to', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'follow_up', 'created_from', 'created_to', 'sort', 'direction', 'per_page'] as const

const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign'] as const

type Dialog = { type: 'form'; lead: Lead | null } | { type: 'delete'; lead: Lead } | null

/**
 * /leads — status tabs (counts), follow-up banner, search, filters, sort, pagination, add/edit/delete, CSV export।
 * Filters URL में — refresh / back पर वही list।
 */
export function LeadsPage() {
  const [params, setParams] = useSearchParams()
  const filters = Object.fromEntries(FILTER_KEYS.map((k) => [k, params.get(k) ?? ''])) as Record<(typeof FILTER_KEYS)[number], string>
  const page = Number(params.get('page') ?? 1)
  const [searchInput, setSearchInput] = useState(filters.search)
  const [dialog, setDialog] = useState<Dialog>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [exporting, setExporting] = useState(false)
  const [showFilters, setShowFilters] = useState(Boolean(filters.assigned_to || filters.source || filters.follow_up || filters.created_from || filters.created_to))

  const { data, error, loading, reload } = useApiData(() => leadService.list({ ...(filters as LeadFilters), page }), params.toString())
  const { sources, members } = useLeadLookups()
  const meta = data?.meta
  const abilities = meta?.abilities

  useEffect(() => {
    if (searchInput === filters.search) return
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

  function sortBy(column: string) {
    const current = filters.sort || 'created_at'
    const defaultDir = column === 'name' || column === 'follow_up_at' ? 'asc' : 'desc'
    const dir = current === column ? ((filters.direction || defaultDir) === 'asc' ? 'desc' : 'asc') : defaultDir
    update({ sort: column, direction: dir })
  }

  async function exportCsv() {
    setExporting(true)
    setNotice(null)
    try {
      await leadService.exportCsv(filters as LeadFilters)
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setExporting(false)
    }
  }

  const info = data ? pageInfo(data) : null
  const totalAll = meta ? Object.values(meta.status_counts).reduce((a, b) => a + b, 0) : 0
  const hasFilters = ['search', 'assigned_to', 'source', 'follow_up', 'created_from', 'created_to', ...UTM_KEYS].some((k) => params.get(k))
  const utmChips = UTM_KEYS.filter((k) => filters[k])

  return (
    <div className="space-y-6">
      <PageHeader
        title="Leads"
        description="Track every enquiry from first contact to customer."
        actions={
          <>
            {(abilities?.view_reports || abilities?.manage_sources) && (
              <Link to="/leads/sources" className={buttonClass('secondary')}>
                <ChartIcon className="size-4" /> Sources
              </Link>
            )}
            {abilities?.export && (
              <button type="button" onClick={() => void exportCsv()} disabled={exporting} className={buttonClass('secondary')}>
                {exporting ? <SpinnerIcon className="size-4 animate-spin" /> : <DownloadIcon className="size-4" />} Export
              </button>
            )}
            {abilities?.create && (
              <button type="button" onClick={() => setDialog({ type: 'form', lead: null })} className={buttonClass('primary')}>
                <PlusIcon className="size-4" /> Add lead
              </button>
            )}
          </>
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {meta && (meta.follow_ups.overdue > 0 || meta.follow_ups.today > 0) && (
        <div className="flex flex-col gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 sm:flex-row sm:items-center sm:justify-between">
          <p className="flex items-center gap-2">
            <AlertIcon className="size-4 shrink-0" />
            Your follow-ups: <strong>{meta.follow_ups.overdue} overdue</strong> · <strong>{meta.follow_ups.today} due today</strong>
          </p>
          <div className="flex gap-3 font-medium">
            {meta.follow_ups.overdue > 0 && (
              <button type="button" onClick={() => update({ assigned_to: 'me', follow_up: 'overdue', status: '' })} className="underline-offset-2 hover:underline">
                Show overdue
              </button>
            )}
            {meta.follow_ups.today > 0 && (
              <button type="button" onClick={() => update({ assigned_to: 'me', follow_up: 'today', status: '' })} className="underline-offset-2 hover:underline">
                Show today
              </button>
            )}
          </div>
        </div>
      )}

      <Card>
        {/* Status tabs */}
        <div className="flex gap-1 overflow-x-auto border-b border-slate-100 px-3 pt-3 [scrollbar-width:none]" role="tablist" aria-label="Lead status">
          <StatusTab label="All" count={meta ? totalAll : undefined} active={!filters.status} onClick={() => update({ status: '' })} />
          {LEAD_STATUSES.map((s) => (
            <StatusTab
              key={s.value}
              label={s.label}
              count={meta?.status_counts[s.value]}
              active={filters.status === s.value}
              onClick={() => update({ status: s.value })}
            />
          ))}
        </div>

        <div className="space-y-3 border-b border-slate-100 p-4">
          <div className="flex flex-col gap-3 sm:flex-row">
            <label className="relative flex-1">
              <span className="sr-only">Search leads</span>
              <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
              <input
                type="search"
                value={searchInput}
                onChange={(e) => setSearchInput(e.target.value)}
                placeholder="Search by name, mobile, email, company or requirement…"
                className={`${inputClass(false)} pl-9`}
              />
            </label>
            <div className="flex gap-2">
              <button type="button" onClick={() => setShowFilters((s) => !s)} className={buttonClass('secondary')} aria-expanded={showFilters}>
                Filters
              </button>
              {hasFilters && (
                <button
                  type="button"
                  onClick={() => {
                    setSearchInput('')
                    setParams(filters.status ? new URLSearchParams({ status: filters.status }) : new URLSearchParams(), { replace: true })
                  }}
                  className="px-2 text-sm font-medium text-brand-700 hover:text-brand-800"
                >
                  Clear
                </button>
              )}
            </div>
          </div>

          {utmChips.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {utmChips.map((k) => (
                <span key={k} className="inline-flex items-center gap-1 rounded-full bg-brand-50 py-1 pr-1 pl-3 text-xs font-medium text-brand-800">
                  {LEAD_FIELD_LABELS[k]}: {filters[k]}
                  <button type="button" onClick={() => update({ [k]: '' })} className="rounded-full p-0.5 hover:bg-brand-100" aria-label={`Remove ${LEAD_FIELD_LABELS[k]} filter`}>
                    <CloseIcon className="size-3.5" />
                  </button>
                </span>
              ))}
            </div>
          )}

          {showFilters && (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
              <select value={filters.assigned_to} onChange={(e) => update({ assigned_to: e.target.value })} className={selectClass} aria-label="Assigned to">
                <option value="">Anyone</option>
                <option value="me">Assigned to me</option>
                <option value="unassigned">Unassigned</option>
                {members.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.name}
                  </option>
                ))}
              </select>
              <select value={filters.source} onChange={(e) => update({ source: e.target.value })} className={selectClass} aria-label="Source">
                <option value="">Any source</option>
                <option value="none">No source</option>
                {sources.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
              <select value={filters.follow_up} onChange={(e) => update({ follow_up: e.target.value })} className={selectClass} aria-label="Follow-up">
                <option value="">Any follow-up</option>
                <option value="overdue">Overdue</option>
                <option value="today">Due today</option>
                <option value="upcoming">Upcoming</option>
                <option value="none">No follow-up</option>
              </select>
              <label className="flex items-center gap-2 text-xs text-slate-500">
                From
                <input type="date" value={filters.created_from} max={filters.created_to || undefined} onChange={(e) => update({ created_from: e.target.value })} className={`${selectClass} min-w-0 flex-1`} />
              </label>
              <label className="flex items-center gap-2 text-xs text-slate-500">
                To
                <input type="date" value={filters.created_to} min={filters.created_from || undefined} onChange={(e) => update({ created_to: e.target.value })} className={`${selectClass} min-w-0 flex-1`} />
              </label>
            </div>
          )}
        </div>

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock label="Loading leads…" />
        ) : data && data.data.length === 0 ? (
          hasFilters || filters.status ? (
            <EmptyBlock title="No leads match your filters" description="Try another status, search or filter." />
          ) : (
            <div className="px-6 py-14 text-center">
              <p className="text-sm font-medium text-slate-900">No leads yet</p>
              <p className="mt-1 text-sm text-slate-500">Add your first enquiry and set a follow-up so nothing slips through.</p>
              {abilities?.create && (
                <button type="button" onClick={() => setDialog({ type: 'form', lead: null })} className={`${buttonClass('primary')} mt-4`}>
                  <PlusIcon className="size-4" /> Add lead
                </button>
              )}
            </div>
          )
        ) : (
          data && (
            <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`}>
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <SortHeader label="Lead" column="name" filters={filters} onSort={sortBy} />
                    <th className="px-3 py-3 sm:px-5">Status</th>
                    <th className="hidden px-3 py-3 sm:px-5 lg:table-cell">Assigned to</th>
                    <SortHeader label="Follow-up" column="follow_up_at" filters={filters} onSort={sortBy} className="hidden md:table-cell" />
                    <SortHeader label="Value" column="value" filters={filters} onSort={sortBy} className="hidden text-right xl:table-cell" />
                    <SortHeader label="Created" column="created_at" filters={filters} onSort={sortBy} className="hidden xl:table-cell" />
                    <th className="px-3 py-3 sm:px-5">
                      <span className="sr-only">Actions</span>
                    </th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {data.data.map((l) => (
                    <tr key={l.id} className="hover:bg-slate-50">
                      <td className="max-w-36 px-3 py-3 sm:max-w-64 sm:px-5">
                        <Link to={`/leads/${l.id}`} className="block truncate font-medium text-slate-900 hover:text-brand-700">
                          {l.name || 'Unnamed lead'}
                        </Link>
                        <p className="truncate text-xs text-slate-500">
                          {l.phone}
                          {l.company ? ` · ${l.company}` : ''}
                        </p>
                      </td>
                      <td className="px-3 py-3 sm:px-5">
                        <StatusBadge status={l.status} />
                      </td>
                      <td className="hidden max-w-40 truncate px-3 py-3 text-slate-700 sm:px-5 lg:table-cell">{l.assigned_user?.name ?? <span className="text-slate-400">Unassigned</span>}</td>
                      <td className="hidden px-3 py-3 whitespace-nowrap sm:px-5 md:table-cell">
                        {l.follow_up_at ? (
                          <span className={`inline-flex items-center gap-1 ${l.is_overdue ? 'font-medium text-rose-600' : 'text-slate-700'}`}>
                            <ClockIcon className="size-3.5" />
                            {formatDateTime(l.follow_up_at)}
                          </span>
                        ) : (
                          <span className="text-slate-400">—</span>
                        )}
                      </td>
                      <td className="hidden px-3 py-3 text-right text-slate-700 tabular-nums sm:px-5 xl:table-cell">{l.value ? formatMoney(Number(l.value), l.currency ?? 'INR') : '—'}</td>
                      <td className="hidden px-3 py-3 whitespace-nowrap text-slate-500 sm:px-5 xl:table-cell">{formatDate(l.created_at)}</td>
                      <td className="px-3 py-3 sm:px-5">
                        <div className="flex justify-end gap-1">
                          {abilities?.update && (
                            <button type="button" onClick={() => setDialog({ type: 'form', lead: l })} className="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label={`Edit ${l.name}`}>
                              <PencilIcon className="size-4" />
                            </button>
                          )}
                          {abilities?.delete && (
                            <button type="button" onClick={() => setDialog({ type: 'delete', lead: l })} className="rounded-md p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label={`Delete ${l.name}`}>
                              <TrashIcon className="size-4" />
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )
        )}

        {info && info.total > 0 && (
          <div className="flex flex-col border-t border-slate-100 sm:flex-row sm:items-center">
            <div className="flex-1 [&>div]:border-t-0">
              <Pagination {...info} onPage={(p) => update({ page: String(p) })} />
            </div>
            <label className="flex items-center gap-2 px-5 pb-3 text-sm text-slate-500 sm:pb-0">
              Per page
              <select value={filters.per_page || '25'} onChange={(e) => update({ per_page: e.target.value })} className={selectClass}>
                {['10', '25', '50', '100'].map((n) => (
                  <option key={n} value={n}>
                    {n}
                  </option>
                ))}
              </select>
            </label>
          </div>
        )}
      </Card>

      {dialog?.type === 'form' && (
        <LeadFormModal
          key={dialog.lead?.id ?? 'new'}
          lead={dialog.lead}
          sources={sources}
          members={members}
          canAssign={Boolean(abilities?.assign)}
          onClose={() => setDialog(null)}
          onSaved={(saved, created) => {
            setDialog(null)
            setNotice({ tone: 'success', text: created ? `${saved.name} was added.` : 'Lead updated.' })
            reload()
          }}
        />
      )}
      {dialog?.type === 'delete' && (
        <DeleteLeadModal
          lead={dialog.lead}
          onClose={() => setDialog(null)}
          onDeleted={() => {
            setDialog(null)
            setNotice({ tone: 'success', text: 'Lead deleted.' })
            reload()
          }}
        />
      )}
    </div>
  )
}

function StatusTab({ label, count, active, onClick }: { label: string; count?: number; active: boolean; onClick: () => void }) {
  return (
    <button
      type="button"
      role="tab"
      aria-selected={active}
      onClick={onClick}
      className={`-mb-px flex shrink-0 items-center gap-1.5 border-b-2 px-3 pb-2.5 text-sm font-medium transition ${
        active ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800'
      }`}
    >
      {label}
      {count !== undefined && (
        <span className={`rounded-full px-1.5 py-0.5 text-xs tabular-nums ${active ? 'bg-brand-50 text-brand-700' : 'bg-slate-100 text-slate-600'}`}>
          {formatNumber(count)}
        </span>
      )}
    </button>
  )
}

function SortHeader({
  label,
  column,
  filters,
  onSort,
  className = '',
}: {
  label: string
  column: string
  filters: { sort: string; direction: string }
  onSort: (column: string) => void
  className?: string
}) {
  const active = (filters.sort || 'created_at') === column
  const dir = filters.direction || (column === 'name' || column === 'follow_up_at' ? 'asc' : 'desc')
  return (
    <th className={`px-3 py-3 sm:px-5 ${className}`} aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
      <button type="button" onClick={() => onSort(column)} className="inline-flex items-center gap-1 uppercase hover:text-slate-800">
        {label}
        <span className={active ? 'text-slate-700' : 'text-slate-300'} aria-hidden="true">
          {active && dir === 'asc' ? '↑' : '↓'}
        </span>
      </button>
    </th>
  )
}
