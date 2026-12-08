import { useState, type FormEvent } from 'react'
import { FormField } from '@/components/forms/FormField'
import { SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { contactService } from '@/services/contactService'
import type { Contact, ContactInput } from '@/types/contact'

type Errors = Partial<Record<keyof ContactInput, string>>

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

/** Browser में पहले जाँच (तुरंत feedback); असली जाँच + duplicate check backend पर */
function validate(v: ContactInput): Errors {
  const e: Errors = {}
  if (!v.name.trim()) e.name = 'Name is required.'
  else if (v.name.length > 150) e.name = 'Name may not be longer than 150 characters.'
  const digits = v.phone.replace(/\D/g, '')
  if (!v.phone.trim()) e.phone = 'Mobile number is required.'
  else if (digits.length < 8 || digits.length > 15) e.phone = 'Enter a valid mobile number, e.g. +919876543210.'
  if (v.email.trim() && !EMAIL.test(v.email.trim())) e.email = 'Enter a valid email address.'
  if (v.company.length > 150) e.company = 'Company may not be longer than 150 characters.'
  if (v.address.length > 500) e.address = 'Address may not be longer than 500 characters.'
  return e
}

/**
 * Add / Edit contact modal। Parent इसे `key` के साथ render करे ताकि हर बार नया form state मिले।
 */
export function ContactFormModal({
  contact,
  canAssign = false,
  onClose,
  onSaved,
}: {
  contact: Contact | null
  /** contacts.assign — किसी भी member को owner बना सकता है (नहीं तो owner = बनाने वाला) */
  canAssign?: boolean
  onClose: () => void
  onSaved: (contact: Contact, created: boolean) => void
}) {
  const [values, setValues] = useState<ContactInput>({
    name: contact?.name ?? '',
    phone: contact?.phone ?? '+91',
    email: contact?.email ?? '',
    company: contact?.company ?? '',
    address: contact?.address ?? '',
    opt_in_status: contact?.opt_in_status ?? 'unknown',
  })
  const members = useWorkspaceMembers()
  const [ownerId, setOwnerId] = useState<string>(contact ? (contact.owner?.id ?? '') : 'me')
  const [errors, setErrors] = useState<Errors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  function set<K extends keyof ContactInput>(key: K, value: ContactInput[K]) {
    setValues((v) => ({ ...v, [key]: value }))
    if (errors[key]) setErrors((e) => ({ ...e, [key]: undefined }))
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    const found = validate(values)
    setErrors(found)
    setFormError(null)
    if (Object.keys(found).length > 0) return

    setSaving(true)
    try {
      const payload: ContactInput = { ...values, email: values.email.trim() || '', company: values.company.trim(), address: values.address.trim() }
      // Owner सिर्फ़ तब भेजो जब user assign कर सकता है ('me' = default, बनाने वाला)
      if (canAssign && ownerId !== 'me') payload.owner_id = ownerId || null
      const saved = contact ? await contactService.update(contact.id, payload) : await contactService.create(payload)
      onSaved(saved, !contact)
    } catch (e) {
      const fieldErrors = getValidationErrors(e)
      if (fieldErrors) setErrors(fieldErrors as Errors)
      else setFormError(getErrorMessage(e))
    } finally {
      setSaving(false)
    }
  }

  const field = (key: Exclude<keyof ContactInput, 'owner_id'>) => ({
    id: `contact-${key}`,
    value: values[key],
    'aria-invalid': Boolean(errors[key]),
    'aria-describedby': errors[key] ? `contact-${key}-error` : undefined,
    className: inputClass(Boolean(errors[key])),
  })

  return (
    <Modal title={contact ? 'Edit contact' : 'Add contact'} open onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        {formError && <Notice tone="error">{formError}</Notice>}

        <div className="grid gap-4 sm:grid-cols-2">
          <FormField id="contact-name" label="Name *" error={errors.name}>
            <input {...field('name')} onChange={(e) => set('name', e.target.value)} autoComplete="off" maxLength={150} />
          </FormField>
          <FormField id="contact-phone" label="Mobile *" error={errors.phone} hint="With country code, e.g. +91 98765 43210">
            <input {...field('phone')} type="tel" inputMode="tel" onChange={(e) => set('phone', e.target.value)} autoComplete="off" />
          </FormField>
          <FormField id="contact-email" label="Email" error={errors.email}>
            <input {...field('email')} type="email" onChange={(e) => set('email', e.target.value)} autoComplete="off" maxLength={191} />
          </FormField>
          <FormField id="contact-company" label="Company" error={errors.company}>
            <input {...field('company')} onChange={(e) => set('company', e.target.value)} autoComplete="off" maxLength={150} />
          </FormField>
        </div>

        <FormField id="contact-address" label="Address" error={errors.address}>
          <textarea {...field('address')} rows={2} onChange={(e) => set('address', e.target.value)} maxLength={500} />
        </FormField>

        <FormField id="contact-opt_in_status" label="WhatsApp opt-in" hint="Only opted-in contacts can receive marketing campaigns.">
          <select
            id="contact-opt_in_status"
            value={values.opt_in_status}
            onChange={(e) => set('opt_in_status', e.target.value as ContactInput['opt_in_status'])}
            className={`${selectClass} w-full`}
          >
            <option value="unknown">Unknown</option>
            <option value="opted_in">Opted in</option>
            <option value="opted_out">Opted out</option>
          </select>
        </FormField>

        {canAssign && (
          <FormField
            id="contact-owner"
            label="Owner"
            error={(errors as Record<string, string | undefined>).owner_id}
            hint="Members without “View all contacts” only see contacts they own."
          >
            <select id="contact-owner" value={ownerId} onChange={(e) => setOwnerId(e.target.value)} className={`${selectClass} w-full`}>
              {!contact && <option value="me">Me (default)</option>}
              <option value="">No owner</option>
              {members.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.name}
                </option>
              ))}
              {contact?.owner && !members.some((m) => m.id === contact.owner?.id) && <option value={contact.owner.id}>{contact.owner.name}</option>}
            </select>
          </FormField>
        )}

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {contact ? 'Save changes' : 'Add contact'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
