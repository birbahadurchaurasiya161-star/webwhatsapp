import { api, ensureCsrfCookie } from '@/lib/api'
import type { Task, TaskFilters, TaskInput, TaskList } from '@/types/task'

function clean(filters: TaskFilters): Record<string, string | number> {
  return Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== undefined && v !== '' && v !== null)) as Record<
    string,
    string | number
  >
}

/** Tasks — current workspace (tenant) के; tenant_id कभी frontend से नहीं जाता */
export const taskService = {
  async list(filters: TaskFilters): Promise<TaskList> {
    const { data } = await api.get<TaskList>('/tasks', { params: clean(filters) })
    return data
  },

  async get(id: string): Promise<Task> {
    const { data } = await api.get<{ data: Task }>(`/tasks/${id}`)
    return data.data
  },

  async create(input: TaskInput): Promise<Task> {
    await ensureCsrfCookie()
    const { data } = await api.post<{ data: Task }>('/tasks', input)
    return data.data
  },

  async update(id: string, input: TaskInput): Promise<Task> {
    await ensureCsrfCookie()
    const { data } = await api.patch<{ data: Task }>(`/tasks/${id}`, input)
    return data.data
  },

  async remove(id: string): Promise<void> {
    await ensureCsrfCookie()
    await api.delete(`/tasks/${id}`)
  },
}
