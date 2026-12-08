import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router'
import { DeleteTaskModal } from '@/components/tasks/DeleteTaskModal'
import { TaskFormModal } from '@/components/tasks/TaskFormModal'
import { TaskRow } from '@/components/tasks/TaskRow'
import { AlertIcon, PlusIcon, SearchIcon } from '@/components/icons'
import { Card, EmptyBlock, ErrorBlock, LoadingBlock, Notice, PageHeader, Pagination } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useAuth } from '@/hooks/useAuth'
import { useTaskToggle } from '@/hooks/useTaskActions'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { formatNumber, pageInfo } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { TASK_PRIORITIES, TASK_TABS, type TaskTab } from '@/lib/tasks'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { taskService } from '@/services/taskService'
import type { Task, TaskFilters } from '@/types/task'

type Dialog = { type: 'form'; task: Task | null } | { type: 'delete'; task: Task } | null

/**
 * /tasks — tabs (Open / Overdue / Due today / Upcoming / Completed / All) गिनती के साथ, search, filters,
 * checkbox से पूरा करना, add / edit / delete। ?task={id} (email का link) → वही task edit में खुलता है।
 */
export function TasksPage() {
  const [params, setParams] = useSearchParams()
  const { session } = useAuth()
  const meId = session?.user.id
  const tab = (params.get('tab') as TaskTab | null) ?? 'open'
  const search = params.get('search') ?? ''
  const assignedTo = params.get('assigned_to') ?? ''
  const priority = params.get('priority') ?? ''
  const sort = params.get('sort') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [searchInput, setSearchInput] = useState(search)
  const [dialog, setDialog] = useState<Dialog>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)

  const tabParams = TASK_TABS.find((t) => t.key === tab)?.params ?? {}
  const linkFilter = { lead: params.get('lead') ?? '', contact: params.get('contact') ?? '' }
  const filters: TaskFilters = { ...tabParams, ...linkFilter, search, assigned_to: assignedTo, priority, sort, direction: sort === 'priority' ? 'desc' : '', page }
  const { data, error, loading, reload } = useApiData(() => taskService.list(filters), params.toString())
  const members = useWorkspaceMembers()
  const abilities = data?.meta.abilities
  const counts = data?.meta.counts

  const { busyId, toggle } = useTaskToggle(
    (saved) => {
      setNotice({ tone: 'success', text: saved.status === 'completed' ? `“${saved.title}” marked as done.` : `“${saved.title}” reopened.` })
      void reload()
    },
    (message) => setNotice({ tone: 'error', text: message }),
  )

  useEffect(() => {
    if (searchInput === search) return
    const t = setTimeout(() => update({ search: searchInput }), 350)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchInput])

  // Email link: /tasks?task={ulid} → edit modal
  const linkedId = params.get('task')
  useEffect(() => {
    if (!linkedId) return
    let active = true
    taskService
      .get(linkedId)
      .then((t) => active && setDialog({ type: 'form', task: t }))
      .catch(() => active && setNotice({ tone: 'error', text: 'That task was not found. It may have been deleted.' }))
      // Fetch के बाद ही ?task= हटाओ (पहले हटाने से यह effect cancel हो जाता)
      .finally(() =>
        setParams(
          (prev) => {
            const next = new URLSearchParams(prev)
            next.delete('task')
            return next
          },
          { replace: true },
        ),
      )
    return () => {
      active = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [linkedId])

  function update(next: Record<string, string>) {
    const merged = new URLSearchParams(params)
    Object.entries(next).forEach(([k, v]) => (v ? merged.set(k, v) : merged.delete(k)))
    if (!('page' in next)) merged.delete('page')
    setParams(merged, { replace: true })
  }

  const info = data ? pageInfo(data) : null
  const hasFilters = Boolean(search || assignedTo || priority || linkFilter.lead || linkFilter.contact)

  return (
    <div className="space-y-6">
      <PageHeader
        title="Tasks"
        description="Follow-ups and to-dos for your team, linked to leads and customers."
        actions={
          abilities?.create && (
            <button type="button" onClick={() => setDialog({ type: 'form', task: null })} className={buttonClass('primary')}>
              <PlusIcon className="size-4" /> Add task
            </button>
          )
        }
      />

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {counts && counts.overdue > 0 && tab !== 'overdue' && (
        <div className="flex flex-col gap-2 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900 sm:flex-row sm:items-center sm:justify-between">
          <p className="flex items-center gap-2">
            <AlertIcon className="size-4 shrink-0" />
            <span>
              <strong>{formatNumber(counts.overdue)}</strong> {counts.overdue === 1 ? 'task is' : 'tasks are'} overdue{hasFilters ? ' (matching your filters)' : ''}.
            </span>
          </p>
          <button type="button" onClick={() => update({ tab: 'overdue' })} className="text-left font-medium underline-offset-2 hover:underline">
            Show overdue
          </button>
        </div>
      )}

      <Card>
        <div className="flex gap-1 overflow-x-auto border-b border-slate-100 px-3 pt-3 [scrollbar-width:none]" role="tablist" aria-label="Task view">
          {TASK_TABS.map((t) => {
            const active = tab === t.key
            const count = counts?.[t.key]
            return (
              <button
                key={t.key}
                type="button"
                role="tab"
                aria-selected={active}
                onClick={() => update({ tab: t.key === 'open' ? '' : t.key })}
                className={`-mb-px flex shrink-0 items-center gap-1.5 border-b-2 px-3 pb-2.5 text-sm font-medium transition ${
                  active ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800'
                }`}
              >
                {t.label}
                {count !== undefined && (
                  <span
                    className={`rounded-full px-1.5 py-0.5 text-xs tabular-nums ${
                      t.key === 'overdue' && count > 0 ? 'bg-rose-100 text-rose-700' : active ? 'bg-brand-50 text-brand-700' : 'bg-slate-100 text-slate-600'
                    }`}
                  >
                    {formatNumber(count)}
                  </span>
                )}
              </button>
            )
          })}
        </div>

        <div className="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row">
          <label className="relative flex-1">
            <span className="sr-only">Search tasks</span>
            <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
            <input type="search" value={searchInput} onChange={(e) => setSearchInput(e.target.value)} placeholder="Search tasks…" className={`${inputClass(false)} pl-9`} />
          </label>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:flex">
            <select value={assignedTo} onChange={(e) => update({ assigned_to: e.target.value })} className={selectClass} aria-label="Assigned to">
              <option value="">Anyone</option>
              <option value="me">Assigned to me</option>
              <option value="unassigned">Unassigned</option>
              {members.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.name}
                </option>
              ))}
            </select>
            <select value={priority} onChange={(e) => update({ priority: e.target.value })} className={selectClass} aria-label="Priority">
              <option value="">Any priority</option>
              {TASK_PRIORITIES.map((p) => (
                <option key={p.value} value={p.value}>
                  {p.label}
                </option>
              ))}
            </select>
            <select value={sort} onChange={(e) => update({ sort: e.target.value })} className={`${selectClass} col-span-2 sm:col-span-1`} aria-label="Sort by">
              <option value="">Sort: due date</option>
              <option value="priority">Sort: priority</option>
              <option value="created_at">Sort: newest</option>
            </select>
          </div>
        </div>

        {error ? (
          <ErrorBlock message={error} onRetry={() => void reload()} />
        ) : loading && !data ? (
          <LoadingBlock label="Loading tasks…" />
        ) : data && data.data.length === 0 ? (
          hasFilters || tab !== 'open' ? (
            <EmptyBlock title="No tasks here" description="Try another tab or clear the filters." />
          ) : (
            <div className="px-6 py-14 text-center">
              <p className="text-sm font-medium text-slate-900">You're all caught up</p>
              <p className="mt-1 text-sm text-slate-500">Add a task to plan your next follow-up.</p>
              {abilities?.create && (
                <button type="button" onClick={() => setDialog({ type: 'form', task: null })} className={`${buttonClass('primary')} mt-4`}>
                  <PlusIcon className="size-4" /> Add task
                </button>
              )}
            </div>
          )
        ) : (
          data && (
            <ul className={`divide-y divide-slate-100 ${loading ? 'opacity-60' : ''}`}>
              {data.data.map((t) => (
                <TaskRow
                  key={t.id}
                  task={t}
                  canUpdate={Boolean(abilities?.update)}
                  canDelete={Boolean(abilities?.delete || (t.is_mine && abilities?.update))}
                  busy={busyId === t.id}
                  onToggle={(task) => void toggle(task)}
                  onEdit={(task) => setDialog({ type: 'form', task })}
                  onDelete={(task) => setDialog({ type: 'delete', task })}
                />
              ))}
            </ul>
          )
        )}

        {info && info.total > 0 && <Pagination {...info} onPage={(p) => update({ page: String(p) })} />}
      </Card>

      {dialog?.type === 'form' && (
        <TaskFormModal
          key={dialog.task?.id ?? 'new'}
          task={dialog.task}
          members={members}
          canAssign={Boolean(abilities?.assign)}
          meId={meId}
          onClose={() => setDialog(null)}
          onSaved={(saved, created) => {
            setDialog(null)
            setNotice({ tone: 'success', text: created ? `Task “${saved.title}” added.` : 'Task updated.' })
            void reload()
          }}
        />
      )}
      {dialog?.type === 'delete' && (
        <DeleteTaskModal
          task={dialog.task}
          onClose={() => setDialog(null)}
          onDeleted={() => {
            setDialog(null)
            setNotice({ tone: 'success', text: 'Task deleted.' })
            void reload()
          }}
        />
      )}
    </div>
  )
}
