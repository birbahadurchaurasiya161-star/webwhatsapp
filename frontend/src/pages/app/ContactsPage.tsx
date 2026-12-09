import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { ContactFormModal } from '@/components/contacts/ContactFormModal'
import { DeleteContactModal } from '@/components/contacts/DeleteContactModal'
import { ImportContactsModal } from '@/components/contacts/ImportContactsModal'
import { DownloadIcon, PencilIcon, PlusIcon, SearchIcon, SpinnerIcon, TrashIcon, UploadIcon } from '@/components/icons'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, Notice, PageHeader, Pagination, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { getErrorMessage } from '@/lib/api'
import { SOURCE_LABELS, sourceLabel } from '@/lib/contacts'
import { formatDate, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { contactService } from '@/services/contactService'
import type { Contact, ContactFilters } from '@/types/contact'

const FILTER_KEYS = ['search', 'opt_in_status', 'source', 'has_email', 'owner', 'created_from', 'created_to', 'sort', 'direction', 'per_page'] as const

type Dialog = { type: 'form'; contact: Contact | null } | { type: 'delete'; contact: Contact } | { type: 'import' } | null

/**
 * /contacts — search, filters, sort, pagination, add/edit/delete, CSV import/export।
 * Filters URL में (?search=&source=&page=) — refresh / back पर वही list।
 */
export function ContactsPage() {
  const [params, setParams] = useSearchParams()
  const filters: ContactFilters = Object.fromEntries(FILTER_KEYS.map((k) => [k, params.get(k) ?? ''])) as ContactFilters
  const page = Number(params.get('page') ?? 1)
  const [searchInput, setSearchInput] = useState(filters.search ?? '')
  const [dialog, setDialog] = useState<Dialog>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [exporting, setExporting] = useState(false)
  const [showFilters, setShowFilters] = useState(
    Boolean(filters.opt_in_status || filters.source || filters.has_email || filters.owner || filters.created_from || filters.created_to),
  )

  const { data, error, loading, reload } = useApiData(() => contactService.list({ ...filters, page }), params.toString())
  const abilities = data?.meta.abilities
  const members = useWorkspaceMembers()

  // Search: टाइप रुकने के 350ms बाद
  useEffect(() => {
    if (searchInput === (filters.search ?? '')) return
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
    const defaultDir = column === 'name' || column === 'company' ? 'asc' : 'desc'
    const dir = current === column ? ((filters.direction || defaultDir) === 'asc' ? 'desc' : 'asc') : defaultDir
    update({ sort: column, direction: dir })
  }

  function clearFilters() {
    setSearchInput('')
    setParams(new URLSearchParams(), { replace: true })
  }

  async function exportCsv() {
    setExporting(true)
    setNotice(null)
    try {
      await contactService.exportCsv(filters)
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setExporting(false)
    }
  }

  const info = data ? pageInfo(data) : null
  const hasFilters = FILTER_KEYS.some((k) => k !== 'sort' && k !== 'direction' && k !== 'per_page' && params.get(k))

  return (
    <div className="space-y-6">
      <PageHeader
        title="Contacts"
        description={
          abilities && !abilities.view_all
            ? 'Showing the contacts you own. Ask an admin for “View all contacts” to see everyone.'
            : 'Everyone your business talks to on WhatsApp — search, organise, import and export.'
        }
        actions={
          <>
            <Link to="/contacts/lists" className={buttonClass('secondary')}>
              Lists
            </Link>
            {abilities?.import && (
              <button type="button" onClick={() => setDialog({ type: 'import' })} className={buttonClass('secondary')}>
                <UploadIcon className="size-4" /> Import
              </button>
            )}
            {abilities?.export && (
              <button type="button" onClick={() => void exportCsv()} disabled={exporting} className={buttonClass('secondary')}>
                {exporting ? <SpinnerIcon className="size-4 animate-spin" /> : <DownloadIcon className="size-4" />} Export
              </button>
            )}
            {abilities?.create && (
              <button type="button" onClick={() => setDialog({ type: 'form', contact: null })} className={buttonClass('primary')}>
                <PlusIcon className="size-4" /> Add contact
              </button>
            )}
          </>
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <Card>
        <div className="space-y-3 border-b border-slate-100 p-4">
          <div className="flex flex-col gap-3 sm:flex-row">
            <label className="relative flex-1">
              <span className="sr-only">Search contacts</span>
              <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
              <input
                type="search"
                value={searchInput}
                onChange={(e) => setSearchInput(e.target.value)}
                placeholder="Search by name, mobile, email or company…"
                className={`${inputClass(false)} pl-9`}
              />
            </label>
            <div className="flex gap-2">
              <button
                type="button"
                onClick={() => setShowFilters((s) => !s)}
                className={buttonClass('secondary')}
                aria-expanded={showFilters}
              >
                Filters
              </button>
              {hasFilters && (
                <button type="button" onClick={clearFilters} className="px-2 text-sm font-medium text-brand-700 hover:text-brand-800">
                  Clear
                </button>
              )}
            </div>
          </div>

          {showFilters && (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
              <select value={filters.opt_in_status} onChange={(e) => update({ opt_in_status: e.target.value })} className={selectClass} aria-label="Opt-in status">
                <option value="">Any opt-in status</option>
                <option value="opted_in">Opted in</option>
                <option value="opted_out">Opted out</option>
                <option value="unknown">Unknown</option>
              </select>
              <select value={filters.source} onChange={(e) => update({ source: e.target.value })} className={selectClass} aria-label="Source">
                <option value="">Any source</option>
                {Object.entries(SOURCE_LABELS).map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
              <select value={filters.has_email} onChange={(e) => update({ has_email: e.target.value })} className={selectClass} aria-label="Email">
                <option value="">With or without email</option>
                <option value="1">Has email</option>
                <option value="0">No email</option>
              </select>
              {abilities?.view_all && (
                <select value={filters.owner} onChange={(e) => update({ owner: e.target.value })} className={selectClass} aria-label="Owner">
                  <option value="">Any owner</option>
                  <option value="me">Owned by me</option>
                  <option value="none">No owner</option>
                  {members.map((m) => (
                    <option key={m.id} value={m.id}>
                      {m.name}
                    </option>
                  ))}
                </select>
              )}
              <label className="flex items-center gap-2 text-xs text-slate-500">
                From
                <input
                  type="date"
                  value={filters.created_from}
                  max={filters.created_to || undefined}
                  onChange={(e) => update({ created_from: e.target.value })}
                  className={`${selectClass} min-w-0 flex-1`}
                />
              </label>
              <label className="flex items-center gap-2 text-xs text-slate-500">
                To
                <input
                  type="date"
                  value={filters.created_to}
                  min={filters.created_from || undefined}
                  onChange={(e) => update({ created_to: e.target.value })}
                  className={`${selectClass} min-w-0 flex-1`}
                />
              </label>
            </div>
          )}
        </div>

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock label="Loading contacts…" />
        ) : data && data.data.length === 0 ? (
          hasFilters ? (
            <EmptyBlock title="No contacts match your filters" description="Try a different search or clear the filters." />
          ) : (
            <div className="px-6 py-14 text-center">
              <p className="text-sm font-medium text-slate-900">No contacts yet</p>
              <p className="mt-1 text-sm text-slate-500">Add your first contact or import a CSV file from your phone or CRM.</p>
              <div className="mt-4 flex justify-center gap-2">
                {abilities?.import && (
                  <button type="button" onClick={() => setDialog({ type: 'import' })} className={buttonClass('secondary')}>
                    <UploadIcon className="size-4" /> Import CSV
                  </button>
                )}
                {abilities?.create && (
                  <button type="button" onClick={() => setDialog({ type: 'form', contact: null })} className={buttonClass('primary')}>
                    <PlusIcon className="size-4" /> Add contact
                  </button>
                )}
              </div>
            </div>
          )
        ) : (
          data && (
            <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`}>
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <SortHeader label="Name" column="name" filters={filters} onSort={sortBy} />
                    <th className="px-3 py-3 sm:px-5">Mobile</th>
                    <th className="hidden px-3 py-3 sm:px-5 lg:table-cell">Email</th>
                    <SortHeader label="Company" column="company" filters={filters} onSort={sortBy} className="hidden xl:table-cell" />
                    <th className="hidden px-3 py-3 sm:px-5 2xl:table-cell">Opt-in</th>
                    <SortHeader label="Added" column="created_at" filters={filters} onSort={sortBy} className="hidden sm:table-cell" />
                    <th className="px-3 py-3 sm:px-5">
                      <span className="sr-only">Actions</span>
                    </th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {data.data.map((c) => (
                    <tr key={c.id} className="hover:bg-slate-50">
                      <td className="max-w-56 px-3 py-3 sm:px-5">
                        <Link to={`/contacts/${c.id}`} className="block truncate font-medium text-slate-900 hover:text-brand-700">
                          {c.name || 'Unnamed contact'}
                        </Link>
                        <p className="truncate text-xs text-slate-500">
                          {sourceLabel(c.source)}
                          {c.owner ? ` · ${c.owner.name}` : ''}
                        </p>
                      </td>
                      <td className="px-3 py-3 sm:px-5 whitespace-nowrap text-slate-700 tabular-nums">{c.phone}</td>
                      <td className="hidden max-w-56 truncate px-3 py-3 sm:px-5 text-slate-700 lg:table-cell">{c.email ?? '—'}</td>
                      <td className="hidden max-w-48 truncate px-3 py-3 sm:px-5 text-slate-700 xl:table-cell">{c.company ?? '—'}</td>
                      <td className="hidden px-3 py-3 sm:px-5 2xl:table-cell">
                        <StatusBadge status={c.opt_in_status} />
                      </td>
                      <td className="hidden px-3 py-3 sm:px-5 whitespace-nowrap text-slate-500 sm:table-cell">{formatDate(c.created_at)}</td>
                      <td className="px-3 py-3 sm:px-5">
                        <div className="flex justify-end gap-1">
                          {abilities?.update && (
                            <button
                              type="button"
                              onClick={() => setDialog({ type: 'form', contact: c })}
                              className="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                              aria-label={`Edit ${c.name ?? c.phone}`}
                            >
                              <PencilIcon className="size-4" />
                            </button>
                          )}
                          {abilities?.delete && (
                            <button
                              type="button"
                              onClick={() => setDialog({ type: 'delete', contact: c })}
                              className="rounded-md p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600"
                              aria-label={`Delete ${c.name ?? c.phone}`}
                            >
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
        <ContactFormModal
          key={dialog.contact?.id ?? 'new'}
          contact={dialog.contact}
          canAssign={abilities?.assign}
          onClose={() => setDialog(null)}
          onSaved={(saved, created) => {
            setDialog(null)
            setNotice({ tone: 'success', text: created ? `${saved.name ?? saved.phone} was added.` : 'Contact updated.' })
            reload()
          }}
        />
      )}
      {dialog?.type === 'delete' && (
        <DeleteContactModal
          contact={dialog.contact}
          onClose={() => setDialog(null)}
          onDeleted={() => {
            setDialog(null)
            setNotice({ tone: 'success', text: 'Contact deleted.' })
            reload()
          }}
        />
      )}
      {dialog?.type === 'import' && (
        <ImportContactsModal
          onClose={() => setDialog(null)}
          onImported={() => reload()}
        />
      )}
    </div>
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
  filters: ContactFilters
  onSort: (column: string) => void
  className?: string
}) {
  const active = (filters.sort || 'created_at') === column
  const dir = filters.direction || (column === 'name' || column === 'company' ? 'asc' : 'desc')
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
