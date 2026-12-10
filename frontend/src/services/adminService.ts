import { api, ensureCsrfCookie } from '@/lib/api'
import type {
  AdminCustomerUser,
  AdminTenant,
  AdminUser,
  AuditLogEntry,
  BillingCycle,
  DashboardStats,
  Paginated,
  Plan,
  PlanPayload,
  SettingsResponse,
  SubscriptionStatus,
  SystemSettings,
  TenantMember,
  TenantStatus,
  UserStatus,
} from '@/types/admin'

type Query = Record<string, string | number | undefined>

/** खाली filters URL में न जाएँ */
function clean(params: Query): Query {
  return Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== ''))
}

/** Super Admin API — सब असली Laravel endpoints (/api/v1/admin/*), कोई fake data नहीं */
export const adminService = {
  /** 2FA चालू हो तो user नहीं, 'two_factor' — फिर verifyTwoFactor */
  async login(email: string, password: string): Promise<AdminUser | 'two_factor'> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ user?: AdminUser; two_factor?: boolean }>('/admin/auth/login', { email, password })
    return data.two_factor ? 'two_factor' : (data.user as AdminUser)
  },

  async verifyTwoFactor(input: { code?: string; recovery_code?: string }): Promise<AdminUser> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ user: AdminUser }>('/admin/auth/two-factor', input)
    return data.user
  },

  async me(): Promise<AdminUser> {
    const { data } = await api.get<{ user: AdminUser }>('/admin/me')
    return data.user
  },

  async logout(): Promise<void> {
    await ensureCsrfCookie()
    await api.post('/auth/logout')
  },

  async dashboard(): Promise<DashboardStats> {
    const { data } = await api.get<{ data: DashboardStats }>('/admin/dashboard')
    return data.data
  },

  async tenants(params: Query): Promise<Paginated<AdminTenant>> {
    const { data } = await api.get<Paginated<AdminTenant>>('/admin/tenants', { params: clean(params) })
    return data
  },

  async tenant(id: string): Promise<{ data: AdminTenant; members: TenantMember[] }> {
    const { data } = await api.get<{ data: AdminTenant; members: TenantMember[] }>(`/admin/tenants/${encodeURIComponent(id)}`)
    return data
  },

  async updateTenantStatus(id: string, status: TenantStatus, reason: string): Promise<{ message: string; data: AdminTenant }> {
    await ensureCsrfCookie()
    const { data } = await api.patch(`/admin/tenants/${encodeURIComponent(id)}/status`, { status, reason })
    return data
  },

  async updateTenantSubscription(
    id: string,
    payload: { plan_id: number; billing_cycle: BillingCycle; status: SubscriptionStatus },
  ): Promise<{ message: string; data: AdminTenant }> {
    await ensureCsrfCookie()
    const { data } = await api.patch(`/admin/tenants/${encodeURIComponent(id)}/subscription`, payload)
    return data
  },

  async users(params: Query): Promise<Paginated<AdminCustomerUser>> {
    const { data } = await api.get<Paginated<AdminCustomerUser>>('/admin/users', { params: clean(params) })
    return data
  },

  async updateUserStatus(id: string, status: UserStatus, reason: string): Promise<{ message: string }> {
    await ensureCsrfCookie()
    const { data } = await api.patch(`/admin/users/${encodeURIComponent(id)}/status`, { status, reason })
    return data
  },

  async plans(): Promise<{ data: Plan[]; features: string[] }> {
    const { data } = await api.get<{ data: Plan[]; features: string[] }>('/admin/plans')
    return data
  },

  async savePlan(payload: PlanPayload, id?: number): Promise<{ message: string; data: Plan }> {
    await ensureCsrfCookie()
    const { data } = id ? await api.patch(`/admin/plans/${id}`, payload) : await api.post('/admin/plans', payload)
    return data
  },

  async settings(): Promise<SettingsResponse> {
    const { data } = await api.get<SettingsResponse>('/admin/settings')
    return data
  },

  async saveSettings(payload: SystemSettings): Promise<SettingsResponse & { message: string }> {
    await ensureCsrfCookie()
    const { data } = await api.put('/admin/settings', payload)
    return data
  },

  async auditLogs(params: Query): Promise<Paginated<AuditLogEntry> & { events: string[] }> {
    const { data } = await api.get<Paginated<AuditLogEntry> & { events: string[] }>('/admin/audit-logs', {
      params: clean(params),
    })
    return data
  },
}
