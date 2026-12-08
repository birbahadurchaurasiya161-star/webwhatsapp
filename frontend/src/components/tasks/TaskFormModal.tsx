import { useEffect, useState, type FormEvent } from 'react'
import { FormField } from '@/components/forms/FormField'
import { CloseIcon, SearchIcon, SpinnerIcon } from '@/components/icons'
import { Modal, Notice } from '@/components/ui/panel'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { inputClass } from '@/lib/formStyles'
import { fromLocalInput, reminderFrom, reminderOffset, toLocalInput } from '@/lib/leads'
import { TASK_PRIORITIES, TASK_REMINDER_OPTIONS, TASK_STATUSES, linkLabel, taskLink } from '@/lib/tasks'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { contactService } from '@/services/contactService'
import { leadService } from '@/services/leadService'
import { taskService } from '@/services/taskService'
import type { WorkspaceMember } from '@/types/auth'
import type { Task, TaskInput, TaskLink, TaskPriority, TaskStatus } from '@/types/task'

interface Values {
  title: string
  description: string
  priority: TaskPriority
  status: TaskStatus
  assigned_user_id: string
  due_at: string
  reminder: string
}

type Errors = Partial<Record<keyof Values | 'link', string>>

/**
 * Add / Edit task। Parent `key` के साथ render करे (हर बार नया state)।
 * fixedLink → lead / contact page से खुला (link बदल नहीं सकते)। Assign dropdown सिर्फ़ tasks.assign वालों को;
 * बाकी के लिए backend खुद को assign करता है।
 */
