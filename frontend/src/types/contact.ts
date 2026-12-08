// Contacts module — backend ContactResource / ContactActivityResource से मेल खाते types

export type OptInStatus = 'opted_in' | 'opted_out' | 'unknown'

export interface Contact {
  id: string
  name: string | null
  phone: string
  email: string | null
  company: string | null
  address: string | null
  country_code: string | null
  opt_in_status: OptInStatus
  source: string | null
  customer_since: string | null
  owner?: { id: string; name: string } | null
  leads_count?: number
  conversations_count?: number
  last_message_at: string | null
  created_at: string
  updated_at: string
}

export interface ContactAbilities {
  create: boolean
  update: boolean
  delete: boolean
  import: boolean
  export: boolean
  assign: boolean
  view_all: boolean
}

export interface PageMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

export interface ContactList {
  data: Contact[]
  meta: PageMeta & { abilities: ContactAbilities }
}

export interface ContactFilters {
  search?: string
  opt_in_status?: string
  source?: string
  has_email?: string
  owner?: string
  created_from?: string
  created_to?: string
  sort?: string
  direction?: string
  page?: number
  per_page?: number
}

export interface ContactInput {
  name: string
  phone: string
  email: string
  company: string
  address: string
  opt_in_status: OptInStatus
  /** Owner (team member ULID); null = कोई नहीं */
  owner_id?: string | null
}

export type ContactActivityType = 'created' | 'updated' | 'deleted' | 'restored' | 'imported' | 'lead_converted'

export interface ContactActivity {
  id: number
  type: ContactActivityType
  description: string
  changes: Record<string, { old: unknown; new: unknown }> | null
  user: { id: string; name: string } | null
  created_at: string
}

export interface ContactActivityPage {
  data: ContactActivity[]
  meta: PageMeta
}

export interface ImportResult {
  summary: { total_rows: number; created: number; updated: number; skipped: number; failed: number }
  errors: { row: number; message: string }[]
}
