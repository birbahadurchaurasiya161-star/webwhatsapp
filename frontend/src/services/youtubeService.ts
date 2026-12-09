import { api, ensureCsrfCookie } from '@/lib/api'
import type {
  CampaignRow,
  TrackingLink,
  TrackingLinkDetail,
  TrackingLinkInput,
  WebsiteForm,
  WebsiteFormInput,
  YouTubeAbilities,
  YouTubeAnalytics,
  YouTubeOverview,
  YouTubeResult,
  YouTubeVideo,
} from '@/types/youtube'

/** YouTube tracking — Google tokens सिर्फ़ server पर (encrypted); यहाँ सिर्फ़ aggregate आँकड़े। */
export const youtubeService = {
  async overview(): Promise<{ data: YouTubeOverview; abilities: YouTubeAbilities }> {
    const { data } = await api.get<{ data: YouTubeOverview; meta: { abilities: YouTubeAbilities } }>('/youtube')
    return { data: data.data, abilities: data.meta.abilities }
  },

  async connectUrl(): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ url: string }>('/youtube/connect')
    return data.url
  },

  async completeConnect(code: string, state: string): Promise<YouTubeResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<YouTubeResult>('/youtube/callback', { code, state })
    return data
  },

  async analytics(channelId: number, days: number, refresh = false): Promise<YouTubeAnalytics> {
    const { data } = await api.get<{ data: YouTubeAnalytics }>(`/youtube/channels/${channelId}/analytics`, { params: { days, refresh: refresh ? 1 : undefined } })
    return data.data
  },

  async videos(channelId: number): Promise<YouTubeVideo[]> {
    const { data } = await api.get<{ data: YouTubeVideo[] }>(`/youtube/channels/${channelId}/videos`)
    return data.data
  },

  async sync(channelId: number): Promise<YouTubeResult> {
    await ensureCsrfCookie()
    const { data } = await api.post<YouTubeResult>(`/youtube/channels/${channelId}/sync`)
    return data
  },

  async disconnect(channelId: number): Promise<YouTubeResult> {
    await ensureCsrfCookie()
    const { data } = await api.delete<YouTubeResult>(`/youtube/channels/${channelId}`)
    return data
  },

  async links(search = ''): Promise<TrackingLink[]> {
    const { data } = await api.get<{ data: TrackingLink[] }>('/tracking-links', { params: { search: search || undefined } })
    return data.data
  },

  async link(id: string): Promise<TrackingLinkDetail> {
    const { data } = await api.get<{ data: TrackingLinkDetail }>(`/tracking-links/${id}`)
    return data.data
  },

  async campaigns(): Promise<CampaignRow[]> {
    const { data } = await api.get<{ data: CampaignRow[] }>('/tracking-links/campaigns')
    return data.data
  },

  async saveLink(input: TrackingLinkInput, id?: string): Promise<{ message: string; data: TrackingLink }> {
    await ensureCsrfCookie()
    const { data } = id ? await api.patch(`/tracking-links/${id}`, input) : await api.post('/tracking-links', input)
    return data
  },

  async deleteLink(id: string): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.delete<{ message: string }>(`/tracking-links/${id}`)
    return data.message
  },

  async forms(): Promise<WebsiteForm[]> {
    const { data } = await api.get<{ data: WebsiteForm[] }>('/website-forms')
    return data.data
  },

  async saveForm(input: WebsiteFormInput, id?: string): Promise<{ message: string; data: WebsiteForm }> {
    await ensureCsrfCookie()
    const { data } = id ? await api.patch(`/website-forms/${id}`, input) : await api.post('/website-forms', input)
    return data
  },

  async rotateFormKey(id: string): Promise<{ message: string; data: WebsiteForm }> {
    await ensureCsrfCookie()
    const { data } = await api.post(`/website-forms/${id}/rotate-key`)
    return data
  },

  async deleteForm(id: string): Promise<string> {
    await ensureCsrfCookie()
    const { data } = await api.delete<{ message: string }>(`/website-forms/${id}`)
    return data.message
  },
}
