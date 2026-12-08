/**
 * Dashboard date filter — "आज" business के timezone में (browser का नहीं),
 * ताकि दिल्ली और दुबई में बैठे दो लोगों को एक ही आँकड़े दिखें।
 */

export type RangePreset = 'today' | '7d' | '30d' | '90d' | 'month' | 'custom'

export const RANGE_PRESETS: { value: Exclude<RangePreset, 'custom'>; label: string }[] = [
  { value: 'today', label: 'Today' },
  { value: '7d', label: 'Last 7 days' },
  { value: '30d', label: 'Last 30 days' },
  { value: '90d', label: 'Last 90 days' },
  { value: 'month', label: 'This month' },
]

/** किसी timezone में आज की तारीख: "2026-06-15" */
export function todayIn(timeZone: string): string {
  // en-CA locale → YYYY-MM-DD
  return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

/** "2026-06-15" में दिन जोड़ना/घटाना (UTC calendar math — timezone shift नहीं) */
export function addDays(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

export function presetRange(preset: Exclude<RangePreset, 'custom'>, timeZone: string): { from: string; to: string } {
  const today = todayIn(timeZone)
  switch (preset) {
    case 'today':
      return { from: today, to: today }
    case '7d':
      return { from: addDays(today, -6), to: today }
    case '90d':
      return { from: addDays(today, -89), to: today }
    case 'month':
      return { from: `${today.slice(0, 8)}01`, to: today }
    case '30d':
    default:
      return { from: addDays(today, -29), to: today }
  }
}

/** "1 Jun – 15 Jun 2026" */
export function formatRange(from: string, to: string): string {
  const fmt = (d: string, withYear: boolean) =>
    new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', ...(withYear ? { year: 'numeric' } : {}), timeZone: 'UTC' }).format(
      new Date(`${d}T00:00:00Z`),
    )
  return from === to ? fmt(to, true) : `${fmt(from, from.slice(0, 4) !== to.slice(0, 4))} – ${fmt(to, true)}`
}
