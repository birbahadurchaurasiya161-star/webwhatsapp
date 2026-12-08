import { useState, type ComponentType, type ReactNode, type SVGProps } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { DeleteLeadModal } from '@/components/leads/DeleteLeadModal'
import { LeadFormModal } from '@/components/leads/LeadFormModal'
import { RelatedTasksCard } from '@/components/tasks/RelatedTasksCard'
import {
  AlertIcon,
  ArrowLeftIcon,
  BuildingIcon,
  CalendarIcon,
  CheckIcon,
  ClockIcon,
  ContactsIcon,
  MailIcon,
  PencilIcon,
  PhoneIcon,
  PlusIcon,
  SpinnerIcon,
  TargetIcon,
  TaskIcon,
  TrashIcon,
  UsersIcon,
  ChatBubbleIcon,
  RefreshIcon,
} from '@/components/icons'
import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, Modal, Notice, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { useAuth } from '@/hooks/useAuth'
import { useLeadLookups } from '@/hooks/useLeadLookups'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime, formatMoney } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { LEAD_FIELD_LABELS, LEAD_STATUSES, statusLabel } from '@/lib/leads'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { leadService } from '@/services/leadService'
import type { Lead, LeadActivity, LeadActivityType, LeadNote, LeadStatus } from '@/types/lead'

type Icon = ComponentType<SVGProps<SVGSVGElement>>

const ACTIVITY_STYLE: Record<LeadActivityType, { icon: Icon; tone: string }> = {
  created: { icon: PlusIcon, tone: 'bg-emerald-50 text-emerald-700' },
  updated: { icon: PencilIcon, tone: 'bg-amber-50 text-amber-700' },
  status_changed: { icon: RefreshIcon, tone: 'bg-violet-50 text-violet-700' },
  assigned: { icon: UsersIcon, tone: 'bg-sky-50 text-sky-700' },
  follow_up_set: { icon: CalendarIcon, tone: 'bg-indigo-50 text-indigo-700' },
  note_added: { icon: ChatBubbleIcon, tone: 'bg-slate-100 text-slate-700' },
  converted: { icon: TargetIcon, tone: 'bg-emerald-50 text-emerald-700' },
  reminder_sent: { icon: MailIcon, tone: 'bg-amber-50 text-amber-700' },
  task_added: { icon: TaskIcon, tone: 'bg-sky-50 text-sky-700' },
  task_completed: { icon: CheckIcon, tone: 'bg-emerald-50 text-emerald-700' },
  deleted: { icon: TrashIcon, tone: 'bg-rose-50 text-rose-700' },
}

