import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  AudiencePreview,
  CampaignAudience,
  CampaignDetail,
  CampaignDraft,
  CampaignListResponse,
  CampaignOptions,
  PagedRecipients,
  SavedContactList,
  SavedListMember,
} from "@/types/campaign";

type Action = "unschedule" | "pause" | "resume" | "cancel";

/** WhatsApp campaigns */
export const campaignService = {
  async list(params: {
    status?: string;
    page?: number;
  }): Promise<CampaignListResponse> {
    const { data } = await api.get<CampaignListResponse>("/campaigns", {
      params,
    });
    return data;
  },

  async options(): Promise<CampaignOptions> {
    const { data } = await api.get<{ data: CampaignOptions }>(
      "/campaigns/options",
    );
    return data.data;
  },

  async preview(
    audience: CampaignAudience,
    templateId?: string,
  ): Promise<AudiencePreview> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: AudiencePreview }>(
      "/campaigns/preview",
      {
        audience,
        template_id: templateId || undefined,
      },
    );
    return data.data;
  },

  async get(id: string): Promise<CampaignDetail> {
    const { data } = await api.get<{ data: CampaignDetail }>(
      `/campaigns/${id}`,
    );
    return data.data;
  },

  async save(id: string | null, draft: CampaignDraft): Promise<{ id: string }> {
    await ensureCsrfCookie();
    const { data } = id
      ? await api.put<{ data: { id: string } }>(`/campaigns/${id}`, draft)
      : await api.post<{ data: { id: string } }>("/campaigns", draft);
    return data.data;
  },

  async schedule(id: string, sendAt: string | null): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/campaigns/${id}/schedule`,
      {
        send_at: sendAt ?? undefined,
      },
    );
    return data.message;
  },

  async act(id: string, action: Action): Promise<void> {
    await ensureCsrfCookie();
    await api.post(`/campaigns/${id}/${action}`);
  },

  async remove(id: string): Promise<void> {
    await ensureCsrfCookie();
    await api.delete(`/campaigns/${id}`);
  },

  async recipients(
    id: string,
    params: { status?: string; page?: number },
  ): Promise<PagedRecipients> {
    const { data } = await api.get<PagedRecipients>(
      `/campaigns/${id}/recipients`,
      { params },
    );
    return data;
  },
};

/** Contact lists (campaign audience) */
export const contactListService = {
  async list(): Promise<{
    data: SavedContactList[];
    meta: { abilities: { manage: boolean } };
  }> {
    const { data } = await api.get("/contact-lists");
    return data;
  },

  async create(
    name: string,
    description: string | null,
  ): Promise<SavedContactList> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: SavedContactList }>(
      "/contact-lists",
      { name, description },
    );
    return data.data;
  },

  async remove(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      `/contact-lists/${id}`,
    );
    return data.message;
  },

  async members(
    id: string,
    params: { search?: string; page?: number },
  ): Promise<{
    data: SavedListMember[];
    meta: { current_page: number; last_page: number; total: number };
  }> {
    const { data } = await api.get(`/contact-lists/${id}/members`, { params });
    return data;
  },

  async addMembers(id: string, contactIds: string[]): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/contact-lists/${id}/members`,
      { contact_ids: contactIds },
    );
    return data.message;
  },

  async removeMembers(id: string, contactIds: string[]): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      `/contact-lists/${id}/members`,
      {
        data: { contact_ids: contactIds },
      },
    );
    return data.message;
  },

  async setOptIn(
    id: string,
    status: "opted_in" | "opted_out",
    consent: boolean,
  ): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/contact-lists/${id}/opt-in`,
      { status, consent },
    );
    return data.message;
  },
};
