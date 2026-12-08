import { Link } from 'react-router'
import { Card, CardHeader, ErrorBlock, LoadingBlock, PageHeader, StatCard, StatusBadge } from '@/components/admin/ui'
import { BuildingIcon, CardIcon, ChartIcon, PhoneIcon, RefreshIcon, TargetIcon, UsersIcon } from '@/components/icons'
import { useApiData } from '@/hooks/useApiData'
import { buttonClass } from '@/lib/adminStyles'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { adminService } from '@/services/adminService'
import type { DashboardStats } from '@/types/admin'

/**
 * /admin — platform overview. सारे आँकड़े GET /api/v1/admin/dashboard से (DB के असली counts)।
 */
export function AdminDashboardPage() {
  const { data, error, loading, reload } = useApiData(() => adminService.dashboard(), 'dashboard')

  return (
    <div className="space-y-6">
      <PageHeader
        title="Dashboard"
        description={data ? `Platform overview · updated ${formatDateTime(data.generated_at)}` : 'Platform overview'}
        actions={
          <button type="button" onClick={() => void reload()} disabled={loading} className={buttonClass('secondary')}>
            <RefreshIcon className={`size-4 ${loading ? 'animate-spin' : ''}`} /> Refresh
          </button>
        }
      />

      {error && !data && (
        <Card>
          <ErrorBlock message={error} onRetry={() => void reload()} />
        </Card>
      )}
      {loading && !data && <LoadingBlock label="Loading platform statistics…" />}

      {data && <DashboardContent stats={data} />}
    </div>
  )
}

function DashboardContent({ stats }: { stats: DashboardStats }) {
  const { businesses, users, subscriptions, leads, whatsapp_accounts: wa } = stats

  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <StatCard
          label="Total businesses"
          value={businesses.total}
          icon={BuildingIcon}
          footer={`${formatNumber(businesses.new_this_month)} new this month · ${formatNumber(businesses.by_status.suspended)} suspended`}
        />
        <StatCard
          label="Total users"
          value={users.total}
          icon={UsersIcon}
          tone="blue"
          footer={`${formatNumber(users.active)} active · ${formatNumber(users.verified)} verified email`}
        />
        <StatCard
          label="Active subscriptions"
          value={subscriptions.active}
          icon={CardIcon}
          tone="violet"
          footer={`${formatNumber(subscriptions.trialing)} on trial · ${formatNumber(subscriptions.by_status.past_due)} past due`}
        />
        <StatCard
          label="Monthly recurring revenue"
          value={formatMoney(subscriptions.mrr, subscriptions.currency)}
          icon={ChartIcon}
          tone="amber"
          footer="From paid (active) subscriptions; yearly ÷ 12"
        />
        <StatCard
          label="Total leads"
          value={leads.total}
          icon={TargetIcon}
          tone="rose"
          footer={`${formatNumber(leads.last_30_days)} in the last 30 days`}
        />
        <StatCard
          label="WhatsApp accounts"
          value={wa.total}
          icon={PhoneIcon}
          tone="slate"
          footer={`${formatNumber(wa.by_status.active ?? 0)} active · ${formatNumber(wa.by_status.pending ?? 0)} pending`}
        />
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader title="New businesses" description="Sign-ups per day, last 30 days" />
          <SignupChart points={stats.signups_trend} />
        </Card>

        <Card>
          <CardHeader title="Subscriptions by plan" description="Active and trialing" />
          <PlanBreakdown rows={subscriptions.by_plan} />
          <div className="grid grid-cols-2 gap-3 border-t border-slate-100 p-5 text-sm">
            {(Object.entries(businesses.by_status) as [string, number][]).map(([status, count]) => (
              <div key={status} className="flex items-center justify-between">
                <StatusBadge status={status} />
                <span className="font-medium text-slate-900 tabular-nums">{formatNumber(count)}</span>
              </div>
            ))}
          </div>
        </Card>
      </div>

      <Card>
        <CardHeader
          title="Recent businesses"
          actions={
            <Link to="/admin/businesses" className="text-sm font-medium text-brand-700 hover:text-brand-800">
              View all
            </Link>
          }
        />
        {stats.recent_businesses.length === 0 ? (
          <p className="px-5 py-10 text-center text-sm text-slate-500">No businesses have signed up yet.</p>
        ) : (
          <ul className="divide-y divide-slate-100">
            {stats.recent_businesses.map((t) => (
              <li key={t.id}>
                <Link to={`/admin/businesses/${t.id}`} className="flex items-center justify-between gap-4 px-5 py-3 hover:bg-slate-50">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-slate-900">{t.name}</p>
                    <p className="truncate text-xs text-slate-500">{t.owner?.email ?? 'No owner'}</p>
                  </div>
                  <div className="flex shrink-0 items-center gap-3">
                    <span className="hidden text-xs text-slate-500 sm:inline">{t.subscription?.plan ?? 'No plan'}</span>
                    <StatusBadge status={t.status} />
                    <span className="hidden w-24 text-right text-xs text-slate-500 md:inline">{formatDate(t.created_at)}</span>
                  </div>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  )
}

/** हल्का bar chart (कोई chart library नहीं) */
function SignupChart({ points }: { points: DashboardStats['signups_trend'] }) {
  const max = Math.max(1, ...points.map((p) => p.businesses))
  const total = points.reduce((sum, p) => sum + p.businesses, 0)

  return (
    <div className="p-5">
      <p className="text-sm text-slate-500">
        <span className="text-2xl font-semibold text-slate-900 tabular-nums">{formatNumber(total)}</span> in 30 days
      </p>
      <div className="mt-4 flex h-40 items-end gap-[3px]" role="img" aria-label={`${total} new businesses in the last 30 days`}>
        {points.map((p) => (
          <div key={p.date} className="group relative flex h-full flex-1 items-end">
            <div
              className={`w-full rounded-t ${p.businesses > 0 ? 'bg-brand-500 group-hover:bg-brand-600' : 'bg-slate-100'}`}
              style={{ height: `${Math.max(p.businesses > 0 ? 6 : 2, (p.businesses / max) * 100)}%` }}
            />
            <span className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 rounded bg-slate-900 px-2 py-1 text-xs whitespace-nowrap text-white group-hover:block">
              {formatDate(p.date)}: {p.businesses}
            </span>
          </div>
        ))}
      </div>
      <div className="mt-2 flex justify-between text-xs text-slate-400">
        <span>{formatDate(points[0]?.date)}</span>
        <span>{formatDate(points.at(-1)?.date)}</span>
      </div>
    </div>
  )
}

function PlanBreakdown({ rows }: { rows: DashboardStats['subscriptions']['by_plan'] }) {
  const total = rows.reduce((sum, r) => sum + r.count, 0)
  if (total === 0) return <p className="px-5 py-8 text-center text-sm text-slate-500">No active subscriptions yet.</p>

  return (
    <ul className="space-y-4 p-5">
      {rows.map((r) => (
        <li key={r.slug}>
          <div className="flex justify-between text-sm">
            <span className="font-medium text-slate-700">{r.plan}</span>
            <span className="text-slate-500 tabular-nums">
              {formatNumber(r.count)} · {Math.round((r.count / total) * 100)}%
            </span>
          </div>
          <div className="mt-1.5 h-2 rounded-full bg-slate-100">
            <div className="h-2 rounded-full bg-violet-500" style={{ width: `${(r.count / total) * 100}%` }} />
          </div>
        </li>
      ))}
    </ul>
  )
}
