import { useState, type FormEvent } from 'react'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { LEAD_STATUSES, REMINDER_OPTIONS, fromLocalInput, reminderFrom, reminderOffset, toLocalInput } from '@/lib/leads'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { leadService } from '@/services/leadService'
import type { WorkspaceMember } from '@/types/auth'
import type { Lead, LeadInput, LeadSource, LeadStatus } from '@/types/lead'

interface Values {
  name: string
  phone: string
  email: string
  company: string
  requirement: string
  status: LeadStatus
  lost_reason: string
  value: string
  lead_source_id: string
  assigned_user_id: string
  follow_up_at: string
  reminder: string
  utm_source: string
  utm_medium: string
  utm_campaign: string
}

type Errors = Partial<Record<keyof Values | 'reminder_at', string>>

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

function validate(v: Values): Errors {
  const e: Errors = {}
  if (!v.name.trim()) e.name = 'Name is required.'
  const digits = v.phone.replace(/\D/g, '')
  if (!v.phone.trim()) e.phone = 'Mobile number is required.'
  else if (digits.length < 8 || digits.length > 15) e.phone = 'Enter a valid mobile number, e.g. +919876543210.'
  if (v.email.trim() && !EMAIL.test(v.email.trim())) e.email = 'Enter a valid email address.'
  if (v.value && (Number.isNaN(Number(v.value)) || Number(v.value) < 0)) e.value = 'Enter a valid amount.'
  if (v.reminder !== '' && !v.follow_up_at) e.follow_up_at = 'Set a follow-up date for the reminder.'
  return e
}

/**
 * Add / Edit lead। Parent `key` के साथ render करे (हर बार नया state)।
 * Assign dropdown सिर्फ़ उन्हें जिनके पास leads.assign है; बाकी के लिए backend खुद को assign करता है।
 */