/** /leads/:id — status, assign, convert, follow-up, notes और activity history */
export function LeadDetailPage() {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const { session } = useAuth()
  const me = session?.user.id
  const [dialog, setDialog] = useState<'edit' | 'delete' | 'convert' | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [historyKey, setHistoryKey] = useState(0)
  const [busy, setBusy] = useState<'status' | 'assign' | null>(null)

  const lead = useApiData(() => leadService.get(id), `lead:${id}`)
  const abilities = useApiData(() => leadService.list({ per_page: 5 }).then((r) => r.meta.abilities), 'lead-abilities')
  const { sources, members } = useLeadLookups()

  if (lead.error) {
    return (
      <div className="space-y-6">
        <BackLink />
        <Card>
          <ErrorBlock message={lead.error} onRetry={() => void lead.reload()} />
        </Card>
      </div>
    )
  }

  if (!lead.data) {
    return (
      <div className="space-y-6">
        <BackLink />
        <Card>
          <LoadingBlock label="Loading lead…" />
        </Card>
      </div>
    )
  }

  const l = lead.data
  const can = abilities.data
  const refresh = (saved: Lead, text: string) => {
    lead.setData(saved)
    setNotice({ tone: 'success', text })
    setHistoryKey((k) => k + 1)
  }

  async function changeStatus(status: LeadStatus) {
    if (status === l.status) return
    if (status === 'lost') {
      setDialog('edit') // lost reason form में
      return
    }
    setBusy('status')
    setNotice(null)
    try {
      refresh(await leadService.update(l.id, { status }), `Status changed to ${statusLabel(status)}.`)
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setBusy(null)
    }
  }

  async function assign(userId: string) {
    setBusy('assign')
    setNotice(null)
    try {
      const saved = await leadService.assign(l.id, userId || null)
      refresh(saved, saved.assigned_user ? `Assigned to ${saved.assigned_user.name}.` : 'Lead unassigned.')
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setBusy(null)
    }
  }

  // Assign: leads.assign वाले किसी को भी; बाकी सिर्फ़ खुद को (या खुद को हटाना)
  const assignable = can?.assign ? members : members.filter((m) => m.id === me)
  const canChangeAssignee = Boolean(can?.update) && (can?.assign || !l.assigned_user || l.assigned_user.id === me)

  return (
    <div className="space-y-6">
      <BackLink />

      <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div className="flex min-w-0 items-center gap-4">
          <span className="grid size-14 shrink-0 place-items-center rounded-full bg-brand-50 text-xl font-semibold text-brand-700">
            {(l.name ?? l.phone ?? '?').replace('+', '').charAt(0).toUpperCase()}
          </span>
          <div className="min-w-0">
            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight text-slate-900">
              <span className="truncate">{l.name || 'Unnamed lead'}</span>
              <StatusBadge status={l.status} />
            </h1>
            <p className="text-sm text-slate-500">
              {l.company ? `${l.company} · ` : ''}Added {formatDate(l.created_at)}
              {l.created_by ? ` by ${l.created_by.name}` : ''}
            </p>
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          {can?.update && !l.contact?.is_customer && (
            <button type="button" onClick={() => setDialog('convert')} className={buttonClass('primary')}>
              <TargetIcon className="size-4" /> Convert
            </button>
          )}
          {can?.update && (
            <button type="button" onClick={() => setDialog('edit')} className={buttonClass('secondary')}>
              <PencilIcon className="size-4" /> Edit
            </button>
          )}
          {can?.delete && (
            <button type="button" onClick={() => setDialog('delete')} className={buttonClass('secondary')}>
              <TrashIcon className="size-4 text-rose-600" /> Delete
            </button>
          )}
        </div>
      </div>

      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-1">
          <Card className="space-y-4 p-5">
            <label className="block text-sm">
              <span className="text-slate-500">Status</span>
              <div className="mt-1 flex items-center gap-2">
                <select
                  value={l.status}
                  disabled={!can?.update || busy !== null}
                  onChange={(e) => void changeStatus(e.target.value as LeadStatus)}
                  className={`${selectClass} w-full`}
                >
                  {LEAD_STATUSES.map((s) => (
                    <option key={s.value} value={s.value}>
                      {s.label}
                    </option>
                  ))}
                </select>
                {busy === 'status' && <SpinnerIcon className="size-4 animate-spin text-slate-400" />}
              </div>
              {l.status === 'lost' && l.lost_reason && <span className="mt-1 block text-xs text-rose-600">Reason: {l.lost_reason}</span>}
            </label>
            <label className="block text-sm">
              <span className="text-slate-500">Assigned to</span>
              <div className="mt-1 flex items-center gap-2">
                <select
                  value={l.assigned_user?.id ?? ''}
                  disabled={!canChangeAssignee || busy !== null}
                  onChange={(e) => void assign(e.target.value)}
                  className={`${selectClass} w-full`}
                >
                  <option value="">Unassigned</option>
                  {l.assigned_user && !assignable.some((m) => m.id === l.assigned_user?.id) && (
                    <option value={l.assigned_user.id}>{l.assigned_user.name}</option>
                  )}
                  {assignable.map((m) => (
                    <option key={m.id} value={m.id}>
                      {m.id === me ? `${m.name} (me)` : m.name}
                    </option>
                  ))}
                </select>
                {busy === 'assign' && <SpinnerIcon className="size-4 animate-spin text-slate-400" />}
              </div>
            </label>
          </Card>

          <Card>
            <CardHeader title="Follow-up" />
            <div className="space-y-2 px-5 pb-5 text-sm">
              {l.follow_up_at ? (
                <>
                  <p className={`flex items-center gap-2 font-medium ${l.is_overdue ? 'text-rose-600' : 'text-slate-900'}`}>
                    {l.is_overdue ? <AlertIcon className="size-4" /> : <CalendarIcon className="size-4 text-slate-400" />}
                    {formatDateTime(l.follow_up_at)}
                    {l.is_overdue && <span className="text-xs font-normal">(overdue)</span>}
                  </p>
                  <p className="flex items-center gap-2 text-slate-600">
                    <ClockIcon className="size-4 text-slate-400" />
                    {l.reminder_at ? (
                      <>
                        Reminder {formatDateTime(l.reminder_at)}
                        {l.reminder_sent_at && (
                          <span className="inline-flex items-center gap-0.5 text-xs text-emerald-700">
                            <CheckIcon className="size-3.5" /> sent
                          </span>
                        )}
                      </>
                    ) : (
                      'No reminder'
                    )}
                  </p>
                </>
              ) : (
                <p className="text-slate-500">No follow-up scheduled.</p>
              )}
              {can?.update && (
                <button type="button" onClick={() => setDialog('edit')} className="text-sm font-medium text-brand-700 hover:text-brand-800">
                  {l.follow_up_at ? 'Change follow-up' : 'Schedule follow-up'}
                </button>
              )}
            </div>
          </Card>

          <Card>
            <CardHeader title="Lead details" />
            <dl className="divide-y divide-slate-100 text-sm">
              <Detail icon={PhoneIcon} label="Mobile">
                {l.phone ? (
                  <a href={`tel:${l.phone}`} className="text-slate-900 tabular-nums hover:text-brand-700">
                    {l.phone}
                  </a>
                ) : (
                  '—'
                )}
              </Detail>
              <Detail icon={MailIcon} label="Email">
                {l.email ? (
                  <a href={`mailto:${l.email}`} className="break-all text-slate-900 hover:text-brand-700">
                    {l.email}
                  </a>
                ) : (
                  '—'
                )}
              </Detail>
              <Detail icon={BuildingIcon} label="Company">
                {l.company ?? '—'}
              </Detail>
              <Detail icon={TargetIcon} label="Requirement">
                <span className="whitespace-pre-line">{l.requirement ?? '—'}</span>
              </Detail>
            </dl>
            <dl className="grid grid-cols-2 gap-4 border-t border-slate-100 p-5 text-sm">
              <div>
                <dt className="text-slate-500">Source</dt>
                <dd className="mt-1 text-slate-900">{l.source?.name ?? '—'}</dd>
              </div>
              {(l.utm_source || l.utm_medium || l.utm_campaign) && (
                <div className="col-span-2">
                  <dt className="text-slate-500">Campaign (UTM)</dt>
                  <dd className="mt-1 flex flex-wrap gap-1.5">
                    {([['utm_source', l.utm_source], ['utm_medium', l.utm_medium], ['utm_campaign', l.utm_campaign]] as const).map(([k, v]) =>
                      v ? (
                        <Link key={k} to={`/leads?${k}=${encodeURIComponent(v)}`} title={LEAD_FIELD_LABELS[k]} className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700 hover:bg-slate-200">
                          {LEAD_FIELD_LABELS[k].replace('UTM ', '')}: {v}
                        </Link>
                      ) : null,
                    )}
                  </dd>
                </div>
              )}
              <div>
                <dt className="text-slate-500">Deal value</dt>
                <dd className="mt-1 text-slate-900 tabular-nums">{l.value ? formatMoney(Number(l.value), l.currency ?? 'INR') : '—'}</dd>
              </div>
              {l.converted_at && (
                <div>
                  <dt className="text-slate-500">Converted</dt>
                  <dd className="mt-1 text-slate-900">{formatDate(l.converted_at)}</dd>
                </div>
              )}
              {l.lost_at && (
                <div>
                  <dt className="text-slate-500">Lost</dt>
                  <dd className="mt-1 text-slate-900">{formatDate(l.lost_at)}</dd>
                </div>
              )}
            </dl>
          </Card>

          <Card className="p-5 text-sm">
            <p className="flex items-center gap-2 font-medium text-slate-900">
              <ContactsIcon className="size-4 text-slate-400" /> Linked contact
            </p>
            {l.contact ? (
              <Link to={`/contacts/${l.contact.id}`} className="mt-2 flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2 hover:bg-slate-50">
                <span className="min-w-0">
                  <span className="block truncate font-medium text-slate-900">{l.contact.name || l.contact.phone}</span>
                  <span className="block text-xs text-slate-500 tabular-nums">{l.contact.phone}</span>
                </span>
                {l.contact.is_customer && (
                  <span className="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20 ring-inset">
                    Customer
                  </span>
                )}
              </Link>
            ) : (
              <p className="mt-2 text-slate-500">Not linked yet. Convert this lead to save it in your contacts.</p>
            )}
          </Card>
        </div>

        <div className="space-y-6 lg:col-span-2">
          <RelatedTasksCard link={{ type: 'lead', id: l.id, name: l.name || l.phone || 'Lead' }} onChange={() => setHistoryKey((k) => k + 1)} />
          <NotesCard leadId={l.id} canWrite={Boolean(can?.update)} canDeleteAny={Boolean(can?.delete)} onChange={() => setHistoryKey((k) => k + 1)} />
          <ActivityTimeline key={`${l.id}:${historyKey}`} leadId={l.id} />
        </div>
      </div>

      {dialog === 'edit' && (
        <LeadFormModal
          lead={l}
          sources={sources}
          members={members}
          canAssign={Boolean(can?.assign)}
          onClose={() => setDialog(null)}
          onSaved={(saved) => {
            setDialog(null)
            refresh(saved, 'Lead updated.')
          }}
        />
      )}
      {dialog === 'delete' && <DeleteLeadModal lead={l} onClose={() => setDialog(null)} onDeleted={() => void navigate('/leads', { replace: true })} />}
      {dialog === 'convert' && (
        <ConvertModal
          lead={l}
          onClose={() => setDialog(null)}
          onConverted={(saved, as) => {
            setDialog(null)
            refresh(saved, as === 'customer' ? 'Lead converted to a customer.' : 'Lead saved as a contact.')
          }}
        />
      )}
    </div>
  )
}

