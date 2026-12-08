// Leads module — backend LeadResource / LeadNoteResource / LeadActivityResource से मेल खाते types
import type { PageMeta } from '@/types/contact'

export type LeadStatus = 'new' | 'contacted' | 'interested' | 'qualified' | 'converted' | 'lost'

export interface Lead {
  id: string
  name: string | null
  phone: string | null
  email: string | null
  company: string | null
  requirement: string | null
  status: LeadStatus
  value: string | null
  currency: string | null
  contact?: { id: string; name: string | null; phone: string; is_customer: boolean } | null
  source?: { id: number; name: string } | null
  assigned_user?: { id: string; name: string } | null
  created_by?: { id: string; name: string } | null
  expected_close_date: string | null
  follow_up_at: string | null
  reminder_at: string | null
  reminder_sent_at: string | null
  is_overdue: boolean
  converted_at: string | null
  lost_at: string | null
  lost_reason: string | null
  notes_count?: number
  created_at: string
  updated_at: string
}

export interface LeadAbilities {
  create: boolean
  update: boolean
  delete: boolean
  assign: boolean
  export: boolean
}

export interface LeadList {
  data: Lead[]
  meta: PageMeta & {
    abilities: LeadAbilities
    status_counts: Record<LeadStatus, number>
    follow_ups: { overdue: number; today: number }
  }
}

export interface LeadFilters {
  search?: string
  status?: string
  assigned_to?: string
  source?: string
  follow_up?: string
  created_from?: string
  created_to?: string
  sort?: string
  direction?: string
  page?: number
  per_page?: number | string
}

/** Create / update payload (dates ISO-8601; ids = ULID / source id) */
export interface LeadInput {
  name?: string
  phone?: string
  email?: string | null
  company?: string | null
  requirement?: string | null
  status?: LeadStatus
  lost_reason?: string | null
  value?: number | null
  lead_source_id?: number | null
  assigned_user_id?: string | null
  follow_up_at?: string | null
  reminder_at?: string | null
}

export interface LeadSource {
  id: number
  name: string
  type: string | null
}

export interface LeadNote {
  id: number
  body: string
  user: { id: string; name: string } | null
  is_mine: boolean
  created_at: string
  updated_at: string
}

export type LeadActivityType =
  | 'created'
  | 'updated'
  | 'status_changed'
  | 'assigned'
  | 'follow_up_set'
  | 'note_added'
  | 'converted'
  | 'reminder_sent'
  | 'deleted'

export interface LeadActivity {
  id: number
  type: LeadActivityType
  description: string
  changes: Record<string, { old: unknown; new: unknown }> | null
  user: { id: string; name: string } | null
  created_at: string
}

export interface Paged<T> {
  data: T[]
  meta: PageMeta
}
