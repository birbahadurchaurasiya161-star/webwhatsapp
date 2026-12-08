import { api, ensureCsrfCookie } from '@/lib/api'
import type {
  Contact,
  ContactActivityPage,
  ContactFilters,
  ContactInput,
  ContactList,
  ImportResult,
} from '@/types/contact'

/** खाली filters URL में न जाएँ */
function clean(filters: ContactFilters): Record<string, string | number> {
  return Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== '' && v !== null)) as Record<
    string,
    string | number
  >
}

/** Contacts — current workspace (tenant) के; tenant_id कभी frontend से नहीं जाता */
export const contactService = {
  async list(filters: ContactFilters): Promise<ContactList> {
    const { data } = await api.get<ContactList>('/contacts', { params: clean(filters) })
    return data
  },

  async get(id: string): Promise<Contact> {
    const { data } = await api.get<{ data: Contact }>(`/contacts/${id}`)
    return data.data
  },

  async create(input: ContactInput): Promise<Contact> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: Contact }>('/contacts', input)
    return data.data
  },

  async update(id: string, input: Partial<ContactInput>): Promise<Contact> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: Contact }>(`/contacts/${id}`, input)
    return data.data
  },

  async remove(id: string): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/contacts/${id}`)
  },

  async activities(id: string, page = 1): Promise<ContactActivityPage> {
    const { data } = await api.get<ContactActivityPage>(`/contacts/${id}/activities`, { params: { page } })
    return data
  },

  /** CSV (current filters के साथ) → browser download */
  async exportCsv(filters: ContactFilters): Promise<void> {
    const { page: _page, per_page: _perPage, ...rest } = filters
    const response = await api.get<Blob>('/contacts/export', {
      params: clean(rest),
      responseType: 'blob',
      timeout: 120_000,
    })
    const disposition = String(response.headers['content-disposition'] ?? '')
    const filename = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? 'contacts.csv'

    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  },

  async importCsv(file: File, duplicateAction: 'skip' | 'update', countryCode: string): Promise<ImportResult> {
    await ensureCsrfCookie()
    const form = new FormData()
    form.append('file', file)
    form.append('duplicate_action', duplicateAction)
    if (countryCode) form.append('default_country_code', countryCode)
    const { data } = await api.post<{ data: ImportResult }>('/contacts/import', form, { timeout: 180_000 })
    return data.data
  },
}