function BackLink() {
  return (
    <Link to="/leads" className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
      <ArrowLeftIcon className="size-4" /> All leads
    </Link>
  )
}

function Detail({ icon: IconComponent, label, children }: { icon: Icon; label: string; children: ReactNode }) {
  return (
    <div className="flex gap-3 px-5 py-3.5">
      <IconComponent className="mt-0.5 size-4 shrink-0 text-slate-400" />
      <div className="min-w-0">
        <dt className="text-xs text-slate-500">{label}</dt>
        <dd className="mt-0.5 text-slate-900">{children}</dd>
      </div>
    </div>
  )
}

/** Contact (सिर्फ़ contacts में) या Customer (contact + customer_since + status Converted) */
function ConvertModal({ lead, onClose, onConverted }: { lead: Lead; onClose: () => void; onConverted: (lead: Lead, as: 'contact' | 'customer') => void }) {
  const [as, setAs] = useState<'contact' | 'customer'>(lead.contact ? 'customer' : 'contact')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function submit() {
    setSaving(true)
    setError(null)
    try {
      onConverted(await leadService.convert(lead.id, as), as)
    } catch (e) {
      setError(getErrorMessage(e))
      setSaving(false)
    }
  }

  const options = [
    { value: 'contact' as const, title: 'Contact', text: 'Save to your contacts so you can message them. The lead stays open.', disabled: Boolean(lead.contact) },
    { value: 'customer' as const, title: 'Customer', text: 'Save as a paying customer and mark this lead Converted.', disabled: false },
  ]

  return (
    <Modal title="Convert lead" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          If a contact with mobile <span className="font-medium text-slate-900 tabular-nums">{lead.phone}</span> already exists, it is reused —
          no duplicate is created.
        </p>
        <div className="space-y-2" role="radiogroup">
          {options.map((o) => (
            <label
              key={o.value}
              className={`flex cursor-pointer gap-3 rounded-lg border p-3 text-sm ${as === o.value ? 'border-brand-500 bg-brand-50/50' : 'border-slate-200'} ${o.disabled ? 'cursor-not-allowed opacity-50' : ''}`}
            >
              <input type="radio" name="convert-as" value={o.value} checked={as === o.value} disabled={o.disabled} onChange={() => setAs(o.value)} className="mt-0.5" />
              <span>
                <span className="block font-medium text-slate-900">{o.title}</span>
                <span className="block text-slate-500">{o.disabled ? 'Already linked to a contact.' : o.text}</span>
              </span>
            </label>
          ))}
        </div>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void submit()} disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            Convert
          </button>
        </div>
      </div>
    </Modal>
  )
}

