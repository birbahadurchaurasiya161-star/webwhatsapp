import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  WhatsAppMessage,
  WhatsAppTemplate,
  WhatsAppTemplateDraft,
  WhatsAppTemplateList,
  WhatsAppTemplateValues,
} from "@/types/whatsapp";

function valuesForm(templateId: string, v: WhatsAppTemplateValues): FormData {
  const form = new FormData();
  form.append("template_id", templateId);
  if (v.header_text) form.append("header_text", v.header_text);
  v.body.forEach((value, i) => form.append(`body[${i}]`, value));
  Object.entries(v.buttons).forEach(([i, value]) =>
    form.append(`buttons[${i}]`, value),
  );
  if (v.header_file) form.append("header_file", v.header_file);
  return form;
}

/** WhatsApp message templates — Meta से sync / create / delete, और inbox से भेजना */
export const whatsappTemplateService = {
  async list(params: {
    status?: string;
    category?: string;
    search?: string;
  }): Promise<WhatsAppTemplateList> {
    const { data } = await api.get<WhatsAppTemplateList>(
      "/whatsapp/templates",
      { params },
    );
    return data;
  },

  async sync(): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      "/whatsapp/templates/sync",
      {},
      { timeout: 120_000 },
    );
    return data.message;
  },

  async create(
    draft: WhatsAppTemplateDraft,
  ): Promise<{ message: string; data: WhatsAppTemplate }> {
    await ensureCsrfCookie();
    const { data } = await api.post<{
      message: string;
      data: WhatsAppTemplate;
    }>("/whatsapp/templates", draft);
    return data;
  },

  async remove(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      `/whatsapp/templates/${id}`,
    );
    return data.message;
  },

  async sendable(number: number): Promise<WhatsAppTemplate[]> {
    const { data } = await api.get<{ data: WhatsAppTemplate[] }>(
      "/whatsapp/templates/sendable",
      { params: { number } },
    );
    return data.data;
  },

  async send(
    conversationId: string,
    templateId: string,
    values: WhatsAppTemplateValues,
  ): Promise<WhatsAppMessage> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: WhatsAppMessage }>(
      `/whatsapp/conversations/${conversationId}/template`,
      valuesForm(templateId, values),
      { timeout: 120_000 },
    );
    return data.data;
  },

  async startChat(
    contactId: string,
    numberId: number,
    templateId: string,
    values: WhatsAppTemplateValues,
  ): Promise<string> {
    await ensureCsrfCookie();
    const form = valuesForm(templateId, values);
    form.append("contact_id", contactId);
    form.append("whatsapp_number_id", String(numberId));
    const { data } = await api.post<{ conversation_id: string }>(
      "/whatsapp/conversations",
      form,
      { timeout: 120_000 },
    );
    return data.conversation_id;
  },
};
