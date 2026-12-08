import { Link } from 'react-router'
import { AlertIcon, CheckIcon, ClockIcon, TargetIcon, TaskIcon } from '@/components/icons'
import { Card, CardHeader } from '@/components/ui/panel'
import { formatDue, linkLabel, priorityMeta } from '@/lib/tasks'
import type { FollowUps } from '@/types/dashboard'

/**
 * Dashboard — "मेरे" follow-up reminders: मुझे assigned tasks और lead follow-ups जो overdue हैं या आज due हैं।
 * Date filter से अलग — हमेशा "अभी" के हिसाब से।
 */
export function FollowUpReminders({ data }: { data: FollowUps }) {
  const { tasks, leads } = data
  const overdue = (tasks?.overdue ?? 0) + (leads?.overdue ?? 0)
  const today = (tasks?.today ?? 0) + (leads?.today ?? 0)
  const empty = (tasks?.items.length ?? 0) + (leads?.items.length ?? 0) === 0

  return (
    <Card>
      <CardHeader
        title="Your follow-up reminders"
        description={empty ? 'Tasks and lead follow-ups assigned to you that are overdue or due today.' : `${overdue} overdue · ${today} due later today`}
        actions={
          tasks && (
            <Link to="/tasks?assigned_to=me" className="shrink-0 text-sm font-medium text-brand-700 hover:text-brand-800">
              All my tasks
            </Link>
          )
        }
      />
      {empty ? (
        <div className="flex items-center gap-3 px-5 py-6 text-sm text-slate-600">
          <span className="grid size-9 place-items-center rounded-full bg-emerald-50 text-emerald-700">
            <CheckIcon className="size-4" />
          </span>
          Nothing overdue or due today. Nice work!
        </div>
      ) : (
        <div className={`grid divide-y divide-slate-100 ${tasks && leads ? 'lg:grid-cols-2 lg:divide-x lg:divide-y-0' : ''}`}>
          {tasks && (
            <section aria-label="Tasks">
              <h3 className="flex items-center gap-2 px-5 pt-4 text-xs font-semibold tracking-wide text-slate-500 uppercase">
                <TaskIcon className="size-4" /> Tasks
                <Counts overdue={tasks.overdue} today={tasks.today} />
              </h3>
              {tasks.items.length === 0 ? (
                <p className="px-5 py-4 text-sm text-slate-500">No tasks due.</p>
              ) : (
                <ul className="py-2">
                  {tasks.items.map((t) => (
                    <li key={t.id}>
                      <Link to={`/tasks?task=${t.id}`} className="flex items-start gap-3 px-5 py-2 hover:bg-slate-50">
                        <Due iso={t.due_at} overdue={t.is_overdue} />
                        <span className="min-w-0 flex-1">
                          <span className="block truncate text-sm font-medium text-slate-900">{t.title}</span>
                          <span className="block truncate text-xs text-slate-500">
                            <span className={`mr-1.5 font-medium ${t.priority === 'urgent' || t.priority === 'high' ? 'text-rose-600' : ''}`}>{priorityMeta(t.priority).label}</span>
                            {t.related && `${linkLabel({ type: t.related.type === 'lead' ? 'lead' : 'contact', id: t.related.id, name: t.related.name, isCustomer: t.related.type === 'customer' })}: ${t.related.name}`}
                          </span>
                        </span>
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )}
          {leads && (
            <section aria-label="Lead follow-ups">
              <h3 className="flex items-center gap-2 px-5 pt-4 text-xs font-semibold tracking-wide text-slate-500 uppercase">
                <TargetIcon className="size-4" /> Lead follow-ups
                <Counts overdue={leads.overdue} today={leads.today} />
              </h3>
              {leads.items.length === 0 ? (
                <p className="px-5 py-4 text-sm text-slate-500">No lead follow-ups due.</p>
              ) : (
                <ul className="py-2">
                  {leads.items.map((l) => (
                    <li key={l.id}>
                      <Link to={`/leads/${l.id}`} className="flex items-start gap-3 px-5 py-2 hover:bg-slate-50">
                        <Due iso={l.follow_up_at} overdue={l.is_overdue} />
                        <span className="min-w-0 flex-1">
                          <span className="block truncate text-sm font-medium text-slate-900">{l.name}</span>
                          <span className="block text-xs text-slate-500 capitalize">{l.status.replace(/_/g, ' ')}</span>
                        </span>
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )}
        </div>
      )}
    </Card>
  )
}

function Counts({ overdue, today }: { overdue: number; today: number }) {
  return (
    <span className="ml-auto flex gap-1.5 normal-case">
      {overdue > 0 && <span className="rounded-full bg-rose-100 px-2 py-0.5 text-rose-700">{overdue} overdue</span>}
      {today > 0 && <span className="rounded-full bg-amber-100 px-2 py-0.5 text-amber-800">{today} today</span>}
    </span>
  )
}

function Due({ iso, overdue }: { iso: string; overdue: boolean }) {
  return (
    <span className={`mt-0.5 flex w-28 shrink-0 items-center gap-1 text-xs ${overdue ? 'font-medium text-rose-600' : 'text-slate-600'}`}>
      {overdue ? <AlertIcon className="size-3.5 shrink-0" /> : <ClockIcon className="size-3.5 shrink-0" />}
      <span className="truncate">{formatDue(iso)}</span>
    </span>
  )
}
