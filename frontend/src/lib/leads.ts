/** Leads module के labels / helpers (components से अलग file — fast refresh के लिए) */
import type { LeadSourceType, LeadStatus } from '@/types/lead'

export const LEAD_STATUSES: { value: LeadStatus; label: string }[] = [
  { value: 'new', label: 'New' },
  { value: 'contacted', label: 'Contacted' },
  { value: 'interested', label: 'Interested' },
  { value: 'qualified', label: 'Qualified' },
  { value: 'converted', label: 'Converted' },
  { value: 'lost', label: 'Lost' },
]

export function statusLabel(status: string): string {
  return LEAD_STATUSES.find((s) => s.value === status)?.label ?? status
}

/** Reminder: follow-up से कितने मिनट पहले */
export const REMINDER_OPTIONS = [
  { value: '', label: 'No reminder' },
  { value: '0', label: 'At the follow-up time' },
  { value: '15', label: '15 minutes before' },
  { value: '60', label: '1 hour before' },
  { value: '1440', label: '1 day before' },
]

export const LEAD_FIELD_LABELS: Record<string, string> = {
  name: 'Name',
  phone: 'Mobile',
  email: 'Email',
  company: 'Company',
  requirement: 'Requirement',
  value: 'Deal value',
  source: 'Source',
  utm_source: 'UTM source',
  utm_medium: 'UTM medium',
  utm_campaign: 'UTM campaign',
  expected_close_date: 'Expected close',
  lost_reason: 'Lost reason',
  status: 'Status',
  note: 'Note',
  contact: 'Contact',
}

/** ISO → <input type="datetime-local"> value (browser local time) */
export function toLocalInput(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/** datetime-local value → ISO (UTC) */
export function fromLocalInput(value: string): string | null {
  return value ? new Date(value).toISOString() : null
}

/** follow-up और reminder_at से "कितने मिनट पहले" (select के लिए) */
export function reminderOffset(followUp: string | null, reminder: string | null): string {
  if (!followUp || !reminder) return ''
  const minutes = Math.round((new Date(followUp).getTime() - new Date(reminder).getTime()) / 60000)
  return REMINDER_OPTIONS.some((o) => o.value === String(minutes)) ? String(minutes) : '0'
}

export function reminderFrom(followUpIso: string | null, offset: string): string | null {
  if (!followUpIso || offset === '') return null
  return new Date(new Date(followUpIso).getTime() - Number(offset) * 60000).toISOString()
}

/** Lead source का channel (type) — custom source बनाते समय चुनें */
export const SOURCE_TYPES: { value: LeadSourceType; label: string }[] = [
  { value: 'website', label: 'Website' },
  { value: 'facebook_ads', label: 'Facebook' },
  { value: 'instagram', label: 'Instagram' },
  { value: 'whatsapp', label: 'WhatsApp' },
  { value: 'google_ads', label: 'Google Ads' },
  { value: 'youtube', label: 'YouTube' },
  { value: 'manual', label: 'Manual / offline' },
  { value: 'import', label: 'Import' },
  { value: 'api', label: 'API / integration' },
  { value: 'other', label: 'Other' },
]

export function sourceTypeLabel(type: string | null | undefined): string {
  return SOURCE_TYPES.find((t) => t.value === type)?.label ?? 'Other'
}
