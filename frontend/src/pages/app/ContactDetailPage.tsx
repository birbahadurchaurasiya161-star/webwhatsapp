import { useState, type ComponentType, type ReactNode, type SVGProps } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { ContactFormModal } from '@/components/contacts/ContactFormModal'
import { DeleteContactModal } from '@/components/contacts/DeleteContactModal'
import { RelatedTasksCard } from '@/components/tasks/RelatedTasksCard'
import {
  ArrowLeftIcon,
  BuildingIcon,
  ClockIcon,
  MailIcon,
  MapPinIcon,
  PencilIcon,
  PhoneIcon,
  PlusIcon,
  RefreshIcon,
  TargetIcon,
  SpinnerIcon,
  TrashIcon,
  UploadIcon,
} from '@/components/icons'
import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, Notice, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { FIELD_LABELS, sourceLabel } from '@/lib/contacts'
import { formatDate, formatDateTime, formatNumber } from '@/lib/format'
import { buttonClass } from '@/lib/uiStyles'
import { contactService } from '@/services/contactService'
import type { ContactActivity, ContactActivityType } from '@/types/contact'

type Icon = ComponentType<SVGProps<SVGSVGElement>>

const ACTIVITY_STYLE: Record<ContactActivityType, { icon: Icon; tone: string }> = {
  created: { icon: PlusIcon, tone: 'bg-emerald-50 text-emerald-700' },
  imported: { icon: UploadIcon, tone: 'bg-sky-50 text-sky-700' },
  updated: { icon: PencilIcon, tone: 'bg-amber-50 text-amber-700' },
  deleted: { icon: TrashIcon, tone: 'bg-rose-50 text-rose-700' },
  restored: { icon: RefreshIcon, tone: 'bg-violet-50 text-violet-700' },
  lead_converted: { icon: TargetIcon, tone: 'bg-emerald-50 text-emerald-700' },
}

