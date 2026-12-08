// Tasks module — backend TaskResource से मेल खाते types
import type { PageMeta } from '@/types/contact'

export type TaskStatus = 'pending' | 'in_progress' | 'completed' | 'cancelled'
export type TaskPriority = 'low' | 'medium' | 'high' | 'urgent'

export interface TaskPerson {
  id: string
  name: string
}

export interface Task {
  id: string
  title: string
  description: string | null
  priority: TaskPriority
  status: TaskStatus
  due_at: string | null
  reminder_at: string | null
  reminder_sent_at: string | null
  is_overdue: boolean
  completed_at: string | null
  lead?: { id: string; name: string | null; phone: string | null; status: string } | null
  contact?: { id: string; name: string | null; phone: string; is_customer: boolean } | null
  assigned_user?: TaskPerson | null
  created_by?: TaskPerson | null
  completed_by?: TaskPerson | null
  is_mine: boolean
  created_at: string
  updated_at: string
}

export interface TaskAbilities {
  create: boolean
  update: boolean
  delete: boolean
  assign: boolean
}

export type TaskCounts = Record<'open' | 'overdue' | 'today' | 'upcoming' | 'completed' | 'all', number>

export interface TaskList {
  data: Task[]
  meta: PageMeta & { abilities: TaskAbilities; counts: TaskCounts }
}

export interface TaskFilters {
  search?: string
  status?: string
  priority?: string
  assigned_to?: string
  due?: string
  lead?: string
  contact?: string
  sort?: string
  direction?: string
  page?: number
  per_page?: number | string
}

/** Create / update payload — dates ISO-8601, ids ULID */
export interface TaskInput {
  title?: string
  description?: string | null
  priority?: TaskPriority
  status?: TaskStatus
  lead_id?: string | null
  contact_id?: string | null
  assigned_user_id?: string | null
  due_at?: string | null
  reminder_at?: string | null
}

/** Task किससे जुड़ा है (form / cards में) */
export interface TaskLink {
  type: 'lead' | 'contact'
  id: string
  name: string
  isCustomer?: boolean
}
