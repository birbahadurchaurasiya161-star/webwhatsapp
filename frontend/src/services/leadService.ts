import { api, ensureCsrfCookie } from '@/lib/api'
import type { Lead, LeadActivity, LeadFilters, LeadInput, LeadList, LeadNote, LeadSource, LeadSourceInput, LeadSourceReport, Paged } from '@/types/lead'

function clean(filters: LeadFilters): Record<string, string | number> {
  return Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== '' && v !== null)) as Record<
    string,
    string | number
  >
}

/** Leads — current workspace (tenant) की; tenant_id कभी frontend से नहीं जाता */
export const leadService = {
  async list(filters: LeadFilters): Promise<LeadList> {
    const { data } = await api.get<LeadList>('/leads', { params: clean(filters) })
    return data
  },

  async get(id: string): Promise<Lead> {
    const { data } = await api.get<{ data: Lead }>(`/leads/${id}`)
    return data.data
  },

  async create(input: LeadInput): Promise<Lead> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: Lead }>('/leads', input)
    return data.data
  },

  async update(id: string, input: LeadInput): Promise<Lead> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: Lead }>(`/leads/${id}`, input)
    return data.data
  },

  async remove(id: string): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/leads/${id}`)
  },

  async assign(id: string, userId: string | null): Promise<Lead> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: Lead }>(`/leads/${id}/assign`, { user_id: userId })
    return data.data
  },

  async convert(id: string, as: 'contact' | 'customer'): Promise<Lead> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: Lead }>(`/leads/${id}/convert`, { as })
    return data.data
  },

  async activities(id: string, page = 1): Promise<Paged<LeadActivity>> {
    const { data } = await api.get<Paged<LeadActivity>>(`/leads/${id}/activities`, { params: { page } })
    return data
  },

  async notes(id: string, page = 1): Promise<Paged<LeadNote>> {
    const { data } = await api.get<Paged<LeadNote>>(`/leads/${id}/notes`, { params: { page } })
    return data
  },

  async addNote(id: string, body: string): Promise<LeadNote> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: LeadNote }>(`/leads/${id}/notes`, { body })
    return data.data
  },

  async updateNote(id: string, noteId: number, body: string): Promise<LeadNote> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: LeadNote }>(`/leads/${id}/notes/${noteId}`, { body })
    return data.data
  },

  async deleteNote(id: string, noteId: number): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/leads/${id}/notes/${noteId}`)
  },

  /** all=true → बंद sources + leads_count भी (lead_sources.manage) */
  async sources(all = false): Promise<LeadSource[]> {
    const { data } = await api.get<{ data: LeadSource[] }>('/lead-sources', { params: all ? { all: 1 } : {} })
    return data.data
  },

  async createSource(input: LeadSourceInput): Promise<LeadSource> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: LeadSource }>('/lead-sources', input)
    return data.data
  },

  async updateSource(id: number, input: LeadSourceInput): Promise<LeadSource> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: LeadSource }>(`/lead-sources/${id}`, input)
    return data.data
  },

  async deleteSource(id: number): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/lead-sources/${id}`)
  },

  async sourceReport(range: { from?: string; to?: string }): Promise<LeadSourceReport> {
    const { data } = await api.get<LeadSourceReport>('/lead-sources/report', { params: clean(range as LeadFilters) })
    return data
  },

  /** CSV (current filters के साथ) → browser download */
  async exportCsv(filters: LeadFilters): Promise<void> {
    const { page: _page, per_page: _perPage, ...rest } = filters
    const response = await api.get<Blob>('/leads/export', { params: clean(rest), responseType: 'blob', timeout: 120_000 })
    const disposition = String(response.headers['content-disposition'] ?? '')
    const filename = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? 'leads.csv'
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  },
}
