import { useState } from 'react'
import { AlertIcon, RefreshIcon, SpinnerIcon } from '@/components/icons'
import { Card, CardHeader, EmptyBlock, LoadingBlock } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { getErrorMessage } from '@/lib/api'
import { formatDate, formatDateTime, formatNumber } from '@/lib/format'
import { selectClass } from '@/lib/uiStyles'
import { youtubeService } from '@/services/youtubeService'
import type { YouTubeAnalytics, YouTubeChannel } from '@/types/youtube'

const TRAFFIC_LABELS: Record<string, string> = {
  YT_SEARCH: 'YouTube search',
  SUBSCRIBER: 'Subscribers / browse',
  RELATED_VIDEO: 'Suggested videos',
  EXT_URL: 'External websites',
  YT_CHANNEL: 'Channel pages',
  YT_OTHER_PAGE: 'Other YouTube pages',
  PLAYLIST: 'Playlists',
  SHORTS: 'Shorts feed',
  NOTIFICATION: 'Notifications',
  NO_LINK_OTHER: 'Direct / unknown',
  END_SCREEN: 'End screens',
  ADVERTISING: 'YouTube ads',
  HASHTAGS: 'Hashtags',
}

function duration(seconds: number): string {
  const m = Math.floor(seconds / 60)
  return `${m}:${String(seconds % 60).padStart(2, '0')}`
}

/** YouTube Analytics — सिर्फ़ aggregate आँकड़े (किसी viewer की पहचान नहीं); Google data 2–3 दिन देर से। */
export function YouTubeAnalyticsPanel({ channel }: { channel: YouTubeChannel }) {
  const [days, setDays] = useState(28)
  const [refreshing, setRefreshing] = useState(false)
  const [refreshError, setRefreshError] = useState<string | null>(null)
  const { data, error, loading, setData } = useApiData<YouTubeAnalytics>(() => youtubeService.analytics(channel.id, days), `yt-analytics-${channel.id}-${days}`)

  async function refresh() {
    setRefreshing(true)
    setRefreshError(null)
    try {
      setData(await youtubeService.analytics(channel.id, days, true))
    } catch (e) {
      setRefreshError(getErrorMessage(e))
    } finally {
      setRefreshing(false)
    }
  }

  const max = Math.max(1, ...(data?.daily ?? []).map((d) => d.views))
  const trafficTotal = Math.max(1, (data?.traffic_sources ?? []).reduce((s, t) => s + t.views, 0))

  return (
    <Card>
      <CardHeader
        title="Channel analytics"
        description={data ? `${formatDate(data.start_date)} – ${formatDate(data.end_date)} · YouTube reports data with a 2–3 day delay` : 'From the official YouTube Analytics API'}
        actions={
          <div className="flex items-center gap-2">
            <select className={`${selectClass} w-auto`} value={days} onChange={(e) => setDays(Number(e.target.value))} aria-label="Date range">
              <option value={7}>Last 7 days</option>
              <option value={28}>Last 28 days</option>
              <option value={90}>Last 90 days</option>
            </select>
            <button type="button" onClick={refresh} disabled={refreshing || loading} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100" title="Refresh from YouTube">
              {refreshing ? <SpinnerIcon className="size-4 animate-spin" /> : <RefreshIcon className="size-4" />}
            </button>
          </div>
        }
      />
      {(refreshError || error) && (
        <p className="mx-5 mt-4 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
          <AlertIcon className="mt-0.5 size-4 shrink-0" />
          {refreshError ?? error}
        </p>
      )}
      {loading && !data ? (
        <LoadingBlock label="Loading YouTube analytics…" />
      ) : !data ? (
        !error && <EmptyBlock title="No analytics yet" />
      ) : (
        <div className="space-y-6 p-5">
          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Views', formatNumber(data.totals.views)],
              ['Watch time (hours)', formatNumber(Math.round(data.totals.watch_minutes / 60))],
              ['Avg. view duration', duration(data.totals.average_view_duration)],
              ['Net subscribers', `${data.totals.subscribers_gained - data.totals.subscribers_lost >= 0 ? '+' : ''}${formatNumber(data.totals.subscribers_gained - data.totals.subscribers_lost)}`],
              ['Likes', formatNumber(data.totals.likes)],
              ['Comments', formatNumber(data.totals.comments)],
              ['Shares', formatNumber(data.totals.shares)],
              ['Subscribers lost', formatNumber(data.totals.subscribers_lost)],
            ].map(([label, value]) => (
              <div key={label} className="rounded-lg bg-slate-50 px-4 py-3">
                <dt className="text-xs font-medium text-slate-500">{label}</dt>
                <dd className="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>

          {data.daily.length > 0 && (
            <div>
              <h3 className="text-sm font-medium text-slate-700">Daily views</h3>
              <div className="mt-3 flex h-32 items-end gap-px" role="img" aria-label="Daily views chart">
                {data.daily.map((d) => (
                  <div key={d.date} className="group relative flex-1">
                    <div className="rounded-t bg-red-400 group-hover:bg-red-500" style={{ height: `${Math.max(2, (d.views / max) * 128)}px` }} />
                    <span className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded bg-slate-900 px-2 py-1 text-xs text-white group-hover:block">
                      {formatDate(d.date)}: {formatNumber(d.views)} views
                    </span>
                  </div>
                ))}
              </div>
            </div>
          )}

          <div className="grid gap-6 lg:grid-cols-2">
            <div>
              <h3 className="text-sm font-medium text-slate-700">Where viewers found you</h3>
              {data.traffic_sources.length === 0 ? (
                <p className="mt-2 text-sm text-slate-500">No traffic data for this period.</p>
              ) : (
                <ul className="mt-3 space-y-2">
                  {data.traffic_sources.slice(0, 8).map((t) => (
                    <li key={t.source} className="text-sm">
                      <div className="flex justify-between gap-2">
                        <span className="text-slate-700">{TRAFFIC_LABELS[t.source] ?? t.source.replaceAll('_', ' ').toLowerCase()}</span>
                        <span className="text-slate-500 tabular-nums">{formatNumber(t.views)}</span>
                      </div>
                      <div className="mt-1 h-1.5 rounded-full bg-slate-100">
                        <div className="h-1.5 rounded-full bg-red-400" style={{ width: `${(t.views / trafficTotal) * 100}%` }} />
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>
            <div>
              <h3 className="text-sm font-medium text-slate-700">Top videos</h3>
              {data.top_videos.length === 0 ? (
                <p className="mt-2 text-sm text-slate-500">No video views in this period.</p>
              ) : (
                <ul className="mt-3 divide-y divide-slate-100">
                  {data.top_videos.map((v) => (
                    <li key={v.id} className="flex items-center gap-3 py-2">
                      {v.thumbnail ? <img src={v.thumbnail} alt="" className="h-9 w-16 shrink-0 rounded object-cover" /> : <span className="h-9 w-16 shrink-0 rounded bg-slate-100" />}
                      <a href={`https://www.youtube.com/watch?v=${v.id}`} target="_blank" rel="noreferrer" className="min-w-0 flex-1 truncate text-sm text-slate-800 hover:underline">
                        {v.title}
                      </a>
                      <span className="text-sm text-slate-500 tabular-nums">{formatNumber(v.views)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
          <p className="text-xs text-slate-400">Fetched {formatDateTime(data.fetched_at)} · cached for a few hours to save YouTube API quota.</p>
        </div>
      )}
    </Card>
  )
}

