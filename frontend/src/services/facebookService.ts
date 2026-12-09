import { api, ensureCsrfCookie } from '@/lib/api'
import type { FacebookOverview, FacebookResult } from '@/types/facebook'

/**
 * Facebook Lead Ads — current workspace का connection।
 * OAuth tokens सिर्फ़ server पर (encrypted); यहाँ सिर्फ़ status, pages, forms।
 */
export const facebookService = {
  async overview(): Promise<FacebookOverview> {
    const { data } = await api.get<{ data: FacebookOverview }>('/integrations/facebook')
    return data.data
  },

  /** Facebook Login dialog का URL (state server पर इस user + workspace से बँधा) */
  async connectUrl(): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ url: string }>('/integrations/facebook/connect')
    return data.url
  },

  async completeConnect(code: string, state: string): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<FacebookResult>('/integrations/facebook/callback', { code, state })
    return data
  },

  async check(): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<FacebookResult>('/integrations/facebook/check')
    return data
  },

  async disconnect(): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const { data } = await api.delete<FacebookResult>('/integrations/facebook')
    return data
  },

  async setSubscribed(pageId: number, subscribed: boolean): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const url = `/integrations/facebook/pages/${pageId}/subscribe`
    const { data } = subscribed ? await api.post<FacebookResult>(url) : await api.delete<FacebookResult>(url)
    return data
  },

  async syncForms(pageId: number): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<FacebookResult>(`/integrations/facebook/pages/${pageId}/forms/sync`)
    return data
  },

  async updateForm(formId: number, input: { is_enabled?: boolean; assigned_user_id?: string | null }): Promise<FacebookResult> {
    await ensureCsrfCookie()
    const { data } = await api.patch<FacebookResult>(`/integrations/facebook/forms/${formId}`, input)
    return data
  },

  async importForm(formId: number): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ message: string }>(`/integrations/facebook/forms/${formId}/import`)
    return data.message
  },
}
