import { useState } from 'react'
import { useLocation } from 'react-router'
import { AlertIcon, GlobeIcon, LinkIcon, RefreshIcon, SpinnerIcon, TargetIcon, YouTubeIcon } from '@/components/icons'
import { TrackingLinksPanel } from '@/components/youtube/TrackingLinksPanel'
import { WebsiteFormsPanel } from '@/components/youtube/WebsiteFormsPanel'
import { YouTubeAnalyticsPanel } from '@/components/youtube/YouTubeAnalyticsPanel'
import { Card, ErrorBlock, LoadingBlock, Modal, Notice, PageHeader, StatCard } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { formatDateTime, formatNumber } from '@/lib/format'
import { buttonClass } from '@/lib/uiStyles'
import { youtubeService } from '@/services/youtubeService'
import type { YouTubeChannel, YouTubeResult } from '@/types/youtube'

type Tab = 'overview' | 'links' | 'forms'

const PERMISSION_HELP: Record<string, string> = {
  'https://www.googleapis.com/auth/youtube.readonly': 'View your YouTube channel name, videos and public counts',
  'https://www.googleapis.com/auth/yt-analytics.readonly': 'View YouTube Analytics reports (views, watch time, traffic sources)',
}

/**
 * /youtube — YouTube lead tracking।
 * Channel analytics (official API, aggregate) + tracking links + website forms → attributed leads।
 * YouTube किसी viewer की personal जानकारी नहीं देता — यह page भी ऐसा दावा नहीं करता।
 */
