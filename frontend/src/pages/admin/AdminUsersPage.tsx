import { useEffect, useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, Pagination, StatusBadge } from '@/components/admin/ui'
import { FormField } from '@/components/forms/FormField'
import { SearchIcon, SpinnerIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { buttonClass, selectClass } from '@/lib/adminStyles'
import { formatDate, formatDateTime, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'
import type { AdminCustomerUser } from '@/types/admin'

/**
 * /admin/users — सारे customer users (super admins नहीं)। Enable / disable (reason ज़रूरी)।
 */
export function AdminUsersPage() {
  const [params, setParams] = useSearchParams()
  const search = params.get('search') ?? ''
  const status = params.get('status') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [searchInput, setSearchInput] = useState(search)
  const [target, setTarget] = useState<AdminCustomerUser | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  const { data, error, loading, reload } = useApiData(() => adminService.users({ search, status, page }), params.toString())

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
      <PageHeader title="Users" description="Everyone who can log in to a business workspace." />
      {notice && <Notice tone="success">{notice}</Notice>}

      <Card>
        <div className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row">
          <label className="relative flex-1">
            <span className="sr-only">Search users</span>
            <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
            <input
              type="search"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Search by name or email…"
              className={`${inputClass(false)} pl-9`}
            />
          </label>
          <select value={status} onChange={(e) => update({ status: e.target.value })} className={selectClass} aria-label="Status">
            <option value="">All statuses</option>
            <option value="active">Active</option>
            <option value="disabled">Disabled</option>
          </select>
        </div>

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock />
        ) : data && data.data.length === 0 ? (
          <EmptyBlock title="No users found" />
        ) : (
          data && (
            <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`}>
              <table className="min-w-full divide-y divide-slate-100 text-sm">
                <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                  <tr>
                    <th className="px-5 py-3">User</th>
                    <th className="px-5 py-3">Businesses</th>
                    <th className="px-5 py-3">Status</th>
                    <th className="hidden px-5 py-3 md:table-cell">Last login</th>
                    <th className="hidden px-5 py-3 lg:table-cell">Joined</th>
                    <th className="px-5 py-3 text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {data.data.map((u) => (
                    <tr key={u.id} className="hover:bg-slate-50">
                      <td className="px-5 py-3">
                        <p className="font-medium text-slate-900">{u.name}</p>
                        <p className="text-xs text-slate-500">
                          {u.email}
                          {!u.email_verified && ' · unverified'}
                        </p>
                      </td>
                      <td className="px-5 py-3">
                        {u.businesses.length === 0 ? (
                          <span className="text-slate-400">—</span>
                        ) : (
                          <ul className="space-y-0.5">
                            {u.businesses.map((b) => (
                              <li key={b.id} className="text-xs">
                                <Link to={`/admin/businesses/${b.id}`} className="font-medium text-slate-700 hover:text-brand-700">
                                  {b.name}
                                </Link>{' '}
                                <span className="text-slate-400">· {b.role}</span>
                              </li>
                            ))}
                          </ul>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        <StatusBadge status={u.status} />
                      </td>
                      <td className="hidden px-5 py-3 text-slate-500 md:table-cell">{formatDateTime(u.last_login_at)}</td>
                      <td className="hidden px-5 py-3 text-slate-500 lg:table-cell">{formatDate(u.created_at)}</td>
                      <td className="px-5 py-3 text-right">
                        <button
                          type="button"
                          onClick={() => setTarget(u)}
                          className={`text-sm font-medium ${u.status === 'active' ? 'text-rose-600 hover:text-rose-700' : 'text-brand-700 hover:text-brand-800'}`}
                        >
                          {u.status === 'active' ? 'Disable' : 'Enable'}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )
        )}
        {info && <Pagination {...info} onPage={(p) => update({ page: String(p) })} />}
      </Card>

      <UserStatusModal
        user={target}
        onClose={() => setTarget(null)}
        onDone={(message) => {
          setTarget(null)
          setNotice(message)
          void reload()
        }}
      />
    </div>
  )
}

function UserStatusModal({
  user,
  onClose,
  onDone,
}: {
  user: AdminCustomerUser | null
  onClose: () => void
  onDone: (message: string) => void
}) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)
  const disabling = user?.status === 'active'

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (!user) return
    if (reason.trim().length < 3) {
      setError('Please give a reason (at least 3 characters).')
      return
    }
    setSaving(true)
    setError(null)
    try {
      const res = await adminService.updateUserStatus(user.id, disabling ? 'disabled' : 'active', reason.trim())
      setReason('')
      onDone(res.message)
    } catch (err) {
      setError(getValidationErrors(err)?.reason ?? getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title={disabling ? `Disable ${user?.name ?? ''}` : `Enable ${user?.name ?? ''}`} open={user !== null} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-slate-600">
          {disabling
            ? 'This user will be signed out and will not be able to log in to any workspace.'
            : 'This user will be able to log in again.'}
        </p>
        <FormField id="user-reason" label="Reason (saved in the audit log)" error={error ?? undefined}>
          <textarea
            id="user-reason"
            rows={3}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            maxLength={500}
            className={inputClass(Boolean(error))}
          />
        </FormField>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass(disabling ? 'danger' : 'primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />} {disabling ? 'Disable user' : 'Enable user'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
