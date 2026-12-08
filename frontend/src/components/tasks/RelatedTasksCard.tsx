import { useState } from 'react'
import { Link } from 'react-router'
import { DeleteTaskModal } from '@/components/tasks/DeleteTaskModal'
import { TaskFormModal } from '@/components/tasks/TaskFormModal'
import { TaskRow } from '@/components/tasks/TaskRow'
import { PlusIcon } from '@/components/icons'
import { Card, CardHeader, ErrorBlock, LoadingBlock, Notice } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useAuth } from '@/hooks/useAuth'
import { useTaskToggle } from '@/hooks/useTaskActions'
import { useWorkspaceMembers } from '@/hooks/useWorkspaceMembers'
import { buttonClass } from '@/lib/uiStyles'
import { taskService } from '@/services/taskService'
import type { Task, TaskLink } from '@/types/task'

/**
 * Lead / contact detail पर "Tasks" card — उसी record के open tasks (पहले), फिर हाल में पूरे हुए।
 * यहाँ से बना task अपने-आप इसी record से जुड़ता है। tasks.view नहीं तो card छिपा रहता है।
 */
export function RelatedTasksCard({ link, onChange }: { link: TaskLink; onChange?: () => void }) {
  const { session } = useAuth()
  const filter = link.type === 'lead' ? { lead: link.id } : { contact: link.id }
  const open = useApiData(() => taskService.list({ ...filter, status: 'open', per_page: 20 }), `tasks:${link.type}:${link.id}:open`)
  const done = useApiData(() => taskService.list({ ...filter, status: 'completed', sort: 'updated_at', per_page: 5 }), `tasks:${link.type}:${link.id}:done`)
  const members = useWorkspaceMembers()
  const [dialog, setDialog] = useState<{ type: 'form'; task: Task | null } | { type: 'delete'; task: Task } | null>(null)
  const [error, setError] = useState<string | null>(null)

  const reload = () => {
    void open.reload()
    void done.reload()
    onChange?.()
  }
  const { busyId, toggle } = useTaskToggle(reload, setError)

  // 403 (tasks.view नहीं) → card न दिखाओ
  if (open.error && /permission/i.test(open.error)) return null

  const abilities = open.data?.meta.abilities
  const tasks = [...(open.data?.data ?? []), ...(done.data?.data ?? [])]
  const openCount = open.data?.meta.total ?? 0
  const tasksHref = `/tasks?tab=all&${link.type}=${link.id}`

  return (
    <Card>
      <CardHeader
        title={`Tasks${open.data ? ` · ${openCount} open` : ''}`}
        description="Follow-ups and to-dos for this record."
        actions={
          abilities?.create && (
            <button type="button" onClick={() => setDialog({ type: 'form', task: null })} className={`${buttonClass('secondary')} shrink-0`}>
              <PlusIcon className="size-4" /> Add task
            </button>
          )
        }
      />
      {error && (
        <div className="px-5 pt-4">
          <Notice tone="error">{error}</Notice>
        </div>
      )}
      {open.error ? (
        <ErrorBlock message={open.error} onRetry={() => void open.reload()} />
      ) : !open.data ? (
        <LoadingBlock label="Loading tasks…" />
      ) : tasks.length === 0 ? (
        <p className="px-5 py-6 text-sm text-slate-500">No tasks yet. Add one to schedule the next follow-up.</p>
      ) : (
        <ul className="divide-y divide-slate-100">
          {tasks.map((t) => (
            <TaskRow
              key={t.id}
              task={t}
              showLink={false}
              canUpdate={Boolean(abilities?.update)}
              canDelete={Boolean(abilities?.delete || (t.is_mine && abilities?.update))}
              busy={busyId === t.id}
              onToggle={(task) => void toggle(task)}
              onEdit={(task) => setDialog({ type: 'form', task })}
              onDelete={(task) => setDialog({ type: 'delete', task })}
            />
          ))}
        </ul>
      )}
      {openCount > 20 && (
        <p className="border-t border-slate-100 px-5 py-3 text-sm">
          <Link to={tasksHref} className="font-medium text-brand-700 hover:text-brand-800">
            View all tasks
          </Link>
        </p>
      )}

      {dialog?.type === 'form' && (
        <TaskFormModal
          key={dialog.task?.id ?? 'new'}
          task={dialog.task}
          fixedLink={dialog.task ? undefined : link}
          members={members}
          canAssign={Boolean(abilities?.assign)}
          meId={session?.user.id}
          onClose={() => setDialog(null)}
          onSaved={() => {
            setDialog(null)
            reload()
          }}
        />
      )}
      {dialog?.type === 'delete' && (
        <DeleteTaskModal
          task={dialog.task}
          onClose={() => setDialog(null)}
          onDeleted={() => {
            setDialog(null)
            reload()
          }}
        />
      )}
    </Card>
  )
}
