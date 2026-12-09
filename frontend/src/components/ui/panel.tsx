import { useEffect, useRef, type ComponentType, type ReactNode, type SVGProps } from 'react'
import { AlertIcon, ChevronLeftIcon, ChevronRightIcon, CloseIcon, RefreshIcon, SpinnerIcon } from '@/components/icons'
import { buttonClass } from '@/lib/uiStyles'
import { formatNumber } from '@/lib/format'

/* Admin और customer dashboard दोनों के साझा UI pieces (Card, StatCard, states, Modal…) */

export function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: ReactNode }) {
  return (
    <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900">{title}</h1>
        {description && <p className="mt-1 text-sm text-slate-500">{description}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  )
}

export function Card({ children, className = '' }: { children: ReactNode; className?: string }) {
  return <div className={`rounded-xl border border-slate-200 bg-white shadow-sm ${className}`}>{children}</div>
}

export function CardHeader({ title, description, actions }: { title: string; description?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4">
      <div>
        <h2 className="text-sm font-semibold text-slate-900">{title}</h2>
        {description && <p className="mt-0.5 text-xs text-slate-500">{description}</p>}
      </div>
      {actions}
    </div>
  )
}

type Icon = ComponentType<SVGProps<SVGSVGElement>>

const TONES = {
  brand: 'bg-brand-50 text-brand-700',
  blue: 'bg-sky-50 text-sky-700',
  violet: 'bg-violet-50 text-violet-700',
  amber: 'bg-amber-50 text-amber-700',
  rose: 'bg-rose-50 text-rose-700',
  slate: 'bg-slate-100 text-slate-700',
} as const

export function StatCard({
  label,
  value,
  icon: IconComponent,
  tone = 'brand',
  footer,
}: {
  label: string
  value: string | number
  icon: Icon
  tone?: keyof typeof TONES
  footer?: ReactNode
}) {
  return (
    <Card className="p-5">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-sm font-medium text-slate-500">{label}</p>
          <p className="mt-2 truncate text-2xl font-semibold tracking-tight text-slate-900 tabular-nums">
            {typeof value === 'number' ? formatNumber(value) : value}
          </p>
        </div>
        <span className={`grid size-10 shrink-0 place-items-center rounded-lg ${TONES[tone]}`}>
          <IconComponent className="size-5" />
        </span>
      </div>
      {footer && <div className="mt-3 text-xs text-slate-500">{footer}</div>}
    </Card>
  )
}

const BADGE: Record<string, string> = {
  active: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  trialing: 'bg-sky-50 text-sky-700 ring-sky-600/20',
  suspended: 'bg-amber-50 text-amber-800 ring-amber-600/20',
  canceled: 'bg-slate-100 text-slate-600 ring-slate-500/20',
  disabled: 'bg-rose-50 text-rose-700 ring-rose-600/20',
  past_due: 'bg-orange-50 text-orange-700 ring-orange-600/20',
  expired: 'bg-slate-100 text-slate-600 ring-slate-500/20',
  invited: 'bg-violet-50 text-violet-700 ring-violet-600/20',
  opted_in: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  opted_out: 'bg-rose-50 text-rose-700 ring-rose-600/20',
  unknown: 'bg-slate-100 text-slate-600 ring-slate-500/20',
  new: 'bg-sky-50 text-sky-700 ring-sky-600/20',
  contacted: 'bg-violet-50 text-violet-700 ring-violet-600/20',
  interested: 'bg-amber-50 text-amber-800 ring-amber-600/20',
  qualified: 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
  converted: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  lost: 'bg-rose-50 text-rose-700 ring-rose-600/20',
  inactive: 'bg-slate-100 text-slate-600 ring-slate-500/20',
  pending: 'bg-slate-100 text-slate-700 ring-slate-500/20',
  paid: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  in_progress: 'bg-sky-50 text-sky-700 ring-sky-600/20',
  completed: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  cancelled: 'bg-slate-100 text-slate-500 ring-slate-500/20',
}

export function StatusBadge({ status }: { status: string }) {
  return (
    <span
      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${
        BADGE[status] ?? BADGE.canceled
      }`}
    >
      {status.replace(/_/g, ' ')}
    </span>
  )
}

export function LoadingBlock({ label = 'Loading…' }: { label?: string }) {
  return (
    <div className="flex items-center justify-center gap-2 py-16 text-sm text-slate-500" role="status">
      <SpinnerIcon className="size-5 animate-spin text-brand-600" />
      {label}
    </div>
  )
}

export function ErrorBlock({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <div className="flex flex-col items-center gap-3 px-6 py-14 text-center" role="alert">
      <AlertIcon className="size-8 text-rose-500" />
      <p className="text-sm text-slate-700">{message}</p>
      {onRetry && (
        <button type="button" onClick={onRetry} className={buttonClass('secondary')}>
          <RefreshIcon className="size-4" /> Try again
        </button>
      )}
    </div>
  )
}

export function EmptyBlock({ title, description }: { title: string; description?: string }) {
  return (
    <div className="px-6 py-14 text-center">
      <p className="text-sm font-medium text-slate-900">{title}</p>
      {description && <p className="mt-1 text-sm text-slate-500">{description}</p>}
    </div>
  )
}

export function Pagination({
  page,
  lastPage,
  total,
  from,
  to,
  onPage,
}: {
  page: number
  lastPage: number
  total: number
  from: number
  to: number
  onPage: (page: number) => void
}) {
  if (total === 0) return null
  return (
    <div className="flex items-center justify-between gap-3 border-t border-slate-100 px-5 py-3 text-sm text-slate-600">
      <p>
        Showing <span className="font-medium text-slate-900">{formatNumber(from)}</span>–
        <span className="font-medium text-slate-900">{formatNumber(to)}</span> of{' '}
        <span className="font-medium text-slate-900">{formatNumber(total)}</span>
      </p>
      <div className="flex items-center gap-1">
        <button
          type="button"
          onClick={() => onPage(page - 1)}
          disabled={page <= 1}
          className="rounded-lg border border-slate-200 p-1.5 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40"
          aria-label="Previous page"
        >
          <ChevronLeftIcon className="size-4" />
        </button>
        <span className="px-2 tabular-nums">
          {page} / {lastPage}
        </span>
        <button
          type="button"
          onClick={() => onPage(page + 1)}
          disabled={page >= lastPage}
          className="rounded-lg border border-slate-200 p-1.5 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40"
          aria-label="Next page"
        >
          <ChevronRightIcon className="size-4" />
        </button>
      </div>
    </div>
  )
}

/** Accessible modal (Esc से बंद, focus अंदर) */
export function Modal({
  title,
  open,
  onClose,
  children,
  wide = false,
}: {
  title: string
  open: boolean
  onClose: () => void
  children: ReactNode
  wide?: boolean
}) {
  const panelRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    document.addEventListener('keydown', onKey)
    panelRef.current?.querySelector<HTMLElement>('input, select, textarea, button')?.focus()
    return () => document.removeEventListener('keydown', onKey)
  }, [open, onClose])

  if (!open) return null

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-4 sm:items-center" onMouseDown={onClose}>
      <div
        ref={panelRef}
        role="dialog"
        aria-modal="true"
        aria-label={title}
        onMouseDown={(e) => e.stopPropagation()}
        className={`max-h-[90vh] w-full overflow-y-auto rounded-xl bg-white shadow-xl ${wide ? 'max-w-3xl' : 'max-w-md'}`}
      >
        <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
          <h2 className="text-base font-semibold text-slate-900">{title}</h2>
          <button type="button" onClick={onClose} className="rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close">
            <CloseIcon className="size-5" />
          </button>
        </div>
        <div className="p-5">{children}</div>
      </div>
    </div>
  )
}

export function Notice({ tone, children }: { tone: 'success' | 'error'; children: ReactNode }) {
  return (
    <div
      role={tone === 'error' ? 'alert' : 'status'}
      className={`rounded-lg px-4 py-3 text-sm ${
        tone === 'success' ? 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200' : 'bg-rose-50 text-rose-800 ring-1 ring-rose-200'
      }`}
    >
      {children}
    </div>
  )
}