/** /contacts/:id — पूरी जानकारी, edit/delete, और activity history */
export function ContactDetailPage() {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const [dialog, setDialog] = useState<'edit' | 'delete' | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [historyKey, setHistoryKey] = useState(0)

  // Abilities list endpoint से आती हैं (एक छोटी request: per_page=5)
  const contact = useApiData(() => contactService.get(id), `contact:${id}`)
  const abilities = useApiData(() => contactService.list({ per_page: 5 }).then((r) => r.meta.abilities), 'contact-abilities')

  if (contact.error) {
    return (
      <div className="space-y-6">
        <BackLink />
        <Card>
          <ErrorBlock message={contact.error} onRetry={() => void contact.reload()} />
        </Card>
      </div>
    )
  }

  if (!contact.data) {
    return (
      <div className="space-y-6">
        <BackLink />
        <Card>
          <LoadingBlock label="Loading contact…" />
        </Card>
      </div>
    )
  }

  const c = contact.data
  const can = abilities.data

  return (
    <div className="space-y-6">
      <BackLink />

      <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex min-w-0 items-center gap-4">
          <span className="grid size-14 shrink-0 place-items-center rounded-full bg-brand-50 text-xl font-semibold text-brand-700">
            {(c.name ?? c.phone).replace('+', '').charAt(0).toUpperCase()}
          </span>
          <div className="min-w-0">
            <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight text-slate-900">
              <span className="truncate">{c.name || 'Unnamed contact'}</span>
              {c.customer_since && (
                <span
                  title={`Customer since ${formatDate(c.customer_since)}`}
                  className="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20 ring-inset"
                >
                  Customer
                </span>
              )}
            </h1>
            <p className="text-sm text-slate-500">
              {c.company ? `${c.company} · ` : ''}Added {formatDate(c.created_at)}
            </p>
          </div>
        </div>
        <div className="flex gap-2">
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

      {notice && <Notice tone="success">{notice}</Notice>}

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-1">
          <Card>
            <CardHeader title="Contact details" />
            <dl className="divide-y divide-slate-100 text-sm">
              <Detail icon={PhoneIcon} label="Mobile">
                <a href={`tel:${c.phone}`} className="text-slate-900 tabular-nums hover:text-brand-700">
                  {c.phone}
                </a>
              </Detail>
              <Detail icon={MailIcon} label="Email">
                {c.email ? (
                  <a href={`mailto:${c.email}`} className="break-all text-slate-900 hover:text-brand-700">
                    {c.email}
                  </a>
                ) : (
                  '—'
                )}
              </Detail>
              <Detail icon={BuildingIcon} label="Company">
                {c.company ?? '—'}
              </Detail>
              <Detail icon={MapPinIcon} label="Address">
                <span className="whitespace-pre-line">{c.address ?? '—'}</span>
              </Detail>
            </dl>
          </Card>

          <Card className="p-5">
            <dl className="grid grid-cols-2 gap-4 text-sm">
              <div>
                <dt className="text-slate-500">WhatsApp opt-in</dt>
                <dd className="mt-1">
                  <StatusBadge status={c.opt_in_status} />
                </dd>
              </div>
              <div>
                <dt className="text-slate-500">Source</dt>
                <dd className="mt-1 text-slate-900">{sourceLabel(c.source)}</dd>
              </div>
              <div>
                <dt className="text-slate-500">Leads</dt>
                <dd className="mt-1 font-semibold text-slate-900 tabular-nums">{formatNumber(c.leads_count)}</dd>
              </div>
              <div>
                <dt className="text-slate-500">Conversations</dt>
                <dd className="mt-1 font-semibold text-slate-900 tabular-nums">{formatNumber(c.conversations_count)}</dd>
              </div>
              <div>
                <dt className="text-slate-500">Owner</dt>
                <dd className="mt-1 text-slate-900">{c.owner?.name ?? '—'}</dd>
              </div>
              <div>
                <dt className="text-slate-500">Last message</dt>
                <dd className="mt-1 text-slate-900">{c.last_message_at ? formatDateTime(c.last_message_at) : 'Never'}</dd>
              </div>
            </dl>
          </Card>
        </div>

        <div className="space-y-6 lg:col-span-2">
          <RelatedTasksCard link={{ type: 'contact', id: c.id, name: c.name || c.phone, isCustomer: Boolean(c.customer_since) }} />
          <ActivityTimeline key={`${c.id}:${historyKey}`} contactId={c.id} />
        </div>
      </div>

      {dialog === 'edit' && (
        <ContactFormModal
          contact={c}
          onClose={() => setDialog(null)}
          onSaved={(saved) => {
            setDialog(null)
            contact.setData(saved)
            setNotice('Contact updated.')
            setHistoryKey((k) => k + 1)
          }}
        />
      )}
      {dialog === 'delete' && (
        <DeleteContactModal contact={c} onClose={() => setDialog(null)} onDeleted={() => void navigate('/contacts', { replace: true })} />
      )}
    </div>
  )
}

function BackLink() {
  return (
    <Link to="/contacts" className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
      <ArrowLeftIcon className="size-4" /> All contacts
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

/** Activity history — नया पहले, "Load more" से पुराने */
function ActivityTimeline({ contactId }: { contactId: string }) {
  const first = useApiData(() => contactService.activities(contactId, 1), `activities:${contactId}`)
  const [more, setMore] = useState<ContactActivity[]>([])
  const [page, setPage] = useState(1)
  const [loadingMore, setLoadingMore] = useState(false)
  const [moreError, setMoreError] = useState<string | null>(null)

  const items = [...(first.data?.data ?? []), ...more]
  const lastPage = first.data?.meta.last_page ?? 1

  async function loadMore() {
    setLoadingMore(true)
    setMoreError(null)
    try {
      const next = await contactService.activities(contactId, page + 1)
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
      <CardHeader title="Activity history" description="Every change to this contact, newest first." />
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
                  {a.changes && Object.keys(a.changes).length > 0 && (
                    <ul className="mt-2 space-y-1 rounded-lg bg-slate-50 px-3 py-2 text-xs">
                      {Object.entries(a.changes).map(([field, change]) => (
                        <li key={field} className="text-slate-600">
                          <span className="font-medium text-slate-700">{FIELD_LABELS[field] ?? field}:</span>{' '}
                          <span className="text-slate-400 line-through">{display(change.old)}</span> →{' '}
                          <span className="text-slate-900">{display(change.new)}</span>
                        </li>
                      ))}
                    </ul>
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
