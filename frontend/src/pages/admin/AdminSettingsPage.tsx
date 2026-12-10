import { useState, type FormEvent } from 'react'
import { Card, CardHeader, ErrorBlock, LoadingBlock, Notice, PageHeader } from '@/components/ui/panel'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { inputClass } from '@/lib/formStyles'
import { adminService } from '@/services/adminService'
import type { SettingsResponse, SystemSettings } from '@/types/admin'

const SYSTEM_LABELS: Record<string, string> = {
  environment: 'Environment',
  debug: 'Debug mode',
  laravel: 'Laravel',
  php: 'PHP',
  mail_mailer: 'Mail driver',
  queue: 'Queue',
  cache: 'Cache',
  session: 'Session',
  frontend_url: 'Frontend URL',
}

/**
 * /admin/settings — platform settings (DB में; बदलते ही लागू) + read-only system info।
 * Secrets (passwords, API keys) यहाँ नहीं दिखते/बदलते — वो सिर्फ़ server की .env में।
 */
export function AdminSettingsPage() {
  const { data, setData, error, loading, reload } = useApiData(() => adminService.settings(), 'settings')
  const [saved, setSaved] = useState<string | null>(null)

  return (
    <div className="space-y-6">
      <PageHeader title="System settings" description="Platform-wide settings. Changes take effect immediately and are audit-logged." />
      {error && !data && (
        <Card>
          <ErrorBlock message={error} onRetry={() => void reload()} />
        </Card>
      )}
      {loading && !data && <LoadingBlock />}
      {saved && <Notice tone="success">{saved}</Notice>}
      {data && (
        <SettingsForm
          key={JSON.stringify(data.data)}
          response={data}
          onEdit={() => setSaved(null)}
          onSaved={(res) => {
            setData(res)
            setSaved(res.message)
          }}
        />
      )}
    </div>
  )
}