/** Notes — कोई भी (update permission) जोड़ सकता है; edit सिर्फ़ अपना, delete अपना या leads.delete वाला */
function NotesCard({ leadId, canWrite, canDeleteAny, onChange }: { leadId: string; canWrite: boolean; canDeleteAny: boolean; onChange: () => void }) {
  const notes = useApiData(() => leadService.notes(leadId), `notes:${leadId}`)
  const [body, setBody] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [editing, setEditing] = useState<{ id: number; body: string } | null>(null)

  async function run(action: () => Promise<unknown>) {
    setError(null)
    try {
      await action()
      await notes.reload()
      onChange()
      return true
    } catch (e) {
      setError(getErrorMessage(e))
      return false
    }
  }

  async function add() {
    if (!body.trim()) return
    setSaving(true)
    if (await run(() => leadService.addNote(leadId, body.trim()))) setBody('')
    setSaving(false)
  }

  async function saveEdit() {
    if (!editing?.body.trim()) return
    setSaving(true)
    if (await run(() => leadService.updateNote(leadId, editing.id, editing.body.trim()))) setEditing(null)
    setSaving(false)
  }

  const items: LeadNote[] = notes.data?.data ?? []

  return (
    <Card>
      <CardHeader title="Notes" description="Call summaries, quotes, anything your team should know." />
      <div className="space-y-4 px-5 pb-5">
        {error && <Notice tone="error">{error}</Notice>}
        {canWrite && (
          <div className="space-y-2">
            <label htmlFor="lead-note" className="sr-only">
              Add a note
            </label>
            <textarea id="lead-note" rows={3} maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} placeholder="Add a note…" className={inputClass(false)} />
            <div className="flex justify-end">
              <button type="button" onClick={() => void add()} disabled={saving || !body.trim()} className={buttonClass('primary')}>
                {saving && !editing && <SpinnerIcon className="size-4 animate-spin" />}
                Add note
              </button>
            </div>
          </div>
        )}

        {notes.error ? (
          <ErrorBlock message={notes.error} onRetry={() => void notes.reload()} />
        ) : notes.loading && !notes.data ? (
          <LoadingBlock label="Loading notes…" />
        ) : items.length === 0 ? (
          <p className="text-sm text-slate-500">No notes yet.</p>
        ) : (
          <ul className="divide-y divide-slate-100 rounded-lg border border-slate-100">
            {items.map((n) => (
              <li key={n.id} className="px-4 py-3">
                <div className="flex items-start justify-between gap-3">
                  <p className="text-xs text-slate-500">
                    <span className="font-medium text-slate-700">{n.user?.name ?? 'Former member'}</span> · {formatDateTime(n.created_at)}
                    {n.updated_at !== n.created_at && ' · edited'}
                  </p>
                  <div className="flex shrink-0 gap-1">
                    {n.is_mine && editing?.id !== n.id && (
                      <button type="button" onClick={() => setEditing({ id: n.id, body: n.body })} className="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Edit note">
                        <PencilIcon className="size-3.5" />
                      </button>
                    )}
                    {(n.is_mine || canDeleteAny) && (
                      <button
                        type="button"
                        onClick={() => window.confirm('Delete this note?') && void run(() => leadService.deleteNote(leadId, n.id))}
                        className="rounded p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600"
                        aria-label="Delete note"
                      >
                        <TrashIcon className="size-3.5" />
                      </button>
                    )}
                  </div>
                </div>
                {editing?.id === n.id ? (
                  <div className="mt-2 space-y-2">
                    <textarea rows={3} maxLength={5000} value={editing.body} onChange={(e) => setEditing({ id: n.id, body: e.target.value })} className={inputClass(false)} aria-label="Edit note" />
                    <div className="flex justify-end gap-2">
                      <button type="button" onClick={() => setEditing(null)} className={buttonClass('secondary')}>
                        Cancel
                      </button>
                      <button type="button" onClick={() => void saveEdit()} disabled={saving || !editing.body.trim()} className={buttonClass('primary')}>
                        {saving && <SpinnerIcon className="size-4 animate-spin" />}
                        Save
                      </button>
                    </div>
                  </div>
                ) : (
                  <p className="mt-1 text-sm whitespace-pre-line text-slate-800">{n.body}</p>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>
    </Card>
  )
}

/** Activity history — नया पहले, "Load more" से पुराने */
function ActivityTimeline({ leadId }: { leadId: string }) {
  const first = useApiData(() => leadService.activities(leadId, 1), `lead-activities:${leadId}`)
  const [more, setMore] = useState<LeadActivity[]>([])
  const [page, setPage] = useState(1)
  const [loadingMore, setLoadingMore] = useState(false)
  const [moreError, setMoreError] = useState<string | null>(null)

  const items = [...(first.data?.data ?? []), ...more]
  const lastPage = first.data?.meta.last_page ?? 1

  async function loadMore() {
    setLoadingMore(true)
    setMoreError(null)
    try {
      const next = await leadService.activities(leadId, page + 1)
      setMore((m) => [...m, ...next.data])
      setPage((p) => p + 1)
    } catch (e) {
      setMoreError(getErrorMessage(e))
    } finally {
      setLoadingMore(false)
    }
  }

  return (
    <Card>
      <CardHeader title="Activity history" description="Every change to this lead, newest first." />
      {first.error ? (
        <ErrorBlock message={first.error} onRetry={() => void first.reload()} />
      ) : first.loading && !first.data ? (
        <LoadingBlock label="Loading history…" />
      ) : items.length === 0 ? (
        <EmptyBlock title="No activity yet" />
      ) : (
        <div className="px-5 py-4">
          <ol className="relative space-y-5 border-l border-slate-200 pl-6">
            {items.map((a) => {
              const style = ACTIVITY_STYLE[a.type] ?? ACTIVITY_STYLE.updated
              const ActivityIcon = style.icon
              return (
                <li key={a.id} className="relative">
                  <span className={`absolute top-0 -left-[2.3rem] grid size-7 place-items-center rounded-full ring-4 ring-white ${style.tone}`}>
                    <ActivityIcon className="size-3.5" />
                  </span>
                  <p className="text-sm font-medium text-slate-900">{a.description}</p>
                  <p className="mt-0.5 flex items-center gap-1 text-xs text-slate-500">
                    <ClockIcon className="size-3.5" />
                    {formatDateTime(a.created_at)} · {a.user?.name ?? 'System'}
                  </p>
                  {a.type === 'updated' && a.changes && Object.keys(a.changes).length > 0 && (
                    <ul className="mt-2 space-y-1 rounded-lg bg-slate-50 px-3 py-2 text-xs">
                      {Object.entries(a.changes).map(([field, change]) => (
                        <li key={field} className="text-slate-600">
                          <span className="font-medium text-slate-700">{LEAD_FIELD_LABELS[field] ?? field}:</span>{' '}
                          <span className="text-slate-400 line-through">{display(change.old)}</span> → <span className="text-slate-900">{display(change.new)}</span>
                        </li>
                      ))}
                    </ul>
                  )}
                  {a.type === 'note_added' && a.changes?.note && (
                    <p className="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-xs whitespace-pre-line text-slate-600">{display(a.changes.note.new)}</p>
                  )}
                </li>
              )
            })}
          </ol>

          {moreError && <p className="mt-4 text-sm text-rose-600">{moreError}</p>}
          {page < lastPage && (
            <button type="button" onClick={() => void loadMore()} disabled={loadingMore} className={`${buttonClass('secondary')} mt-5`}>
              {loadingMore && <SpinnerIcon className="size-4 animate-spin" />}
              Load older activity
            </button>
          )}
        </div>
      )}
    </Card>
  )
}

function display(value: unknown): string {
  if (value === null || value === undefined || value === '') return 'empty'
  return String(value).replace(/_/g, ' ')
}
