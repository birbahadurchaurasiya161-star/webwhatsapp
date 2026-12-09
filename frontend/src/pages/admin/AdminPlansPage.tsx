import { useState, type FormEvent } from 'react'
import { Card, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, StatusBadge } from '@/components/ui/panel'
import { FormField } from '@/components/forms/FormField'
import { CheckIcon, CloseIcon, PlusIcon, SpinnerIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { buttonClass } from '@/lib/uiStyles'
import { formatMoney, formatNumber, limitLabel } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'
import type { Plan, PlanPayload } from '@/types/admin'

/** backend config/billing.php के feature labels जैसे */
const FEATURE_LABELS: Record<string, string> = {
  campaigns: 'WhatsApp campaigns',
  automation: 'Automation',
  integrations: 'Integrations',
  design_editor: 'Design editor & asset library',
  reports_export: 'Report export',
  custom_roles: 'Custom roles',
}

const LIMITS = [
  ['max_users', 'Users'],
  ['max_contacts', 'Contacts'],
  ['max_whatsapp_numbers', 'WhatsApp numbers'],
  ['max_campaigns_per_month', 'Campaigns / month'],
  ['max_leads', 'Leads'],
] as const

const EMPTY: PlanPayload = {
  name: '',
  slug: '',
  description: '',
  price_monthly: 0,
  price_yearly: 0,
  currency: 'INR',
  trial_days: 14,
  max_users: null,
  max_contacts: null,
  max_whatsapp_numbers: null,
  max_campaigns_per_month: null,
  max_leads: null,
  features: {},
  is_active: true,
  sort_order: 0,
}

/**
 * /admin/plans — pricing plans बनाना / बदलना। Delete नहीं (पुरानी subscriptions जुड़ी हैं) — inactive करें।
 */
export function AdminPlansPage() {
  const { data, setData, error, loading, reload } = useApiData(() => adminService.plans(), 'plans')
  const [editing, setEditing] = useState<Plan | 'new' | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  return (
    <div className="space-y-6">
      <PageHeader
        title="Plans"
        description="Pricing and limits for new subscriptions. Price changes do not affect existing subscriptions."
        actions={
          <button type="button" onClick={() => setEditing('new')} className={buttonClass('primary')}>
            <PlusIcon className="size-4" /> New plan
          </button>
        }
      />
      {notice && <Notice tone="success">{notice}</Notice>}

      {error && !data && (
        <Card>
          <ErrorBlock message={error} onRetry={() => void reload()} />
        </Card>
      )}
      {loading && !data && <LoadingBlock />}

      {data && (
        <div className="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
          {data.data.map((plan) => (
            <Card key={plan.id} className={`flex flex-col p-6 ${plan.is_active ? '' : 'opacity-70'}`}>
              <div className="flex items-start justify-between gap-3">
                <div>
                  <h2 className="text-lg font-semibold text-slate-900">{plan.name}</h2>
                  <p className="text-xs text-slate-500">{plan.slug}</p>
                </div>
                <StatusBadge status={plan.is_active ? 'active' : 'inactive'} />
              </div>
              {plan.description && <p className="mt-2 text-sm text-slate-600">{plan.description}</p>}
              <p className="mt-4">
                <span className="text-3xl font-semibold tracking-tight text-slate-900">{formatMoney(plan.price_monthly, plan.currency)}</span>
                <span className="text-sm text-slate-500"> / month</span>
              </p>
              <p className="text-xs text-slate-500">
                {formatMoney(plan.price_yearly, plan.currency)} / year · {plan.trial_days}-day trial
              </p>

              <dl className="mt-5 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                {LIMITS.map(([key, label]) => (
                  <div key={key}>
                    <dt className="text-xs text-slate-500">{label}</dt>
                    <dd className="font-medium text-slate-900">{plan[key] === 0 ? 'Not included' : limitLabel(plan[key])}</dd>
                  </div>
                ))}
              </dl>

              <ul className="mt-5 mb-6 space-y-1.5 text-sm">
                {data.features.map((f) => (
                  <li key={f} className={`flex items-center gap-2 ${plan.features[f] ? 'text-slate-700' : 'text-slate-400'}`}>
                    {plan.features[f] ? <CheckIcon className="size-4 text-brand-600" /> : <CloseIcon className="size-4" />}
                    {FEATURE_LABELS[f] ?? f}
                  </li>
                ))}
              </ul>

              <div className="mt-auto flex items-center justify-between border-t border-slate-100 pt-4">
                <span className="text-sm text-slate-500">
                  <span className="font-medium text-slate-900">{formatNumber(plan.active_subscriptions)}</span> active subscribers
                </span>
                <button type="button" onClick={() => setEditing(plan)} className={buttonClass('secondary')}>
                  Edit
                </button>
              </div>
            </Card>
          ))}
        </div>
      )}

      {editing && data && (
        <PlanForm
          plan={editing === 'new' ? null : editing}
          features={data.features}
          onClose={() => setEditing(null)}
          onSaved={(message, saved) => {
            setEditing(null)
            setNotice(message)
            setData((prev) => {
              if (!prev) return prev
              const exists = prev.data.some((p) => p.id === saved.id)
              const list = exists ? prev.data.map((p) => (p.id === saved.id ? saved : p)) : [...prev.data, saved]
              return { ...prev, data: list.sort((a, b) => a.sort_order - b.sort_order || a.id - b.id) }
            })
          }}
        />
      )}
    </div>
  )
}

