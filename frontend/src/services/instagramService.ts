import { api, ensureCsrfCookie } from '@/lib/api'
import type { InstagramConversation, InstagramConversationList, InstagramMessage, InstagramOverview, InstagramResult, InstagramThread } from '@/types/instagram'

/** Instagram — current workspace के accounts और DMs। Token सिर्फ़ server पर (encrypted)। */
export const instagramService = {
  async overview(): Promise<InstagramOverview> {
    const { data } = await api.get<{ data: InstagramOverview }>('/integrations/instagram')
    return data.data
  },

  async connectUrl(): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ url: string }>('/integrations/instagram/connect')
    return data.url
  },

  async completeConnect(code: string, state: string): Promise<InstagramResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<InstagramResult>('/integrations/instagram/callback', { code, state })
    return data
  },

  async check(id: number): Promise<InstagramResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<InstagramResult>(`/integrations/instagram/accounts/${id}/check`)
    return data
  },

  async resubscribe(id: number): Promise<InstagramResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<InstagramResult>(`/integrations/instagram/accounts/${id}/subscribe`)
    return data
  },

  async update(id: number, input: { auto_create_leads?: boolean; assigned_user_id?: string | null }): Promise<InstagramResult> {
    await ensureCsrfCookie()
    const { data } = await api.patch<InstagramResult>(`/integrations/instagram/accounts/${id}`, input)
    return data
  },

  async disconnect(id: number): Promise<InstagramResult> {
    await ensureCsrfCookie()
    const { data } = await api.delete<InstagramResult>(`/integrations/instagram/accounts/${id}`)
    return data
  },

  async conversations(params: { status?: string; search?: string; page?: number }): Promise<InstagramConversationList> {
    const { data } = await api.get<InstagramConversationList>('/instagram/conversations', { params })
    return data
  },

  async thread(id: string, before?: number): Promise<InstagramThread> {
    const { data } = await api.get<InstagramThread>(`/instagram/conversations/${id}`, { params: before ? { before } : {} })
    return data
  },

  async reply(id: string, text: string): Promise<InstagramMessage> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: InstagramMessage }>(`/instagram/conversations/${id}/messages`, { text })
    return data.data
  },

  async updateConversation(id: string, input: { status?: 'open' | 'closed'; assigned_user_id?: string | null }): Promise<InstagramConversation> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: InstagramConversation }>(`/instagram/conversations/${id}`, input)
    return data.data
  },
}
