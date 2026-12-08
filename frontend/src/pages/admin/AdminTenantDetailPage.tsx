import { useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import { Card, CardHeader, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, StatusBadge } from '@/components/admin/ui'
import { FormField } from '@/components/forms/FormField'
import { ChevronLeftIcon, SpinnerIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { buttonClass, selectClass } from '@/lib/adminStyles'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'
import type { AdminTenant, BillingCycle, SubscriptionStatus, TenantStatus } from '@/types/admin'

const STATUS_ACTIONS: { status: TenantStatus; label: string; variant: 'primary' | 'danger' | 'secondary' }[] = [
  { status: 'active', label: 'Activate', variant: 'primary' },
  { status: 'suspended', label: 'Suspend', variant: 'danger' },
  { status: 'canceled', label: 'Cancel account', variant: 'secondary' },
]

/**
 * /admin/businesses/:id — business की पूरी जानकारी, members, usage।
 * Actions: status बदलना (reason ज़रूरी) और plan बदलना — दोनों audit log में।
 */
export function AdminTenantDetailPage() {
  const { id = '' } = useParams()
  const { data, setData, error, loading, reload } = useApiData(() => adminService.tenant(id), id)
  const [statusTarget, setStatusTarget] = useState<TenantStatus | null>(null)
  const [planOpen, setPlanOpen] = useState(false)
  const [notice, setNotice] = useState<string | null>(null)

  function applyUpdate(message: string, tenant: AdminTenant) {
    setNotice(message)
    setData((prev) => (prev ? { ...prev, data: { ...tenant, counts: prev.data.counts } } : prev))
  }

  const back = (
    <Link to="/admin/businesses" className="inline-flex items-center gap-1 text-sm font-medium text-slate-500 hover:text-slate-800">
      <ChevronLeftIcon className="size-4" /> Businesses
    </Link>
  )

  if (loading && !data) return <LoadingBlock />
  if (error || !data) {
    return (
      <div className="space-y-4">
        {back}
        <Card>
          <ErrorBlock message={error ?? 'Business not found.'} onRetry={() => void reload()} />
        </Card>
      </div>
    )
  }

  const t = data.data

  return (
    <div className="space-y-6">
      {back}
      <PageHeader
        title={t.name}
        description={`${t.slug} · joined ${formatDate(t.created_at)}`}
        actions={
          <>
            <StatusBadge status={t.status} />
            {STATUS_ACTIONS.filter((a) => a.status !== t.status).map((a) => (
              <button key={a.status} type="button" onClick={() => setStatusTarget(a.status)} className={buttonClass(a.variant)}>
                {a.label}
              </button>
            ))}
          </>
        }
      />

      {notice && <Notice tone="success">{notice}</Notice>}
      {(t.status === 'suspended' || t.status === 'canceled') && (
        <Notice tone="error">This business is {t.status}. Its members cannot log in or use the API.</Notice>
      )}

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        {(
          [
            ['Users', t.counts.users],
            ['Contacts', t.counts.contacts],
            ['Leads', t.counts.leads],
            ['WhatsApp accounts', t.counts.whatsapp_accounts],
            ['Conversations', t.counts.conversations],
          ] as const
        ).map(([label, value]) => (
          <Card key={label} className="p-4">
            <p className="text-xs font-medium text-slate-500">{label}</p>
            <p className="mt-1 text-xl font-semibold text-slate-900 tabular-nums">{formatNumber(value)}</p>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card>
          <CardHeader title="Business details" />
          <dl className="divide-y divide-slate-100 text-sm">
            {[
              ['Owner', t.owner ? `${t.owner.name} (${t.owner.email})` : '—'],
              ['Email', t.email ?? '—'],
              ['Phone', t.phone ?? '—'],
              ['Country', t.country_code],
              ['Timezone', t.timezone],
              ['Currency', t.currency],
              ['Trial ends', formatDate(t.trial_ends_at)],
            ].map(([k, v]) => (
              <div key={k} className="grid grid-cols-3 gap-4 px-5 py-2.5">
                <dt className="text-slate-500">{k}</dt>
                <dd className="col-span-2 break-words text-slate-900">{v}</dd>
              </div>
            ))}
          </dl>
        </Card>

        <Card>
          <CardHeader
            title="Subscription"
            actions={
              <button type="button" onClick={() => setPlanOpen(true)} className={buttonClass('secondary')}>
                Change plan
              </button>
            }
          />
          {t.subscription ? (
            <dl className="divide-y divide-slate-100 text-sm">
              {[
                ['Plan', t.subscription.plan ?? '—'],
                ['Status', <StatusBadge key="s" status={t.subscription.status} />],
                ['Billing', t.subscription.billing_cycle === 'yearly' ? 'Yearly' : 'Monthly'],
                ['Amount', formatMoney(t.subscription.amount, t.subscription.currency)],
                ['Trial ends', formatDate(t.subscription.trial_ends_at)],
                ['Period ends', formatDate(t.subscription.current_period_end)],
              ].map(([k, v]) => (
                <div key={k as string} className="grid grid-cols-3 gap-4 px-5 py-2.5">
                  <dt className="text-slate-500">{k}</dt>
                  <dd className="col-span-2 text-slate-900">{v}</dd>
                </div>
              ))}
            </dl>
          ) : (
            <p className="px-5 py-8 text-center text-sm text-slate-500">This business has no subscription.</p>
          )}
        </Card>
      </div>

      <Card>
        <CardHeader
          title="Members"
          description={`${data.members.length} people in this workspace`}
          actions={
            <Link to={`/admin/audit-logs?tenant=${t.id}`} className="text-sm font-medium text-brand-700 hover:text-brand-800">
              View audit log
            </Link>
          }
        />
        <div className="overflow-x-auto">
          <table className="min-w-full divide-y divide-slate-100 text-sm">
            <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
              <tr>
                <th className="px-5 py-3">Name</th>
                <th className="px-5 py-3">Role</th>
                <th className="px-5 py-3">Membership</th>
                <th className="px-5 py-3">Account</th>
                <th className="hidden px-5 py-3 md:table-cell">Last login</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {data.members.map((m) => (
                <tr key={m.id}>
                  <td className="px-5 py-3">
                    <p className="font-medium text-slate-900">{m.name}</p>
                    <p className="text-xs text-slate-500">
                      {m.email}
                      {!m.email_verified && ' · unverified'}
                    </p>
                  </td>
                  <td className="px-5 py-3 text-slate-700">{m.role}</td>
                  <td className="px-5 py-3">
                    <StatusBadge status={m.membership_status} />
                  </td>
                  <td className="px-5 py-3">
                    <StatusBadge status={m.user_status} />
                  </td>
                  <td className="hidden px-5 py-3 text-slate-500 md:table-cell">{formatDateTime(m.last_login_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      <StatusModal
        tenant={t}
        target={statusTarget}
        onClose={() => setStatusTarget(null)}
        onDone={(message, tenant) => {
          setStatusTarget(null)
          applyUpdate(message, tenant)
        }}
      />
      <PlanModal
        key={planOpen ? 'plan-open' : 'plan-closed'}
        tenant={t}
        open={planOpen}
        onClose={() => setPlanOpen(false)}
        onDone={(message, tenant) => {
          setPlanOpen(false)
          applyUpdate(message, tenant)
        }}
      />
    </div>
  )
}

function StatusModal({
  tenant,
  target,
  onClose,
  onDone,
}: {
  tenant: AdminTenant
  target: TenantStatus | null
  onClose: () => void
  onDone: (message: string, tenant: AdminTenant) => void
}) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (!target) return
    if (reason.trim().length < 3) {
      setError('Please give a reason (at least 3 characters).')
      return
    }
    setSaving(true)
    setError(null)
    try {
      const res = await adminService.updateTenantStatus(tenant.id, target, reason.trim())
      setReason('')
      onDone(res.message, res.data)
    } catch (err) {
      setError(getValidationErrors(err)?.reason ?? getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  const warning =
    target === 'suspended' || target === 'canceled'
      ? `All members of ${tenant.name} will immediately lose access to their workspace.`
      : `Members of ${tenant.name} will be able to log in again.`

  return (
    <Modal title={`Change status to “${target ?? ''}”`} open={target !== null} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-slate-600">{warning}</p>
        <FormField id="status-reason" label="Reason (saved in the audit log)" error={error ?? undefined}>
          <textarea
            id="status-reason"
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
          <button type="submit" disabled={saving} className={buttonClass(target === 'active' ? 'primary' : 'danger')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />} Confirm
          </button>
        </div>
      </form>
    </Modal>
  )
}

function PlanModal({
  tenant,
  open,
  onClose,
  onDone,
}: {
  tenant: AdminTenant
  open: boolean
  onClose: () => void
  onDone: (message: string, tenant: AdminTenant) => void
}) {
  const plans = useApiData(() => adminService.plans(), 'plans')
  const [planId, setPlanId] = useState<number | ''>(tenant.subscription?.plan_id ?? '')
  const [cycle, setCycle] = useState<BillingCycle>(tenant.subscription?.billing_cycle ?? 'monthly')
  const [status, setStatus] = useState<SubscriptionStatus>(tenant.subscription?.status ?? 'active')
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  const selected = plans.data?.data.find((p) => p.id === planId)

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (!planId) {
      setError('Please choose a plan.')
      return
    }
    setSaving(true)
    setError(null)
    try {
      const res = await adminService.updateTenantSubscription(tenant.id, { plan_id: planId, billing_cycle: cycle, status })
      onDone(res.message, res.data)
    } catch (err) {
      const fields = getValidationErrors(err)
      setError(fields ? Object.values(fields)[0] : getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title={`Change plan · ${tenant.name}`} open={open} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <FormField id="plan" label="Plan">
          <select id="plan" value={planId} onChange={(e) => setPlanId(Number(e.target.value) || '')} className={`${selectClass} w-full`}>
            <option value="">Choose a plan…</option>
            {plans.data?.data.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
                {!p.is_active && ' (inactive)'}
              </option>
            ))}
          </select>
        </FormField>
        <div className="grid grid-cols-2 gap-3">
          <FormField id="cycle" label="Billing cycle">
            <select id="cycle" value={cycle} onChange={(e) => setCycle(e.target.value as BillingCycle)} className={`${selectClass} w-full`}>
              <option value="monthly">Monthly</option>
              <option value="yearly">Yearly</option>
            </select>
          </FormField>
          <FormField id="sub-status" label="Status">
            <select
              id="sub-status"
              value={status}
              onChange={(e) => setStatus(e.target.value as SubscriptionStatus)}
              className={`${selectClass} w-full`}
            >
              {['trialing', 'active', 'past_due', 'canceled', 'expired'].map((s) => (
                <option key={s} value={s}>
                  {s.replace('_', ' ')}
                </option>
              ))}
            </select>
          </FormField>
        </div>
        {selected && (
          <p className="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">
            New amount:{' '}
            <span className="font-medium text-slate-900">
              {formatMoney(cycle === 'yearly' ? selected.price_yearly : selected.price_monthly, selected.currency)}
            </span>{' '}
            / {cycle === 'yearly' ? 'year' : 'month'}. No payment is collected by this change.
          </p>
        )}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />} Save
          </button>
        </div>
      </form>
    </Modal>
  )
}
