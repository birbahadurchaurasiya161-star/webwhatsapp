import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  Automation,
  AutomationDraft,
  AutomationGraph,
  AutomationList,
  AutomationLogPage,
} from "@/types/automation";

/** WhatsApp automations (rule-based) + run logs */
export const automationService = {
  async list(): Promise<AutomationList> {
    const { data } = await api.get<AutomationList>("/automations");
    return data;
  },

  async create(draft: AutomationDraft): Promise<Automation> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: Automation }>(
      "/automations",
      draft,
    );
    return data.data;
  },

  async update(id: string, draft: AutomationDraft): Promise<Automation> {
    await ensureCsrfCookie();
    const { data } = await api.put<{ data: Automation }>(
      `/automations/${id}`,
      draft,
    );
    return data.data;
  },

  /** Visual flow: same draft fields, plus the graph (actions are derived server-side) */
  async saveFlow(
    id: string | null,
    draft: Omit<AutomationDraft, "actions">,
    graph: AutomationGraph,
  ): Promise<Automation> {
    await ensureCsrfCookie();
    const body = { ...draft, graph };
    const { data } = id
      ? await api.put<{ data: Automation }>(`/automations/${id}`, body)
      : await api.post<{ data: Automation }>("/automations", body);
    return data.data;
  },

  async setActive(id: string, isActive: boolean): Promise<Automation> {
    await ensureCsrfCookie();
    const { data } = await api.patch<{ data: Automation }>(
      `/automations/${id}/status`,
      { is_active: isActive },
    );
    return data.data;
  },

  async remove(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      `/automations/${id}`,
    );
    return data.message;
  },

  async logs(params: {
    automation?: string;
    status?: string;
    page?: number;
  }): Promise<AutomationLogPage> {
    const { data } = await api.get<AutomationLogPage>("/automations/logs", {
      params,
    });
    return data;
  },
};
