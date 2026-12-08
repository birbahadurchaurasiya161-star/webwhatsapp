import { api, ensureCsrfCookie } from '@/lib/api'
import type { LoginResponse } from '@/types/auth'
import type { InvitationInfo, RoleInput, RoleList, TeamInvitation, TeamOverview } from '@/types/team'

/**
 * Team Management — current workspace (tenant) के members / roles।
 * tenant_id कभी frontend से नहीं जाता; हर permission की असली जाँच server पर।
 */
export const teamService = {
  async overview(): Promise<TeamOverview> {
    const { data } = await api.get<TeamOverview>('/team')
    return data
  },

  async invite(input: { email: string; name?: string; role_id: number }): Promise<TeamInvitation> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: TeamInvitation }>('/team/invitations', input)
    return data.data
  },

  async resendInvite(id: string): Promise<void> {
    await ensureCsrfCookie()
    await api.post(`/team/invitations/${id}/resend`)
  },

  async cancelInvite(id: string): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/team/invitations/${id}`)
  },

  async updateMember(userId: string, input: { role_id?: number; status?: 'active' | 'suspended' }): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ message: string }>(`/team/members/${userId}`, input)
    return data.message
  },

  async removeMember(userId: string): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/team/members/${userId}`)
  },

  async roles(): Promise<RoleList> {
    const { data } = await api.get<RoleList>('/team/roles')
    return data
  },

  async createRole(input: RoleInput): Promise<void> {
    await ensureCsrfCookie()
    await api.post('/team/roles', input)
  },

  async updateRole(id: number, input: RoleInput): Promise<void> {
    await ensureCsrfCookie()
    await api.put(`/team/roles/${id}`, input)
  },

  async deleteRole(id: number): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/team/roles/${id}`)
  },

  /** Public invite link */
  async invitation(token: string): Promise<InvitationInfo> {
    const { data } = await api.get<{ data: InvitationInfo }>(`/invitations/${token}`)
    return data.data
  },

  async acceptInvitation(
    token: string,
    input: { name?: string; password?: string; password_confirmation?: string },
  ): Promise<LoginResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<LoginResponse>(`/invitations/${token}/accept`, input)
    return data
  },
}