function PlanForm({
  plan,
  features,
  onClose,
  onSaved,
}: {
  plan: Plan | null
  features: string[]
  onClose: () => void
  onSaved: (message: string, plan: Plan) => void
}) {
  const [form, setForm] = useState<PlanPayload>(() => {
    if (!plan) return EMPTY
    const { id: _id, active_subscriptions: _count, ...rest } = plan
    return rest
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  function set<K extends keyof PlanPayload>(key: K, value: PlanPayload[K]) {
    setForm((f) => ({ ...f, [key]: value }))
  }

  async function submit(e: FormEvent) {
    e.preventDefault()
    setSaving(true)
    setErrors({})
    setFormError(null)
    try {
      const res = await adminService.savePlan(form, plan?.id)
      onSaved(res.message, res.data)
    } catch (err) {
      const fields = getValidationErrors(err)
      if (fields) setErrors(fields)
      else setFormError(getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  const numberInput = (key: 'price_monthly' | 'price_yearly' | 'trial_days' | 'sort_order', label: string) => (
    <FormField id={key} label={label} error={errors[key]}>
      <input
        id={key}
        type="number"
        min={0}
        step={key.startsWith('price') ? '0.01' : '1'}
        value={form[key]}
        onChange={(e) => set(key, Number(e.target.value))}
        className={inputClass(Boolean(errors[key]))}
      />
    </FormField>
  )

  return (
    <Modal title={plan ? `Edit plan · ${plan.name}` : 'New plan'} open onClose={onClose} wide>
      <form onSubmit={submit} className="space-y-5" noValidate>
        {formError && <Notice tone="error">{formError}</Notice>}
        {plan && plan.active_subscriptions > 0 && (
          <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 ring-1 ring-amber-200">
            {plan.active_subscriptions} businesses are on this plan. New prices apply only to new subscriptions and plan changes.
          </p>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          <FormField id="name" label="Name" error={errors.name}>
            <input id="name" value={form.name} onChange={(e) => set('name', e.target.value)} className={inputClass(Boolean(errors.name))} />
          </FormField>
          <FormField id="slug" label="Slug" error={errors.slug} hint="Lowercase letters, numbers and dashes">
            <input
              id="slug"
              value={form.slug}
              onChange={(e) => set('slug', e.target.value.toLowerCase())}
              className={inputClass(Boolean(errors.slug))}
            />
          </FormField>
        </div>

        <FormField id="description" label="Description" error={errors.description}>
          <input
            id="description"
            value={form.description ?? ''}
            onChange={(e) => set('description', e.target.value)}
            className={inputClass(Boolean(errors.description))}
          />
        </FormField>

        <div className="grid gap-4 sm:grid-cols-4">
          {numberInput('price_monthly', 'Monthly price')}
          {numberInput('price_yearly', 'Yearly price')}
          <FormField id="currency" label="Currency" error={errors.currency}>
            <input
              id="currency"
              maxLength={3}
              value={form.currency}
              onChange={(e) => set('currency', e.target.value.toUpperCase())}
              className={inputClass(Boolean(errors.currency))}
            />
          </FormField>
          {numberInput('trial_days', 'Trial days')}
        </div>

        <fieldset>
          <legend className="text-sm font-medium text-slate-700">Limits (leave empty for unlimited, 0 = not included)</legend>
          <div className="mt-2 grid gap-4 sm:grid-cols-3">
            {LIMITS.map(([key, label]) => (
              <FormField key={key} id={key} label={label} error={errors[key]}>
                <input
                  id={key}
                  type="number"
                  min={0}
                  placeholder="Unlimited"
                  value={form[key] ?? ''}
                  onChange={(e) => set(key, e.target.value === '' ? null : Number(e.target.value))}
                  className={inputClass(Boolean(errors[key]))}
                />
              </FormField>
            ))}
          </div>
        </fieldset>

        <fieldset>
          <legend className="text-sm font-medium text-slate-700">Features</legend>
          <div className="mt-2 grid gap-2 sm:grid-cols-3">
            {features.map((f) => (
              <label key={f} className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm">
                <input
                  type="checkbox"
                  checked={Boolean(form.features[f])}
                  onChange={(e) => set('features', { ...form.features, [f]: e.target.checked })}
                  className="size-4 rounded border-slate-300 text-brand-600"
                />
                {FEATURE_LABELS[f] ?? f}
              </label>
            ))}
          </div>
        </fieldset>

        <div className="grid gap-4 sm:grid-cols-2">
          {numberInput('sort_order', 'Sort order')}
          <label className="flex items-center gap-2 self-end rounded-lg border border-slate-200 px-3 py-2.5 text-sm">
            <input
              type="checkbox"
              checked={form.is_active}
              onChange={(e) => set('is_active', e.target.checked)}
              className="size-4 rounded border-slate-300 text-brand-600"
            />
            Active (available for new subscriptions)
          </label>
        </div>

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />} {plan ? 'Save changes' : 'Create plan'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