export function TaskFormModal({
  task,
  fixedLink,
  members,
  canAssign,
  meId,
  onClose,
  onSaved,
}: {
  task: Task | null
  fixedLink?: TaskLink
  members: WorkspaceMember[]
  canAssign: boolean
  meId?: string
  onClose: () => void
  onSaved: (task: Task, created: boolean) => void
}) {
  const [values, setValues] = useState<Values>({
    title: task?.title ?? '',
    description: task?.description ?? '',
    priority: task?.priority ?? 'medium',
    status: task?.status ?? 'pending',
    assigned_user_id: task ? (task.assigned_user?.id ?? '') : canAssign ? (meId ?? '') : '',
    due_at: toLocalInput(task?.due_at),
    reminder: reminderOffset(task?.due_at ?? null, task?.reminder_at ?? null),
  })
  const [link, setLink] = useState<TaskLink | null>(fixedLink ?? (task ? taskLink(task) : null))
  const [errors, setErrors] = useState<Errors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  function set<K extends keyof Values>(key: K, value: Values[K]) {
    setValues((v) => ({ ...v, [key]: value }))
    if (errors[key]) setErrors((e) => ({ ...e, [key]: undefined }))
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    const found: Errors = {}
    if (values.title.trim().length < 2) found.title = 'Enter a task title.'
    if (values.reminder !== '' && !values.due_at) found.due_at = 'Set a due date for the reminder.'
    setErrors(found)
    setFormError(null)
    if (Object.keys(found).length > 0) return

    const due = fromLocalInput(values.due_at)
    const payload: TaskInput = {
      title: values.title.trim(),
      description: values.description.trim() || null,
      priority: values.priority,
      due_at: due,
      reminder_at: reminderFrom(due, values.reminder),
      lead_id: link?.type === 'lead' ? link.id : null,
      contact_id: link?.type === 'contact' ? link.id : null,
    }
    if (task) payload.status = values.status
    if (canAssign) payload.assigned_user_id = values.assigned_user_id || null

    setSaving(true)
    try {
      const saved = task ? await taskService.update(task.id, payload) : await taskService.create(payload)
      onSaved(saved, !task)
    } catch (e) {
      const fieldErrors = getValidationErrors(e)
      if (fieldErrors) {
        setErrors({
          ...fieldErrors,
          link: fieldErrors.lead_id ?? fieldErrors.contact_id,
          reminder: fieldErrors.reminder_at,
        } as Errors)
        if (!Object.keys(fieldErrors).some((k) => k in values || ['reminder_at', 'lead_id', 'contact_id'].includes(k))) {
          setFormError(Object.values(fieldErrors)[0])
        }
      } else {
        setFormError(getErrorMessage(e))
      }
      setSaving(false)
    }
  }

  const field = (key: keyof Values) => ({
    id: `task-${key}`,
    value: values[key],
    'aria-invalid': Boolean(errors[key]),
    'aria-describedby': errors[key] ? `task-${key}-error` : undefined,
    className: inputClass(Boolean(errors[key])),
  })

  return (
    <Modal title={task ? 'Edit task' : 'Add task'} open onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        {formError && <Notice tone="error">{formError}</Notice>}

        <FormField id="task-title" label="Task *" error={errors.title}>
          <input {...field('title')} onChange={(e) => set('title', e.target.value)} maxLength={200} autoComplete="off" placeholder="e.g. Call back about pricing" />
        </FormField>

        <FormField id="task-description" label="Details" error={errors.description}>
          <textarea {...field('description')} rows={3} onChange={(e) => set('description', e.target.value)} maxLength={5000} />
        </FormField>

        <FormField id="task-link" label="Related to" error={errors.link}>
          {fixedLink ? (
            <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
              {linkLabel(fixedLink)}: <span className="font-medium text-slate-900">{fixedLink.name}</span>
            </p>
          ) : (
            <LinkPicker value={link} onChange={setLink} />
          )}
        </FormField>

        <div className="grid gap-4 sm:grid-cols-3">
          <FormField id="task-priority" label="Priority" error={errors.priority}>
            <select id="task-priority" value={values.priority} onChange={(e) => set('priority', e.target.value as TaskPriority)} className={`${selectClass} w-full`}>
              {TASK_PRIORITIES.map((p) => (
                <option key={p.value} value={p.value}>
                  {p.label}
                </option>
              ))}
            </select>
          </FormField>
          {task && (
            <FormField id="task-status" label="Status" error={errors.status}>
              <select id="task-status" value={values.status} onChange={(e) => set('status', e.target.value as TaskStatus)} className={`${selectClass} w-full`}>
                {TASK_STATUSES.map((s) => (
                  <option key={s.value} value={s.value}>
                    {s.label}
                  </option>
                ))}
              </select>
            </FormField>
          )}
          {canAssign && (
            <FormField id="task-assigned_user_id" label="Assign to" error={errors.assigned_user_id}>
              <select id="task-assigned_user_id" value={values.assigned_user_id} onChange={(e) => set('assigned_user_id', e.target.value)} className={`${selectClass} w-full`}>
                <option value="">Unassigned</option>
                {members.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.id === meId ? `${m.name} (me)` : m.name}
                  </option>
                ))}
              </select>
            </FormField>
          )}
        </div>

        <div className="grid gap-4 rounded-lg bg-slate-50 p-4 sm:grid-cols-2">
          <FormField id="task-due_at" label="Due" error={errors.due_at}>
            <input {...field('due_at')} type="datetime-local" onChange={(e) => set('due_at', e.target.value)} />
          </FormField>
          <FormField id="task-reminder" label="Reminder" error={errors.reminder} hint="We will email the assigned team member.">
            <select id="task-reminder" value={values.reminder} onChange={(e) => set('reminder', e.target.value)} className={`${selectClass} w-full`} disabled={!values.due_at}>
              {TASK_REMINDER_OPTIONS.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </select>
          </FormField>
        </div>

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {task ? 'Save changes' : 'Add task'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

/** Lead या contact खोजकर चुनें (इसी workspace के — API tenant-scoped है) */
function LinkPicker({ value, onChange }: { value: TaskLink | null; onChange: (link: TaskLink | null) => void }) {
  const [type, setType] = useState<'lead' | 'contact'>(value?.type ?? 'lead')
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<TaskLink[]>([])
  const [loading, setLoading] = useState(false)

  useEffect(() => {
    const q = query.trim()
    if (value || q.length < 2) return
    let active = true
    const t = setTimeout(() => {
      setLoading(true)
      const request =
        type === 'lead'
          ? leadService.list({ search: q, per_page: 6 }).then((r) => r.data.map<TaskLink>((l) => ({ type: 'lead', id: l.id, name: `${l.name || l.phone}${l.phone ? ` · ${l.phone}` : ''}` })))
          : contactService
              .list({ search: q, per_page: 6 })
              .then((r) => r.data.map<TaskLink>((c) => ({ type: 'contact', id: c.id, name: `${c.name || c.phone} · ${c.phone}`, isCustomer: Boolean(c.customer_since) })))
      request
        .then((rows) => active && setResults(rows))
        .catch(() => active && setResults([]))
        .finally(() => active && setLoading(false))
    }, 300)
    return () => {
      active = false
      clearTimeout(t)
    }
  }, [query, type, value])

  const searching = query.trim().length >= 2
  const shown = searching ? results : []

  if (value) {
    return (
      <div className="flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm">
        <span className="min-w-0 truncate">
          <span className="text-slate-500">{linkLabel(value)}:</span> <span className="font-medium text-slate-900">{value.name}</span>
        </span>
        <button type="button" onClick={() => onChange(null)} className="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Remove link">
          <CloseIcon className="size-4" />
        </button>
      </div>
    )
  }

  return (
    <div className="relative">
      <div className="flex gap-2">
        <select value={type} onChange={(e) => setType(e.target.value as 'lead' | 'contact')} className={selectClass} aria-label="Link type">
          <option value="lead">Lead</option>
          <option value="contact">Contact / customer</option>
        </select>
        <label className="relative flex-1">
          <span className="sr-only">Search {type === 'lead' ? 'leads' : 'contacts'}</span>
          <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
          <input
            id="task-link"
            type="search"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={`Search ${type === 'lead' ? 'leads' : 'contacts'} by name or mobile (optional)`}
            className={`${inputClass(false)} pl-9`}
            autoComplete="off"
          />
        </label>
      </div>
      {searching && (
        <ul className="absolute right-0 left-0 z-10 mt-1 max-h-56 overflow-auto rounded-lg border border-slate-200 bg-white py-1 text-sm shadow-lg" role="listbox">
          {loading ? (
            <li className="flex items-center gap-2 px-3 py-2 text-slate-500">
              <SpinnerIcon className="size-4 animate-spin" /> Searching…
            </li>
          ) : shown.length === 0 ? (
            <li className="px-3 py-2 text-slate-500">No matches.</li>
          ) : (
            shown.map((r) => (
              <li key={r.id}>
                <button
                  type="button"
                  role="option"
                  aria-selected={false}
                  onClick={() => {
                    onChange(r)
                    setQuery('')
                  }}
                  className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-slate-50"
                >
                  <span className="truncate text-slate-800">{r.name}</span>
                  {r.isCustomer && <span className="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">Customer</span>}
                </button>
              </li>
            ))
          )}
        </ul>
      )}
    </div>
  )
}