function SettingsForm({
  response,
  onSaved,
  onEdit,
}: {
  response: SettingsResponse
  onSaved: (res: SettingsResponse & { message: string }) => void
  onEdit: () => void
}) {
  const [form, setForm] = useState<SystemSettings>(response.data)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [saving, setSaving] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    setSaving(true)
    setErrors({})
    setNotice(null)
    onEdit()
    try {
      const res = await adminService.saveSettings({
        ...form,
        support_email: form.support_email || null,
        billing_instructions: form.billing_instructions?.trim() || null,
        invoice_seller_name: form.invoice_seller_name?.trim() || null,
        invoice_seller_address: form.invoice_seller_address?.trim() || null,
        invoice_gstin: form.invoice_gstin?.trim().toUpperCase() || null,
      })
      onSaved(res)
    } catch (err) {
      const fields = getValidationErrors(err)
      if (fields) setErrors(fields)
      else setNotice({ tone: 'error', text: getErrorMessage(err) })
    } finally {
      setSaving(false)
    }
  }

  const dirty = JSON.stringify(form) !== JSON.stringify(response.data)

  return (
    <div className="grid gap-6 lg:grid-cols-3">
      <Card className="lg:col-span-2">
        <CardHeader title="Platform" description="Shown to customers and used for new sign-ups." />
        <form onSubmit={submit} className="space-y-5 p-5" noValidate>
          {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

          <FormField id="platform_name" label="Platform name" error={errors.platform_name}>
            <input
              id="platform_name"
              value={form.platform_name}
              onChange={(e) => setForm({ ...form, platform_name: e.target.value })}
              className={inputClass(Boolean(errors.platform_name))}
            />
          </FormField>

          <FormField id="support_email" label="Support email" error={errors.support_email} hint="Shown to customers who need help. Optional.">
            <input
              id="support_email"
              type="email"
              value={form.support_email ?? ''}
              onChange={(e) => setForm({ ...form, support_email: e.target.value })}
              className={inputClass(Boolean(errors.support_email))}
            />
          </FormField>

          <FormField id="default_plan" label="Default plan for new businesses" error={errors.default_plan} hint="New sign-ups start a free trial on this plan (no trial if it is the Free plan).">
            <select
              id="default_plan"
              value={form.default_plan}
              onChange={(e) => setForm({ ...form, default_plan: e.target.value })}
              className={`${selectClass} w-full`}
            >
              {response.plans.map((p) => (
                <option key={p.slug} value={p.slug}>
                  {p.name}
                </option>
              ))}
            </select>
          </FormField>

          <FormField
            id="billing_instructions"
            label="Payment instructions"
            error={errors.billing_instructions}
            hint="Shown to businesses with every payment request (for example bank account or UPI ID). Plans activate only after you confirm the payment on the Payments page."
          >
            <textarea
              id="billing_instructions"
              rows={4}
              maxLength={2000}
              value={form.billing_instructions ?? ''}
              onChange={(e) => setForm({ ...form, billing_instructions: e.target.value })}
              className={inputClass(Boolean(errors.billing_instructions))}
            />
          </FormField>

          <FormField
            id="invoice_seller_name"
            label="Invoice seller name"
            error={errors.invoice_seller_name}
            hint="Printed on every invoice. Leave empty to use the platform name."
          >
            <input
              id="invoice_seller_name"
              maxLength={120}
              value={form.invoice_seller_name ?? ''}
              onChange={(e) => setForm({ ...form, invoice_seller_name: e.target.value })}
              className={inputClass(Boolean(errors.invoice_seller_name))}
            />
          </FormField>

          <FormField
            id="invoice_seller_address"
            label="Invoice seller address"
            error={errors.invoice_seller_address}
            hint="Your registered business address, printed on invoices."
          >
            <textarea
              id="invoice_seller_address"
              rows={3}
              maxLength={500}
              value={form.invoice_seller_address ?? ''}
              onChange={(e) => setForm({ ...form, invoice_seller_address: e.target.value })}
              className={inputClass(Boolean(errors.invoice_seller_address))}
            />
          </FormField>

          <FormField
            id="invoice_gstin"
            label="GSTIN (optional)"
            error={errors.invoice_gstin}
            hint="Only if you are GST registered. Invoices do not add GST automatically."
          >
            <input
              id="invoice_gstin"
              maxLength={15}
              placeholder="27ABCDE1234F1Z5"
              value={form.invoice_gstin ?? ''}
              onChange={(e) => setForm({ ...form, invoice_gstin: e.target.value })}
              className={inputClass(Boolean(errors.invoice_gstin))}
            />
          </FormField>

          <label className="flex items-start gap-3 rounded-lg border border-slate-200 p-4">
            <input
              type="checkbox"
              checked={form.registration_enabled}
              onChange={(e) => setForm({ ...form, registration_enabled: e.target.checked })}
              className="mt-0.5 size-4 rounded border-slate-300 text-brand-600"
            />
            <span>
              <span className="block text-sm font-medium text-slate-900">Allow new business registrations</span>
              <span className="block text-sm text-slate-500">
                When off, the sign-up API rejects new businesses. Existing customers are not affected.
              </span>
            </span>
          </label>

          <div className="flex items-center justify-end gap-3 border-t border-slate-100 pt-4">
            {dirty && <span className="text-sm text-slate-500">Unsaved changes</span>}
            <button type="submit" disabled={saving || !dirty} className={buttonClass('primary')}>
              {saving && <SpinnerIcon className="size-4 animate-spin" />} Save settings
            </button>
          </div>
        </form>
      </Card>

      <Card className="self-start">
        <CardHeader title="System information" description="Read-only. Configure on the server (.env)." />
        <dl className="divide-y divide-slate-100 text-sm">
          {Object.entries(response.system).map(([key, value]) => (
            <div key={key} className="flex justify-between gap-4 px-5 py-2.5">
              <dt className="text-slate-500">{SYSTEM_LABELS[key] ?? key}</dt>
              <dd
                className={`truncate text-right font-medium ${
                  (key === 'debug' && value === true) || (key === 'mail_mailer' && (value === 'log' || value === 'array'))
                    ? 'text-amber-700'
                    : 'text-slate-900'
                }`}
              >
                {typeof value === 'boolean' ? (value ? 'On' : 'Off') : value}
              </dd>
            </div>
          ))}
        </dl>
      </Card>
    </div>
  )
}
