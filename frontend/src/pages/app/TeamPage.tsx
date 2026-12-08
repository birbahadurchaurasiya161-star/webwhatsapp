import { Card, CardHeader, EmptyBlock, ErrorBlock, LoadingBlock, StatusBadge } from '@/components/ui/panel'
import { useApiData } from '@/hooks/useApiData'
import { authService } from '@/services/authService'

/**
 * /team — इस workspace के members (GET /api/v1/workspace — tenant-scoped, दूसरे business के लोग कभी नहीं)।
 * Invite / role बदलना अगले steps में।
 */
export function TeamPage() {
  const { data, error, loading, reload } = useApiData(() => authService.workspace(), 'workspace')

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900">Team</h1>
        <p className="mt-1 text-sm text-slate-500">People who can access this workspace.</p>
      </div>

      <Card>
        <CardHeader title="Members" description={data ? `${data.members.length} people` : undefined} />
        {error ? (
          <ErrorBlock message={error} onRetry={reload} />
        ) : loading && !data ? (
          <LoadingBlock />
        ) : !data || data.members.length === 0 ? (
          <EmptyBlock title="No members yet" />
        ) : (
          <ul className="divide-y divide-slate-100">
            {data.members.map((m) => (
              <li key={m.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                <div className="flex min-w-0 items-center gap-3">
                  <span className="grid size-9 shrink-0 place-items-center rounded-full bg-slate-100 text-sm font-semibold text-slate-700">
                    {m.name.charAt(0).toUpperCase()}
                  </span>
                  <div className="min-w-0">
                    <p className="truncate font-medium text-slate-900">{m.name}</p>
                    <p className="truncate text-xs text-slate-500">{m.email}</p>
                  </div>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 capitalize">{m.role}</span>
                  {m.status !== 'active' && <StatusBadge status={m.status} />}
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  )
}
