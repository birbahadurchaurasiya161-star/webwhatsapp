import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  WhatsAppAccount,
  WhatsAppApiLog,
  WhatsAppOverview,
  WhatsAppResult,
  WhatsAppSetup,
  WhatsAppWebhookEvent,
  WhatsAppWebhookEvents,
} from "@/types/whatsapp";

/** WhatsApp Cloud API connection. Access token सिर्फ़ भेजा जाता है — server कभी वापस नहीं देता। */
export const whatsappService = {
  async overview(): Promise<WhatsAppOverview> {
    const { data } = await api.get<{
      data: WhatsAppAccount[];
      meta: { setup: WhatsAppSetup; abilities: { manage: boolean } };
    }>("/whatsapp-accounts");
    return {
      accounts: data.data,
      setup: data.meta.setup,
      canManage: data.meta.abilities.manage,
    };
  },

  async connect(input: {
    waba_id: string;
    phone_number_id?: string;
    access_token: string;
  }): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      "/whatsapp-accounts",
      input,
    );
    return data;
  },

  /** Embedded Signup popup finished — backend exchanges the one-time code. */
  async signup(input: {
    code: string;
    waba_id?: string;
    phone_number_id?: string;
  }): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      "/whatsapp-accounts/signup",
      input,
    );
    return data;
  },

  async reconnect(id: number, accessToken: string): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      `/whatsapp-accounts/${id}/reconnect`,
      { access_token: accessToken },
    );
    return data;
  },

  async healthCheck(id: number): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      `/whatsapp-accounts/${id}/health-check`,
    );
    return data;
  },

  async disconnect(id: number): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.delete<WhatsAppResult>(
      `/whatsapp-accounts/${id}`,
    );
    return data;
  },

  async logs(id: number, failedOnly: boolean): Promise<WhatsAppApiLog[]> {
    const { data } = await api.get<{ data: WhatsAppApiLog[] }>(
      `/whatsapp-accounts/${id}/logs`,
      { params: { failed: failedOnly ? 1 : undefined } },
    );
    return data.data;
  },

  async registerNumber(id: number, pin: string): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      `/whatsapp-numbers/${id}/register`,
      { pin },
    );
    return data;
  },

  async makeDefault(id: number): Promise<WhatsAppResult> {
    await ensureCsrfCookie();
    const { data } = await api.post<WhatsAppResult>(
      `/whatsapp-numbers/${id}/default`,
    );
    return data;
  },

  async webhookEvents(failedOnly: boolean): Promise<WhatsAppWebhookEvents> {
    const { data } = await api.get<{
      data: WhatsAppWebhookEvent[];
      meta: {
        last_24h: WhatsAppWebhookEvents["last24h"] | [];
        last_received_at: string | null;
      };
    }>("/whatsapp-webhook-events", {
      params: { status: failedOnly ? "failed" : undefined },
    });
    return {
      events: data.data,
      last24h: Array.isArray(data.meta.last_24h) ? {} : data.meta.last_24h,
      lastReceivedAt: data.meta.last_received_at,
    };
  },

  async retryWebhookEvent(
    id: number,
  ): Promise<{ message: string; tone: "success" | "error"; status: string }> {
    await ensureCsrfCookie();
    const { data } = await api.post<{
      message: string;
      tone: "success" | "error";
      status: string;
    }>(`/whatsapp-webhook-events/${id}/retry`);
    return data;
  },
};
