/** Tasks module के labels / helpers (components से अलग file — fast refresh के लिए) */
import type { Task, TaskLink, TaskPriority, TaskStatus } from '@/types/task'

export const TASK_STATUSES: { value: TaskStatus; label: string }[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
]

export const TASK_PRIORITIES: { value: TaskPriority; label: string; className: string }[] = [
  { value: 'urgent', label: 'Urgent', className: 'bg-rose-50 text-rose-700 ring-rose-600/20' },
  { value: 'high', label: 'High', className: 'bg-orange-50 text-orange-700 ring-orange-600/20' },
  { value: 'medium', label: 'Medium', className: 'bg-sky-50 text-sky-700 ring-sky-600/20' },
  { value: 'low', label: 'Low', className: 'bg-slate-100 text-slate-600 ring-slate-500/20' },
]

export function priorityMeta(priority: string) {
  return TASK_PRIORITIES.find((p) => p.value === priority) ?? TASK_PRIORITIES[2]
}

/** Task reminder: due से कितने मिनट पहले */
export const TASK_REMINDER_OPTIONS = [
  { value: '', label: 'No reminder' },
  { value: '0', label: 'At the due time' },
  { value: '15', label: '15 minutes before' },
  { value: '60', label: '1 hour before' },
  { value: '1440', label: '1 day before' },
]

/** /tasks के tabs → API filters */
export const TASK_TABS = [
  { key: 'open', label: 'Open', params: { status: 'open' } },
  { key: 'overdue', label: 'Overdue', params: { due: 'overdue' } },
  { key: 'today', label: 'Due today', params: { due: 'today' } },
  { key: 'upcoming', label: 'Upcoming', params: { due: 'upcoming' } },
  { key: 'completed', label: 'Completed', params: { status: 'completed' } },
  { key: 'all', label: 'All', params: {} },
] as const

export type TaskTab = (typeof TASK_TABS)[number]['key']

export function taskLink(task: Pick<Task, 'lead' | 'contact'>): TaskLink | null {
  if (task.lead) return { type: 'lead', id: task.lead.id, name: task.lead.name || task.lead.phone || 'Lead' }
  if (task.contact) return { type: 'contact', id: task.contact.id, name: task.contact.name || task.contact.phone, isCustomer: task.contact.is_customer }
  return null
}

export function linkHref(link: TaskLink): string {
  return link.type === 'lead' ? `/leads/${link.id}` : `/contacts/${link.id}`
}

export function linkLabel(link: TaskLink): string {
  return link.type === 'lead' ? 'Lead' : link.isCustomer ? 'Customer' : 'Contact'
}

/** "Today, 5:00 pm" / "Tomorrow, 10:00 am" / "18 Jun, 10:00 am" */
export function formatDue(iso: string): string {
  const d = new Date(iso)
  const today = new Date()
  const startOf = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const days = Math.round((startOf(d) - startOf(today)) / 86_400_000)
  const time = new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit' }).format(d)
  if (days === 0) return `Today, ${time}`
  if (days === 1) return `Tomorrow, ${time}`
  if (days === -1) return `Yesterday, ${time}`
  const date = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', ...(d.getFullYear() !== today.getFullYear() ? { year: 'numeric' } : {}) }).format(d)
  return `${date}, ${time}`
}
