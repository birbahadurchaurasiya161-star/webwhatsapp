import { Link } from 'react-router'
import { CheckIcon, ClockIcon, PencilIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { StatusBadge } from '@/components/ui/panel'
import { formatDue, linkHref, linkLabel, priorityMeta, taskLink } from '@/lib/tasks'
import type { Task } from '@/types/task'

/**
 * एक task की line — बाईं ओर गोल checkbox (पूरा / फिर से खोलें), title, link, due, priority, assignee।
 * Tasks page, lead / contact के Tasks card — सब जगह यही।
 */
export function TaskRow({
  task,
  canUpdate,
  canDelete,
  busy,
  showLink = true,
  onToggle,
  onEdit,
  onDelete,
}: {
  task: Task
  canUpdate: boolean
  canDelete: boolean
  busy?: boolean
  showLink?: boolean
  onToggle: (task: Task) => void
  onEdit: (task: Task) => void
  onDelete: (task: Task) => void
}) {
  const done = task.status === 'completed'
  const closed = done || task.status === 'cancelled'
  const link = showLink ? taskLink(task) : null
  const priority = priorityMeta(task.priority)

  return (
    <li className="flex items-start gap-3 px-4 py-3 hover:bg-slate-50 sm:px-5">
      <button
        type="button"
        onClick={() => onToggle(task)}
        disabled={!canUpdate || busy || task.status === 'cancelled'}
        aria-label={done ? `Mark "${task.title}" as not done` : `Mark "${task.title}" as done`}
        aria-pressed={done}
        className={`mt-0.5 grid size-5 shrink-0 place-items-center rounded-full border-2 transition disabled:cursor-not-allowed ${
          done ? 'border-emerald-500 bg-emerald-500 text-white' : 'border-slate-300 text-transparent hover:border-emerald-500 hover:text-emerald-500'
        }`}
      >
        {busy ? <SpinnerIcon className="size-3 animate-spin text-slate-400" /> : <CheckIcon className="size-3" />}
      </button>

      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
          <button
            type="button"
            onClick={() => onEdit(task)}
            className={`text-left text-sm font-medium hover:text-brand-700 ${closed ? 'text-slate-400 line-through' : 'text-slate-900'}`}
          >
            {task.title}
          </button>
          <span className={`inline-flex items-center rounded-full px-1.5 py-0.5 text-[11px] font-medium ring-1 ring-inset ${priority.className}`}>{priority.label}</span>
          {(task.status === 'in_progress' || task.status === 'cancelled') && <StatusBadge status={task.status} />}
        </div>
        <p className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
          {task.due_at && (
            <span className={`inline-flex items-center gap-1 ${task.is_overdue ? 'font-medium text-rose-600' : ''}`}>
              <ClockIcon className="size-3.5" />
              {task.is_overdue ? 'Overdue · ' : ''}
              {formatDue(task.due_at)}
            </span>
          )}
          {link && (
            <Link to={linkHref(link)} className="max-w-56 truncate hover:text-brand-700">
              {linkLabel(link)}: <span className="text-slate-700">{link.name}</span>
            </Link>
          )}
          <span>{task.assigned_user ? task.assigned_user.name : 'Unassigned'}</span>
          {done && task.completed_by && <span>Done by {task.completed_by.name}</span>}
        </p>
      </div>

      <div className="flex shrink-0 gap-0.5">
        {canUpdate && (
          <button type="button" onClick={() => onEdit(task)} className="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label={`Edit ${task.title}`}>
            <PencilIcon className="size-4" />
          </button>
        )}
        {canDelete && (
          <button type="button" onClick={() => onDelete(task)} className="rounded-md p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label={`Delete ${task.title}`}>
            <TrashIcon className="size-4" />
          </button>
        )}
      </div>
    </li>
  )
}