export function YouTubePage() {
  const location = useLocation()
  const { data, error, loading, reload, setData } = useApiData(() => youtubeService.overview(), 'youtube-overview')
  const [tab, setTab] = useState<Tab>('overview')
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(() => {
    const text = (location.state as { notice?: string } | null)?.notice
    return text ? { tone: 'success', text } : null
  })
  const [busy, setBusy] = useState<string | null>(null)
  const [disconnecting, setDisconnecting] = useState<YouTubeChannel | null>(null)
  const [selected, setSelected] = useState<number | null>(null)

  const overview = data?.data
  const abilities = data?.abilities
  const channel = overview?.channels.find((c) => c.id === selected) ?? overview?.channels[0] ?? null
  const onNotice = (tone: 'success' | 'error', text: string) => setNotice({ tone, text })
  // Links / forms बदले → ऊपर के आँकड़े भी ताज़ा
  const onPanelNotice = (tone: 'success' | 'error', text: string) => {
    onNotice(tone, text)
    if (tone === 'success' && text !== 'Copied to clipboard.') reload()
  }

  async function connect() {
    setBusy('connect')
    try {
      window.location.assign(await youtubeService.connectUrl())
    } catch (e) {
      onNotice('error', getErrorMessage(e))
      setBusy(null)
    }
  }

  async function run(key: string, action: () => Promise<YouTubeResult>) {
    setBusy(key)
    try {
      const res = await action()
      setData((d) => (d ? { ...d, data: res.data } : d))
      onNotice('success', res.message)
      setDisconnecting(null)
    } catch (e) {
      onNotice('error', getErrorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  const connectButton = (label: string, variant: 'primary' | 'secondary' = 'primary') =>
    abilities?.connect && (
      <button type="button" className={buttonClass(variant)} onClick={connect} disabled={busy === 'connect' || !overview?.configured}>
        {busy === 'connect' ? <SpinnerIcon className="size-4 animate-spin" /> : <YouTubeIcon className="size-4" />}
        {label}
      </button>
    )

  return (
    <div className="space-y-6">
      <PageHeader
        title="YouTube lead tracking"
        description="See how your videos perform and which videos bring real leads — through tracking links and your website form."
        actions={overview && overview.channels.length > 0 ? connectButton('Add channel', 'secondary') : undefined}
      />
      {notice && <Notice tone={notice.tone}>{notice.text}</Notice>}

      {loading && !overview ? (
        <LoadingBlock label="Loading YouTube…" />
      ) : error || !overview ? (
        <ErrorBlock message={error ?? 'Could not load YouTube tracking.'} onRetry={reload} />
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Tracking links" value={overview.summary.links} icon={LinkIcon} tone="slate" />
            <StatCard label="Link clicks (30 days)" value={overview.summary.clicks_30d} icon={TargetIcon} tone="amber" />
            <StatCard label="YouTube leads (30 days)" value={overview.summary.leads_30d} icon={YouTubeIcon} tone="rose" />
            <StatCard label="Website forms" value={overview.summary.forms} icon={GlobeIcon} tone="blue" />
          </div>

          <div className="flex gap-1 border-b border-slate-200" role="tablist">
            {(
              [
                ['overview', 'Channel & analytics'],
                ['links', 'Tracking links'],
                ['forms', 'Website forms'],
              ] as const
            ).map(([key, label]) => (
              <button
                key={key}
                type="button"
                role="tab"
                aria-selected={tab === key}
                onClick={() => setTab(key)}
                className={`-mb-px border-b-2 px-4 py-2.5 text-sm font-medium whitespace-nowrap ${tab === key ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'}`}
              >
                {label}
              </button>
            ))}
          </div>

          {tab === 'overview' && (
            <div className="space-y-6">
              {overview.channels.length === 0 ? (
                <Card className="p-6">
                  <div className="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
                    <div className="max-w-2xl">
                      <h2 className="text-base font-semibold text-slate-900">Connect your YouTube channel (optional)</h2>
                      <p className="mt-1 text-sm text-slate-600">
                        Sign in with Google to see views, watch time, subscribers and traffic sources here. Access is <strong>read-only</strong> — we can never upload, edit or delete anything.
                      </p>
                      <ul className="mt-3 space-y-1 text-sm text-slate-600">
                        {overview.required_permissions.map((p) => (
                          <li key={p}>• {PERMISSION_HELP[p] ?? p}</li>
                        ))}
                      </ul>
                      <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        YouTube does not share the names, phone numbers or emails of viewers, commenters or subscribers. Leads come only from people who click your tracking link and fill your website form.
                      </p>
                      {!overview.configured && <p className="mt-3 text-sm text-rose-700">YouTube sign-in is not set up on this platform yet. Tracking links and website forms still work.</p>}
                    </div>
                    <div className="shrink-0">{connectButton('Connect YouTube')}</div>
                  </div>
                </Card>
              ) : (
                <>
                  <div className="grid gap-4 lg:grid-cols-2">
                    {overview.channels.map((c) => (
                      <Card key={c.id} className={`p-5 ${channel?.id === c.id && overview.channels.length > 1 ? 'ring-2 ring-red-200' : ''}`}>
                        <div className="flex items-start gap-3">
                          {c.thumbnail_url ? <img src={c.thumbnail_url} alt="" className="size-11 rounded-full" /> : <YouTubeIcon className="size-11 text-red-500" />}
                          <div className="min-w-0 flex-1">
                            <button type="button" onClick={() => setSelected(c.id)} className="truncate text-left font-semibold text-slate-900 hover:underline">
                              {c.title}
                            </button>
                            <p className="text-xs text-slate-500">
                              {c.custom_url ?? c.channel_id} · connected by {c.connected_by ?? 'a teammate'}
                            </p>
                          </div>
                          {c.status === 'error' ? (
                            <span className="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-200">Needs reconnect</span>
                          ) : (
                            <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200">Connected</span>
                          )}
                        </div>
                        {c.status === 'error' && (
                          <p className="mt-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            <AlertIcon className="mt-0.5 size-4 shrink-0" />
                            {c.last_error}
                          </p>
                        )}
                        <dl className="mt-4 grid grid-cols-3 gap-2 text-center">
                          {[
                            ['Subscribers', c.statistics ? (c.statistics.subscribers === null ? 'Hidden' : formatNumber(c.statistics.subscribers)) : '—'],
                            ['Total views', c.statistics ? formatNumber(c.statistics.views) : '—'],
                            ['Videos', c.statistics ? formatNumber(c.statistics.videos) : '—'],
                          ].map(([k, v]) => (
                            <div key={k} className="rounded-lg bg-slate-50 py-2">
                              <dt className="text-xs text-slate-500">{k}</dt>
                              <dd className="text-base font-semibold text-slate-900">{v}</dd>
                            </div>
                          ))}
                        </dl>
                        <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
                          <span className="text-xs text-slate-400">Updated {c.stats_synced_at ? formatDateTime(c.stats_synced_at) : 'never'}</span>
                          {abilities?.connect && (
                            <div className="flex gap-2">
                              {c.status === 'error' ? (
                                connectButton('Reconnect')
                              ) : (
                                <button type="button" className={buttonClass('secondary')} onClick={() => run(`sync-${c.id}`, () => youtubeService.sync(c.id))} disabled={busy !== null}>
                                  {busy === `sync-${c.id}` ? <SpinnerIcon className="size-4 animate-spin" /> : <RefreshIcon className="size-4" />}
                                  Refresh
                                </button>
                              )}
                              <button type="button" className={buttonClass('secondary')} onClick={() => setDisconnecting(c)}>
                                Disconnect
                              </button>
                            </div>
                          )}
                        </div>
                      </Card>
                    ))}
                  </div>
                  {channel && channel.status === 'active' && <YouTubeAnalyticsPanel key={channel.id} channel={channel} />}
                </>
              )}
              <p className="text-xs text-slate-500">
                YouTube API usage today: {overview.quota.used} / {overview.quota.limit} units for this workspace (resets {formatDateTime(overview.quota.resets_at)}). Analytics are cached to stay within Google’s limits.
              </p>
            </div>
          )}
          {tab === 'links' && <TrackingLinksPanel canManage={Boolean(abilities?.manage_links)} onNotice={onPanelNotice} />}
          {tab === 'forms' && <WebsiteFormsPanel canManage={Boolean(abilities?.manage_links)} onNotice={onPanelNotice} />}
        </>
      )}

      <Modal title="Disconnect YouTube channel?" open={disconnecting !== null} onClose={() => setDisconnecting(null)}>
        <p className="text-sm text-slate-600">
          We will revoke Google access for “{disconnecting?.title}” and delete its saved YouTube data. Tracking links, website forms and leads keep working.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className={buttonClass('secondary')} onClick={() => setDisconnecting(null)}>
            Cancel
          </button>
          <button
            type="button"
            className={buttonClass('danger')}
            disabled={busy !== null}
            onClick={() => disconnecting && run(`disconnect-${disconnecting.id}`, () => youtubeService.disconnect(disconnecting.id))}
          >
            {busy?.startsWith('disconnect') && <SpinnerIcon className="size-4 animate-spin" />}
            Disconnect
          </button>
        </div>
      </Modal>
    </div>
  )
}
