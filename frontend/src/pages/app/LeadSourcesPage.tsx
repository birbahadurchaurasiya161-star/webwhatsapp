import { useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { FormField } from '@/components/forms/FormField'
import { ArrowLeftIcon, PencilIcon, PlusIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage, getValidationErrors } from '@/lib/api'
import { formatMoney, formatNumber } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { SOURCE_TYPES, sourceTypeLabel } from '@/lib/leads'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { leadService } from '@/services/leadService'
import type { LeadSource, LeadSourceReport, LeadSourceType, SourceMetrics } from '@/types/lead'

const RANGES = [
  { value: '', label: 'All time' },
  { value: '7', label: 'Last 7 days' },
  { value: '30', label: 'Last 30 days' },
  { value: '90', label: 'Last 90 days' },
  { value: '365', label: 'Last 12 months' },
]

function daysAgo(days: number): string {
  const d = new Date()
  d.setDate(d.getDate() - days + 1)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/**
 * /leads/sources — source-wise lead count + conversion report (reports.view) और
 * custom sources का management (lead_sources.manage)। Abilities leads list के meta से।
 */
export function LeadSourcesPage() {
  const abilities = useApiData(() => leadService.list({ per_page: 5 }).then((r) => r.meta.abilities), 'lead-abilities')
  const can = abilities.data

  return (
    <div className="space-y-6">
      <Link to="/leads" className="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
        <ArrowLeftIcon className="size-4" /> All leads
      </Link>
      <PageHeader title="Lead sources" description="See where your leads come from and which channels convert best." />

      {abilities.error ? (
        <Card>
          <ErrorBlock message={abilities.error} onRetry={() => void abilities.reload()} />
        </Card>
      ) : !can ? (
        <Card>
          <LoadingBlock label="Loading…" />
        </Card>
      ) : (
        <>
          {can.view_reports ? (
            <SourceReport />
          ) : (
            <Card className="p-5 text-sm text-slate-600">You need the “View analytics and reports” permission to see the source report.</Card>
          )}
          {can.manage_sources && <ManageSources />}
        </>
      )}
    </div>
  )
}

function SourceReport() {
  const [params, setParams] = useSearchParams()
  const range = params.get('range') ?? ''
  const from = range ? daysAgo(Number(range)) : undefined
  const report = useApiData(() => leadService.sourceReport({ from }), `source-report:${range}`)
  const r = report.data

  return (
    <>
      <div className="flex items-center justify-end">
        <label className="flex items-center gap-2 text-sm text-slate-500">
          Period
          <select
            value={range}
            onChange={(e) => setParams(e.target.value ? { range: e.target.value } : {}, { replace: true })}
            className={selectClass}
          >
            {RANGES.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </select>
        </label>
      </div>

      {report.error ? (
        <Card>
          <ErrorBlock message={report.error} onRetry={() => void report.reload()} />
        </Card>
      ) : !r ? (
        <Card>
          <LoadingBlock label="Building report…" />
        </Card>
      ) : (
        <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat label="Leads" value={formatNumber(r.totals.total)} />
            <Stat label="Converted" value={formatNumber(r.totals.converted)} />
            <Stat label="Conversion rate" value={`${r.totals.conversion_rate}%`} />
            <Stat label="Converted value" value={formatMoney(r.totals.converted_value)} />
          </div>

          <Card>
            <CardHeader title="Leads by source" description="Conversion rate = converted ÷ all leads from that source in this period." />
            {r.totals.total === 0 ? (
              <EmptyBlock title="No leads in this period" description="Leads you add will show up here by source." />
            ) : (
              <SourceTable report={r} rangeFrom={from} />
            )}
          </Card>

          <div className="grid gap-6 lg:grid-cols-3">
            <UtmCard title="UTM source" rows={r.utm.sources} param="utm_source" />
            <UtmCard title="UTM medium" rows={r.utm.mediums} param="utm_medium" />
            <UtmCard title="UTM campaign" rows={r.utm.campaigns} param="utm_campaign" />
          </div>
        </>
      )}
    </>
  )
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <Card className="p-4">
      <p className="text-xs font-medium text-slate-500">{label}</p>
      <p className="mt-1 text-xl font-semibold text-slate-900 tabular-nums">{value}</p>
    </Card>
  )
}

function SourceTable({ report, rangeFrom }: { report: LeadSourceReport; rangeFrom?: string }) {
  const rows = [
    ...report.data.filter((s) => s.total > 0 || s.is_active),
    ...(report.unattributed.total > 0 ? [{ ...report.unattributed, id: 0, name: 'No source', type: null, is_system: false, is_active: true }] : []),
  ]
  const max = Math.max(1, ...rows.map((r) => r.total))
  const link = (id: number) => {
    const q = new URLSearchParams({ source: id === 0 ? 'none' : String(id) })
    if (rangeFrom) q.set('created_from', rangeFrom)
    return `/leads?${q.toString()}`
  }

  return (
    <div className="overflow-x-auto">
      <table className="min-w-full divide-y divide-slate-100 text-sm">
        <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
          <tr>
            <th className="px-3 py-3 sm:px-5">Source</th>
            <th className="px-3 py-3 text-right sm:px-5">Leads</th>
            <th className="hidden px-3 py-3 text-right sm:table-cell sm:px-5">Open</th>
            <th className="px-3 py-3 text-right sm:px-5">Converted</th>
            <th className="hidden px-3 py-3 text-right sm:table-cell sm:px-5">Lost</th>
            <th className="px-3 py-3 text-right sm:px-5">Conv. rate</th>
            <th className="hidden px-3 py-3 text-right md:table-cell md:px-5">Value</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((s) => (
            <tr key={s.id} className="hover:bg-slate-50">
              <td className="px-3 py-3 sm:px-5">
                <Link to={link(s.id)} className="font-medium text-slate-900 hover:text-brand-700">
                  {s.name}
                </Link>
                {!s.is_active && <span className="ml-1.5 text-xs text-slate-400">(inactive)</span>}
                <div className="mt-1.5 h-1.5 w-full max-w-48 rounded-full bg-slate-100" aria-hidden="true">
                  <div className="h-1.5 rounded-full bg-brand-500" style={{ width: `${(s.total / max) * 100}%` }} />
                </div>
              </td>
              <td className="px-3 py-3 text-right font-semibold text-slate-900 tabular-nums sm:px-5">{formatNumber(s.total)}</td>
              <td className="hidden px-3 py-3 text-right text-slate-600 tabular-nums sm:table-cell sm:px-5">{formatNumber(s.open)}</td>
              <td className="px-3 py-3 text-right text-emerald-700 tabular-nums sm:px-5">{formatNumber(s.converted)}</td>
              <td className="hidden px-3 py-3 text-right text-rose-600 tabular-nums sm:table-cell sm:px-5">{formatNumber(s.lost)}</td>
              <td className="px-3 py-3 text-right sm:px-5">
                <RateBadge rate={s.conversion_rate} total={s.total} />
              </td>
              <td className="hidden px-3 py-3 text-right text-slate-700 tabular-nums md:table-cell md:px-5">{s.converted_value ? formatMoney(s.converted_value) : '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

function RateBadge({ rate, total }: { rate: number; total: number }) {
  if (total === 0) return <span className="text-slate-400">—</span>
  const tone = rate >= 30 ? 'bg-emerald-50 text-emerald-700' : rate >= 10 ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'
  return <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-medium tabular-nums ${tone}`}>{rate}%</span>
}

function UtmCard({ title, rows, param }: { title: string; rows: (SourceMetrics & { value: string })[]; param: string }) {
  return (
    <Card>
      <CardHeader title={title} description="Top 10 by leads" />
      {rows.length === 0 ? (
        <p className="px-5 py-6 text-sm text-slate-500">No UTM data yet.</p>
      ) : (
        <ul className="divide-y divide-slate-100 text-sm">
          {rows.map((u) => (
            <li key={u.value} className="flex items-center justify-between gap-3 px-5 py-2.5">
              <Link to={`/leads?${param}=${encodeURIComponent(u.value)}`} className="min-w-0 truncate text-slate-800 hover:text-brand-700">
                {u.value}
              </Link>
              <span className="flex shrink-0 items-center gap-2">
                <span className="text-slate-900 tabular-nums">{formatNumber(u.total)}</span>
                <RateBadge rate={u.conversion_rate} total={u.total} />
              </span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}

/** Default (system) sources: rename / on-off। Custom: बनाओ, rename, on-off, delete (बिना leads) */
function ManageSources() {
  const sources = useApiData(() => leadService.sources(true), 'lead-sources-all')
  const [editing, setEditing] = useState<LeadSource | 'new' | null>(null)
  const [deleting, setDeleting] = useState<LeadSource | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)
  const [busyId, setBusyId] = useState<number | null>(null)

  async function toggle(s: LeadSource) {
    setBusyId(s.id)
    setNotice(null)
    try {
      await leadService.updateSource(s.id, { is_active: !s.is_active })
      setNotice({ tone: 'success', text: `${s.name} ${s.is_active ? 'deactivated — it is hidden from the lead form' : 'activated'}.` })
      await sources.reload()
    } catch (e) {
      setNotice({ tone: 'error', text: getErrorMessage(e) })
    } finally {
      setBusyId(null)
    }
  }

  return (
    <Card>
      <CardHeader
        title="Manage sources"
        description="Default sources can be renamed or switched off. Add your own for events, referrals or partners."
        actions={
          <button type="button" onClick={() => setEditing('new')} className={`${buttonClass('primary')} shrink-0`}>
            <PlusIcon className="size-4" /> Add source
          </button>
        }
      />
      {notice && (
        <div className="px-5 pt-4">
          <Notice tone={notice.tone}>{notice.text}</Notice>
        </div>
      )}
      {sources.error ? (
        <ErrorBlock message={sources.error} onRetry={() => void sources.reload()} />
      ) : !sources.data ? (
        <LoadingBlock label="Loading sources…" />
      ) : (
        <ul className="divide-y divide-slate-100">
          {sources.data.map((s) => (
            <li key={s.id} className="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
              <div className="min-w-0">
                <p className={`flex flex-wrap items-center gap-2 text-sm font-medium ${s.is_active ? 'text-slate-900' : 'text-slate-400'}`}>
                  {s.name}
                  {s.is_system ? (
                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-normal text-slate-600">Default</span>
                  ) : (
                    <span className="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-normal text-brand-700">Custom</span>
                  )}
                  {!s.is_active && <span className="text-xs font-normal">Inactive</span>}
                </p>
                <p className="text-xs text-slate-500">
                  {sourceTypeLabel(s.type)} · {formatNumber(s.leads_count ?? 0)} {s.leads_count === 1 ? 'lead' : 'leads'}
                </p>
              </div>
              <div className="flex items-center gap-1">
                <button
                  type="button"
                  role="switch"
                  aria-checked={Boolean(s.is_active)}
                  aria-label={`${s.is_active ? 'Deactivate' : 'Activate'} ${s.name}`}
                  disabled={busyId === s.id}
                  onClick={() => void toggle(s)}
                  className={`relative mr-2 inline-flex h-5 w-9 shrink-0 items-center rounded-full transition ${s.is_active ? 'bg-brand-600' : 'bg-slate-300'} disabled:opacity-50`}
                >
                  <span className={`inline-block size-4 rounded-full bg-white shadow transition ${s.is_active ? 'translate-x-4.5' : 'translate-x-0.5'}`} />
                </button>
                <button type="button" onClick={() => setEditing(s)} className="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label={`Edit ${s.name}`}>
                  <PencilIcon className="size-4" />
                </button>
                {s.is_system && <span className="size-7" aria-hidden="true" />}
                {!s.is_system && (
                  <button
                    type="button"
                    onClick={() => setDeleting(s)}
                    disabled={(s.leads_count ?? 0) > 0}
                    title={(s.leads_count ?? 0) > 0 ? 'Sources with leads cannot be deleted — deactivate instead' : undefined}
                    className="rounded-md p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent disabled:hover:text-slate-400"
                    aria-label={`Delete ${s.name}`}
                  >
                    <TrashIcon className="size-4" />
                  </button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

      {editing && (
        <SourceFormModal
          source={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(saved, created) => {
            setEditing(null)
            setNotice({ tone: 'success', text: created ? `${saved.name} was added.` : 'Source updated.' })
            void sources.reload()
          }}
        />
      )}
      {deleting && (
        <DeleteSourceModal
          source={deleting}
          onClose={() => setDeleting(null)}
          onDeleted={() => {
            setDeleting(null)
            setNotice({ tone: 'success', text: 'Source deleted.' })
            void sources.reload()
          }}
        />
      )}
    </Card>
  )
}

function SourceFormModal({ source, onClose, onSaved }: { source: LeadSource | null; onClose: () => void; onSaved: (s: LeadSource, created: boolean) => void }) {
  const [name, setName] = useState(source?.name ?? '')
  const [type, setType] = useState<LeadSourceType>(source?.type ?? 'other')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (name.trim().length < 2) {
      setErrors({ name: 'Enter a name of at least 2 characters.' })
      return
    }
    setSaving(true)
    setErrors({})
    setFormError(null)
    try {
      const input = source?.is_system ? { name: name.trim() } : { name: name.trim(), type }
      const saved = source ? await leadService.updateSource(source.id, input) : await leadService.createSource(input)
      onSaved(saved, !source)
    } catch (e) {
      const fieldErrors = getValidationErrors(e)
      if (fieldErrors) setErrors(fieldErrors)
      else setFormError(getErrorMessage(e))
      setSaving(false)
    }
  }

  return (
    <Modal title={source ? 'Edit source' : 'Add lead source'} open onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        {formError && <Notice tone="error">{formError}</Notice>}
        <FormField id="source-name" label="Name *" error={errors.name}>
          <input
            id="source-name"
            value={name}
            onChange={(e) => setName(e.target.value)}
            maxLength={100}
            autoComplete="off"
            placeholder="e.g. Trade fair, Referral, JustDial"
            aria-invalid={Boolean(errors.name)}
            className={inputClass(Boolean(errors.name))}
          />
        </FormField>
        <FormField id="source-type" label="Channel" error={errors.type} hint={source?.is_system ? 'The channel of a default source cannot be changed.' : 'Used to group and show an icon for this source.'}>
          <select id="source-type" value={type} disabled={source?.is_system} onChange={(e) => setType(e.target.value as LeadSourceType)} className={`${selectClass} w-full`}>
            {SOURCE_TYPES.map((t) => (
              <option key={t.value} value={t.value}>
                {t.label}
              </option>
            ))}
          </select>
        </FormField>
        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={buttonClass('primary')}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {source ? 'Save' : 'Add source'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

function DeleteSourceModal({ source, onClose, onDeleted }: { source: LeadSource; onClose: () => void; onDeleted: () => void }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setBusy(true)
    setError(null)
    try {
      await leadService.deleteSource(source.id)
      onDeleted()
    } catch (e) {
      setError(getErrorMessage(e))
      setBusy(false)
    }
  }

  return (
    <Modal title="Delete source?" open onClose={onClose}>
      <div className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        <p className="text-sm text-slate-600">
          <span className="font-medium text-slate-900">{source.name}</span> will be removed. It has no leads, so no data is lost.
        </p>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={buttonClass('secondary')}>
            Cancel
          </button>
          <button type="button" onClick={() => void confirm()} disabled={busy} className={buttonClass('danger')}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Delete source
          </button>
        </div>
      </div>
    </Modal>
  )
}
