/** Contacts module के labels (components से अलग file — fast refresh के लिए) */

export const SOURCE_LABELS: Record<string, string> = {
  manual: 'Added manually',
  csv_import: 'CSV import',
  whatsapp: 'WhatsApp',
  website: 'Website',
  facebook_ads: 'Facebook',
  instagram: 'Instagram',
  lead: 'From a lead',
}

export const FIELD_LABELS: Record<string, string> = {
  name: 'Name',
  phone: 'Mobile',
  email: 'Email',
  company: 'Company',
  address: 'Address',
  opt_in_status: 'Opt-in',
  source: 'Source',
}

export function sourceLabel(source: string | null | undefined): string {
  return source ? (SOURCE_LABELS[source] ?? source) : '—'
}

/** Sample CSV — import dialog से download */
export const SAMPLE_CSV =
  'Name,Mobile,Email,Company,Address\n' +
  'Asha Verma,+919876543210,asha@example.com,Verma Traders,"12 MG Road, Pune"\n' +
  'Rahul Singh,9812345678,,Singh Electronics,Delhi\n'
