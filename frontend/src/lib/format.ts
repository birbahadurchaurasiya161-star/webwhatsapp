// Numbers / dates / money — पूरे admin panel में एक जैसा format (en-IN)

export function formatNumber(value: number | null | undefined): string {
  return new Intl.NumberFormat('en-IN').format(value ?? 0)
}

export function formatMoney(value: number, currency = 'INR'): string {
  return new Intl.NumberFormat('en-IN', { style: 'currency', currency, maximumFractionDigits: 0 }).format(value)
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '—'
  return new Intl.DateTimeFormat('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value))
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—'
  return new Intl.DateTimeFormat('en-IN', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(value))
}

/** "admin.tenant.status_changed" → "Admin · Tenant · Status changed" */
export function humanizeEvent(event: string): string {
  return event
    .split('.')
    .map((part) => part.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase()))
    .join(' · ')
}

export function limitLabel(value: number | null): string {
  return value === null ? 'Unlimited' : formatNumber(value)
}

/** Laravel paginator (plain या API Resource meta) → एक जैसा shape */
export function pageInfo(p: {
  current_page?: number
  last_page?: number
  total?: number
  from?: number | null
  to?: number | null
  meta?: { current_page: number; last_page: number; total: number; from: number | null; to: number | null }
}) {
  const m = p.meta ?? p
  return { page: m.current_page ?? 1, lastPage: m.last_page ?? 1, total: m.total ?? 0, from: m.from ?? 0, to: m.to ?? 0 }
}
