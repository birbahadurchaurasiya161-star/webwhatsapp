import { api } from '@/lib/api'
import type { DashboardData } from '@/types/dashboard'

/** Customer dashboard — current workspace का असली data (tenant-scoped API) */
export const dashboardService = {
  async get(from: string, to: string): Promise<DashboardData> {
    const { data } = await api.get<{ data: DashboardData }>('/dashboard', { params: { from, to } })
    return data.data
  },
}