export function LeadFormModal({
  lead,
  sources,
  members,
  canAssign,
  onClose,
  onSaved,
}: {
  lead: Lead | null
  sources: LeadSource[]
  members: WorkspaceMember[]
  canAssign: boolean
  onClose: () => void
  onSaved: (lead: Lead, created: boolean) => void
}) {
  const [values, setValues] = useState<Values>({
    name: lead?.name ?? '',
    phone: lead?.phone ?? '+91',
    email: lead?.email ?? '',
    company: lead?.company ?? '',
    requirement: lead?.requirement ?? '',
    status: lead?.status ?? 'new',
    lost_reason: lead?.lost_reason ?? '',
    value: lead?.value ? String(Number(lead.value)) : '',
    lead_source_id: lead?.source ? String(lead.source.id) : '',
    assigned_user_id: lead?.assigned_user?.id ?? '',
    follow_up_at: toLocalInput(lead?.follow_up_at),
    reminder: reminderOffset(lead?.follow_up_at ?? null, lead?.reminder_at ?? null),
    utm_source: lead?.utm_source ?? '',
    utm_medium: lead?.utm_medium ?? '',
    utm_campaign: lead?.utm_campaign ?? '',
  })
  // Lead का source अब बंद हो तो भी dropdown में रहे (वरना save पर हट जाता)
  const sourceOptions = lead?.source && !sources.some((s) => s.id === lead.source?.id) ? [...sources, { id: lead.source.id, name: `${lead.source.name} (inactive)` }] : sources
  const [errors, setErrors] = useState<Errors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  function set<K extends keyof Values>(key: K, value: Values[K]) {
    setValues((v) => ({ ...v, [key]: value }))
    if (errors[key]) setErrors((e) => ({ ...e, [key]: undefined }))
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    const found = validate(values)
    setErrors(found)
    setFormError(null)
    if (Object.keys(found).length > 0) return

    const followUp = fromLocalInput(values.follow_up_at)
    const payload: LeadInput = {
      name: values.name.trim(),
      phone: values.phone,
      email: values.email.trim() || null,
      company: values.company.trim() || null,
      requirement: values.requirement.trim() || null,
      value: values.value ? Number(values.value) : null,
      lead_source_id: values.lead_source_id ? Number(values.lead_source_id) : null,
      follow_up_at: followUp,
      reminder_at: reminderFrom(followUp, values.reminder),
      utm_source: values.utm_source.trim() || null,
      utm_medium: values.utm_medium.trim() || null,
      utm_campaign: values.utm_campaign.trim() || null,
    }
    if (lead) {
      payload.status = values.status
      payload.lost_reason = values.status === 'lost' ? values.lost_reason.trim() || null : null
    }
    if (canAssign) payload.assigned_user_id = values.assigned_user_id || null

    setSaving(true)
    try {
      const saved = lead ? await leadService.update(lead.id, payload) : await leadService.create(payload)
      onSaved(saved, !lead)
    } catch (e) {
      const fieldErrors = getValidationErrors(e)
      if (fieldErrors) {
        setErrors({
          ...fieldErrors,
          lead_source_id: fieldErrors.lead_source_id,
          assigned_user_id: fieldErrors.assigned_user_id,
          reminder: fieldErrors.reminder_at,
        } as Errors)
        if (!Object.keys(fieldErrors).some((k) => k in values || k === 'reminder_at')) setFormError(Object.values(fieldErrors)[0])
      } else {
        setFormError(getErrorMessage(e))
      }
    } finally {
      setSaving(false)
    }
  }

  const field = (key: keyof Values) => ({
    id: `lead-${key}`,
    value: values[key],
    'aria-invalid': Boolean(errors[key]),
    'aria-describedby': errors[key] ? `lead-${key}-error` : undefined,
    className: inputClass(Boolean(errors[key])),
  })

  return (
    <Modal title={lead ? 'Edit lead' : 'Add lead'} open onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        {formError && <Notice tone="error">{formError}</Notice>}

        <div className="grid gap-4 sm:grid-cols-2">
          <FormField id="lead-name" label="Name *" error={errors.name}>
            <input {...field('name')} onChange={(e) => set('name', e.target.value)} autoComplete="off" maxLength={150} />
          </FormField>
          <FormField id="lead-phone" label="Mobile *" error={errors.phone} hint="With country code, e.g. +91 98765 43210">
            <input {...field('phone')} type="tel" inputMode="tel" onChange={(e) => set('phone', e.target.value)} autoComplete="off" />
          </FormField>
          <FormField id="lead-email" label="Email" error={errors.email}>
            <input {...field('email')} type="email" onChange={(e) => set('email', e.target.value)} autoComplete="off" maxLength={191} />
          </FormField>
          <FormField id="lead-company" label="Company" error={errors.company}>
            <input {...field('company')} onChange={(e) => set('company', e.target.value)} autoComplete="off" maxLength={150} />
          </FormField>
        </div>

        <FormField id="lead-requirement" label="Requirement" error={errors.requirement} hint="What does this lead need?">
          <textarea {...field('requirement')} rows={3} onChange={(e) => set('requirement', e.target.value)} maxLength={5000} />
        </FormField>

        <div className="grid gap-4 sm:grid-cols-3">
          <FormField id="lead-lead_source_id" label="Source" error={errors.lead_source_id}>
            <select id="lead-lead_source_id" value={values.lead_source_id} onChange={(e) => set('lead_source_id', e.target.value)} className={`${selectClass} w-full`}>
              <option value="">—</option>
              {sourceOptions.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          </FormField>
          <FormField id="lead-value" label="Deal value (₹)" error={errors.value}>
            <input {...field('value')} type="number" min={0} step="1" inputMode="decimal" onChange={(e) => set('value', e.target.value)} />
          </FormField>
          {canAssign && (
            <FormField id="lead-assigned_user_id" label="Assign to" error={errors.assigned_user_id}>
              <select
                id="lead-assigned_user_id"
                value={values.assigned_user_id}
                onChange={(e) => set('assigned_user_id', e.target.value)}
                className={`${selectClass} w-full`}
              >
                <option value="">Unassigned</option>
                {members.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.name}
                  </option>
                ))}
              </select>
            </FormField>
          )}
        </div>

        {lead && (
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField id="lead-status" label="Status" error={errors.status}>
              <select id="lead-status" value={values.status} onChange={(e) => set('status', e.target.value as LeadStatus)} className={`${selectClass} w-full`}>
                {LEAD_STATUSES.map((s) => (
                  <option key={s.value} value={s.value}>
                    {s.label}
                  </option>
                ))}
              </select>
            </FormField>
            {values.status === 'lost' && (
              <FormField id="lead-lost_reason" label="Why was it lost?" error={errors.lost_reason}>
                <input {...field('lost_reason')} onChange={(e) => set('lost_reason', e.target.value)} maxLength={255} />
              </FormField>
            )}
          </div>
        )}

        <div className="grid gap-4 rounded-lg bg-slate-50 p-4 sm:grid-cols-2">
          <FormField id="lead-follow_up_at" label="Follow-up" error={errors.follow_up_at}>
            <input {...field('follow_up_at')} type="datetime-local" onChange={(e) => set('follow_up_at', e.target.value)} />
          </FormField>
          <FormField id="lead-reminder" label="Reminder" error={errors.reminder} hint="We will email the assigned team member.">
            <select
              id="lead-reminder"
              value={values.reminder}
              onChange={(e) => set('reminder', e.target.value)}
              className={`${selectClass} w-full`}
              disabled={!values.follow_up_at}
            >
              {REMINDER_OPTIONS.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </select>
          </FormField>
        </div>

        <details className="group rounded-lg border border-slate-200" open={Boolean(lead?.utm_source || lead?.utm_medium || lead?.utm_campaign)}>
          <summary className="cursor-pointer px-4 py-2.5 text-sm font-medium text-slate-700 select-none">
            Campaign tracking (UTM) <span className="font-normal text-slate-400">— optional</span>
          </summary>
          <div className="grid gap-4 border-t border-slate-100 p-4 sm:grid-cols-3">
            <FormField id="lead-utm_source" label="UTM source" error={errors.utm_source} hint="e.g. facebook, google">
              <input {...field('utm_source')} onChange={(e) => set('utm_source', e.target.value)} maxLength={150} autoComplete="off" />
            </FormField>
            <FormField id="lead-utm_medium" label="UTM medium" error={errors.utm_medium} hint="e.g. cpc, social">
              <input {...field('utm_medium')} onChange={(e) => set('utm_medium', e.target.value)} maxLength={150} autoComplete="off" />
            </FormField>
            <FormField id="lead-utm_campaign" label="UTM campaign" error={errors.utm_campaign} hint="e.g. diwali-sale">
              <input {...field('utm_campaign')} onChange={(e) => set('utm_campaign', e.target.value)} maxLength={150} autoComplete="off" />
            </FormField>
          </div>
        </details>

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {lead ? 'Save changes' : 'Add lead'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
