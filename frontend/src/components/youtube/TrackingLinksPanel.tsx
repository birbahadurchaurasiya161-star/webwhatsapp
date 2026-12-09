import { useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { CopyIcon, PencilIcon, PlusIcon, SearchIcon, SpinnerIcon, TrashIcon } from '@/components/icons'
import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, Modal } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { copyText } from '@/lib/clipboard'
import { formatDate, formatDateTime, formatNumber } from '@/lib/format'
import { inputClass } from '@/lib/formStyles'
import { buttonClass, selectClass } from '@/lib/uiStyles'
import { youtubeService } from '@/services/youtubeService'
import type { TrackingLink, TrackingLinkDetail, TrackingLinkInput } from '@/types/youtube'

const PLACEMENTS: Record<string, string> = {
  description: 'Video description',
  pinned_comment: 'Pinned comment',
  shorts: 'Shorts',
  community: 'Community post',
  end_screen: 'End screen / card',
  channel_banner: 'Channel banner / about',
  ads: 'YouTube ad',
  other: 'Other',
}

/** Tracking links: video description में लगाने वाला छोटा link → clicks → website form → lead */
export function TrackingLinksPanel({ canManage, onNotice }: { canManage: boolean; onNotice: (tone: 'success' | 'error', text: string) => void }) {
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const links = useApiData(() => youtubeService.links(query), `yt-links-${query}`)
  const campaigns = useApiData(() => youtubeService.campaigns(), `yt-campaigns-${links.data?.length ?? 0}`)
  const [editing, setEditing] = useState<TrackingLink | 'new' | null>(null)
  const [viewing, setViewing] = useState<TrackingLink | null>(null)
  const [deleting, setDeleting] = useState<TrackingLink | null>(null)
  const [busy, setBusy] = useState(false)

  async function remove() {
    if (!deleting) return
    setBusy(true)
    try {
      onNotice('success', await youtubeService.deleteLink(deleting.id))
      setDeleting(null)
      links.reload()
      campaigns.reload()
    } catch (e) {
      onNotice('error', getErrorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader
          title="Tracking links"
          description="Put a short link in your video description or pinned comment. Every click is counted, and leads who fill your website form are linked to the video."
          actions={
            canManage && (
              <button type="button" className={buttonClass('primary')} onClick={() => setEditing('new')}>
                <PlusIcon className="size-4" />
                New link
              </button>
            )
          }
        />
        <form
          className="flex gap-2 border-b border-slate-100 px-5 py-3"
          onSubmit={(e) => {
            e.preventDefault()
            setQuery(search.trim())
          }}
        >
          <div className="relative flex-1">
            <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
            <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search by name, video or campaign" className={`${inputClass(false)} pl-9`} aria-label="Search links" />
          </div>
          <button type="submit" className={buttonClass('secondary')}>
            Search
          </button>
        </form>
        {links.loading && !links.data ? (
          <LoadingBlock />
        ) : links.error ? (
          <ErrorBlock message={links.error} onRetry={links.reload} />
        ) : !links.data?.length ? (
          <EmptyBlock title={query ? 'No links match your search' : 'No tracking links yet'} description={canManage ? 'Create one for each video or campaign you want to measure.' : undefined} />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-5 py-3 whitespace-nowrap">Link</th>
                  <th className="px-3 py-3 whitespace-nowrap">Video / campaign</th>
                  <th className="px-3 py-3 text-right whitespace-nowrap">Clicks</th>
                  <th className="px-3 py-3 text-right whitespace-nowrap">Leads</th>
                  <th className="px-3 py-3 text-right whitespace-nowrap">Conv.</th>
                  <th className="px-5 py-3" />
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {links.data.map((l) => (
                  <tr key={l.id} className={l.is_active ? '' : 'opacity-60'}>
                    <td className="px-5 py-3">
                      <button type="button" onClick={() => setViewing(l)} className="font-medium text-slate-900 hover:underline">
                        {l.name}
                      </button>
                      {!l.is_active && <span className="ml-2 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">Paused</span>}
                      <div className="mt-0.5 flex items-center gap-1 text-xs text-slate-500">
                        <span className="truncate font-mono">{l.short_url}</span>
                        <button type="button" onClick={() => copyText(l.short_url, (m, ok) => onNotice(ok ? 'success' : 'error', m))} className="rounded p-0.5 hover:bg-slate-100" title="Copy link" aria-label={`Copy link ${l.name}`}>
                          <CopyIcon className="size-3.5" />
                        </button>
                      </div>
                    </td>
                    <td className="max-w-64 px-3 py-3">
                      {l.video_url ? (
                        <a href={l.video_url} target="_blank" rel="noreferrer" className="block truncate text-slate-700 hover:underline">
                          {l.video_title || l.youtube_video_id}
                        </a>
                      ) : (
                        <span className="text-slate-400">No video</span>
                      )}
                      <span className="text-xs text-slate-500">
                        {l.utm_campaign ?? 'no campaign'} · {PLACEMENTS[l.placement] ?? l.placement}
                      </span>
                    </td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(l.clicks_count)}</td>
                    <td className="px-3 py-3 text-right font-medium tabular-nums">{formatNumber(l.leads_count)}</td>
                    <td className="px-3 py-3 text-right text-slate-600 tabular-nums">{l.conversion_rate}%</td>
                    <td className="px-5 py-3 text-right whitespace-nowrap">
                      {canManage && (
                        <>
                          <button type="button" onClick={() => setEditing(l)} className="rounded p-1.5 text-slate-500 hover:bg-slate-100" aria-label={`Edit ${l.name}`}>
                            <PencilIcon className="size-4" />
                          </button>
                          <button type="button" onClick={() => setDeleting(l)} className="rounded p-1.5 text-slate-500 hover:bg-rose-50 hover:text-rose-600" aria-label={`Delete ${l.name}`}>
                            <TrashIcon className="size-4" />
                          </button>
                        </>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {campaigns.data && campaigns.data.length > 0 && (
        <Card>
          <CardHeader title="Campaign performance" description="Clicks and leads across all links in each campaign (utm_campaign)." />
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium tracking-wide text-slate-500 uppercase">
                <tr>
                  <th className="px-5 py-3">Campaign</th>
                  <th className="px-3 py-3 text-right">Links</th>
                  <th className="px-3 py-3 text-right">Clicks</th>
                  <th className="px-3 py-3 text-right">Leads</th>
                  <th className="px-5 py-3 text-right">Conversion</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {campaigns.data.map((c) => (
                  <tr key={c.campaign}>
                    <td className="px-5 py-3 font-medium text-slate-800">{c.campaign}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{c.links}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(c.clicks)}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(c.leads)}</td>
                    <td className="px-5 py-3 text-right tabular-nums">{c.conversion_rate}%</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {editing && (
        <LinkFormModal
          link={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(msg) => {
            setEditing(null)
            onNotice('success', msg)
            links.reload()
            campaigns.reload()
          }}
        />
      )}
      {viewing && <LinkDetailModal link={viewing} onClose={() => setViewing(null)} />}
      <Modal title="Delete tracking link?" open={deleting !== null} onClose={() => setDeleting(null)}>
        <p className="text-sm text-slate-600">
          “{deleting?.name}” will stop counting clicks and the short link will stop working. Leads it already brought in are kept.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={() => setDeleting(null)}>
            Cancel
          </button>
          <button type="button" className={buttonClass('danger')} onClick={remove} disabled={busy}>
            {busy && <SpinnerIcon className="size-4 animate-spin" />}
            Delete link
          </button>
        </div>
      </Modal>
    </div>
  )
}

function LinkFormModal({ link, onClose, onSaved }: { link: TrackingLink | null; onClose: () => void; onSaved: (message: string) => void }) {
  const [form, setForm] = useState<TrackingLinkInput>({
    name: link?.name ?? '',
    destination_url: link?.destination_url ?? '',
    video: link?.video_url ?? '',
    video_title: link?.video_title ?? '',
    placement: link?.placement ?? 'description',
    utm_medium: link?.utm_medium ?? 'video',
    utm_campaign: link?.utm_campaign ?? '',
    utm_content: link?.utm_content ?? '',
    is_active: link?.is_active ?? true,
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)
  const set = (k: keyof TrackingLinkInput, v: string | boolean) => setForm((f) => ({ ...f, [k]: v }))

  async function submit(e: FormEvent) {
    e.preventDefault()
    setSaving(true)
    setErrors({})
    setError(null)
    try {
      const res = await youtubeService.saveLink({ ...form, video: form.video || null, utm_campaign: form.utm_campaign || null, utm_content: form.utm_content || null }, link?.id)
      onSaved(res.message)
    } catch (err) {
      const bag = (err as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data?.errors
      if (bag) setErrors(Object.fromEntries(Object.entries(bag).map(([k, v]) => [k, v[0]])))
      else setError(getErrorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  const field = (key: keyof TrackingLinkInput, label: string, props: { placeholder?: string; hint?: string; required?: boolean } = {}) => (
    <div>
      <label htmlFor={`tl-${key}`} className="block text-sm font-medium text-slate-700">
        {label}
      </label>
      <input
        id={`tl-${key}`}
        value={String(form[key] ?? '')}
        onChange={(e) => set(key, e.target.value)}
        placeholder={props.placeholder}
        required={props.required}
        className={`${inputClass(Boolean(errors[key]))} mt-1`}
      />
      {errors[key] ? <p className="mt-1 text-xs text-red-600">{errors[key]}</p> : props.hint && <p className="mt-1 text-xs text-slate-500">{props.hint}</p>}
    </div>
  )

  return (
    <Modal title={link ? 'Edit tracking link' : 'New tracking link'} open onClose={onClose} wide>
      <form onSubmit={submit} className="space-y-4">
        {error && <p className="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{error}</p>}
        <div className="grid gap-4 sm:grid-cols-2">
          {field('name', 'Link name', { placeholder: 'Kitchen tour – description', required: true })}
          {field('destination_url', 'Website page (with your lead form)', { placeholder: 'https://yourwebsite.com/contact', required: true })}
          {field('video', 'YouTube video link or ID (optional)', { placeholder: 'https://youtu.be/…' })}
          {field('video_title', 'Video title (optional)', { placeholder: 'Shown in reports' })}
          <div>
            <label htmlFor="tl-placement" className="block text-sm font-medium text-slate-700">
              Where you will post it
            </label>
            <select id="tl-placement" className={`${selectClass} mt-1`} value={form.placement} onChange={(e) => set('placement', e.target.value)}>
              {Object.entries(PLACEMENTS).map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
          </div>
          {field('utm_campaign', 'Campaign (utm_campaign)', { placeholder: 'diwali-sale', hint: 'Group several videos under one campaign.' })}
          {field('utm_medium', 'Medium (utm_medium)', { placeholder: 'video' })}
          {field('utm_content', 'Content (utm_content)', { placeholder: 'Defaults to the video ID' })}
        </div>
        <p className="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
          utm_source is always <span className="font-mono">youtube</span>. YouTube never shares who clicked — a lead is created only when the visitor fills your website form.
        </p>
        {link && (
          <label className="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" checked={form.is_active} onChange={(e) => set('is_active', e.target.checked)} className="size-4 rounded border-slate-300" />
            Count clicks for this link (when paused, the link still redirects)
          </label>
        )}
        <div className="flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={onClose}>
            Cancel
          </button>
          <button type="submit" className={buttonClass('primary')} disabled={saving}>
            {saving && <SpinnerIcon className="size-4 animate-spin" />}
            {link ? 'Save changes' : 'Create link'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

function LinkDetailModal({ link, onClose }: { link: TrackingLink; onClose: () => void }) {
  const { data, error, loading } = useApiData<TrackingLinkDetail>(() => youtubeService.link(link.id), `yt-link-${link.id}`)
  const max = Math.max(1, ...(data?.daily ?? []).map((d) => d.clicks))

  return (
    <Modal title={link.name} open onClose={onClose} wide>
      {loading && !data ? (
        <LoadingBlock />
      ) : error || !data ? (
        <ErrorBlock message={error ?? 'Could not load link.'} />
      ) : (
        <div className="space-y-5 text-sm">
          <dl className="grid grid-cols-3 gap-3">
            {[
              ['Clicks', formatNumber(data.clicks_count)],
              ['Leads', formatNumber(data.leads_count)],
              ['Mobile', `${data.mobile_share}%`],
            ].map(([k, v]) => (
              <div key={k} className="rounded-lg bg-slate-50 px-4 py-3">
                <dt className="text-xs text-slate-500">{k}</dt>
                <dd className="mt-1 text-lg font-semibold text-slate-900">{v}</dd>
              </div>
            ))}
          </dl>
          <div>
            <h3 className="font-medium text-slate-700">Clicks – last 30 days</h3>
            <div className="mt-2 flex h-20 items-end gap-px">
              {data.daily.map((d) => (
                <div key={d.date} title={`${formatDate(d.date)}: ${d.clicks}`} className="flex-1 rounded-t bg-red-400" style={{ height: `${Math.max(2, (d.clicks / max) * 80)}px` }} />
              ))}
            </div>
          </div>
          <div>
            <h3 className="font-medium text-slate-700">Final URL visitors land on</h3>
            <p className="mt-1 rounded bg-slate-50 px-3 py-2 font-mono text-xs break-all text-slate-600">{data.final_url}&amp;ytc=…</p>
          </div>
          <div>
            <h3 className="font-medium text-slate-700">Leads from this link</h3>
            {data.leads.length === 0 ? (
              <p className="mt-1 text-slate-500">No leads yet. Make sure your website page has the CRM form code (see “Website forms”).</p>
            ) : (
              <ul className="mt-2 divide-y divide-slate-100">
                {data.leads.map((l) => (
                  <li key={l.id} className="flex justify-between py-2">
                    <Link to={`/leads/${l.id}`} className="font-medium text-brand-700 hover:underline">
                      {l.name || 'Unnamed lead'}
                    </Link>
                    <span className="text-slate-500">{formatDateTime(l.created_at)}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </Modal>
  )
}
