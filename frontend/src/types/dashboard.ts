// GET /api/v1/dashboard का response (backend/app/Http/Controllers/Api/V1/Tenant/DashboardController.php)

export interface Comparison {
  value: number
  previous: number
}

export interface AgentPerformanceRow {
  id: string | null
  name: string
  email: string | null
  availability: 'online' | 'away' | 'offline' | null
  conversations: number
  resolved: number
  avg_first_response_seconds: number | null
  leads: number
  won: number
}

export interface DashboardData {
  range: {
    from: string
    to: string
    days: number
    timezone: string
    previous_from: string
    previous_to: string
  }
  leads: {
    total: number
    open: number
    by_status: Record<string, number>
    new: Comparison
    converted: Comparison
    conversion_rate: number | null
    won_value: number
  } | null
  sources: {
    facebook: Comparison
    instagram: Comparison
    website: Comparison
    whatsapp: Comparison
    breakdown: { type: string; count: number }[]
  } | null
  trend: { bucket: 'day' | 'week'; points: { date: string; leads: number; converted: number }[] } | null
  conversations: {
    scope: 'all' | 'assigned'
    value: number
    previous: number
    open: number
    unassigned: number | null
    resolved: number
  } | null
  agents: AgentPerformanceRow[] | null
  access: { leads: boolean; conversations: 'all' | 'assigned' | null; reports: boolean }
  generated_at: string
}
