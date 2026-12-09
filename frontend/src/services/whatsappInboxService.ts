import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  WhatsAppConversation,
  WhatsAppConversationList,
  WhatsAppConversationNote,
  WhatsAppMessage,
  WhatsAppThread,
} from "@/types/whatsapp";

/** WhatsApp Inbox — history, भेजना (text / file), status। Status सिर्फ़ server (Meta webhooks) से। */
export const whatsappInboxService = {
  async conversations(params: {
    number?: number;
    status?: string;
    search?: string;
    assigned?: string;
    unread?: 1;
  }): Promise<WhatsAppConversationList> {
    const { data } = await api.get<WhatsAppConversationList>(
      "/whatsapp/conversations",
      { params },
    );
    return data;
  },

  async thread(id: string, before?: number): Promise<WhatsAppThread> {
    const { data } = await api.get<WhatsAppThread>(
      `/whatsapp/conversations/${id}`,
      { params: { before } },
    );
    return data;
  },

  async send(
    id: string,
    input: { text?: string; file?: File; reply_to?: number },
  ): Promise<WhatsAppMessage> {
    await ensureCsrfCookie();
    const form = new FormData();
    if (input.text) form.append("text", input.text);
    if (input.file) form.append("file", input.file);
    if (input.reply_to) form.append("reply_to", String(input.reply_to));
    const { data } = await api.post<{ data: WhatsAppMessage }>(
      `/whatsapp/conversations/${id}/messages`,
      form,
      { timeout: 120_000 },
    );
    return data.data;
  },

  async update(
    id: string,
    status: "open" | "pending" | "closed",
  ): Promise<WhatsAppConversation> {
    await ensureCsrfCookie();
    const { data } = await api.patch<{ data: WhatsAppConversation }>(
      `/whatsapp/conversations/${id}`,
      { status },
    );
    return data.data;
  },
  /** Agent assignment — userId = member ulid, null = unassign */
  async assign(
    id: string,
    userId: string | null,
  ): Promise<WhatsAppConversation> {
    await ensureCsrfCookie();
    const { data } = await api.patch<{ data: WhatsAppConversation }>(
      `/whatsapp/conversations/${id}/assignment`,
      { user_id: userId },
    );
    return data.data;
  },

  async notes(id: string): Promise<WhatsAppConversationNote[]> {
    const { data } = await api.get<{ data: WhatsAppConversationNote[] }>(
      `/whatsapp/conversations/${id}/notes`,
    );
    return data.data;
  },

  async addNote(id: string, body: string): Promise<WhatsAppConversationNote> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: WhatsAppConversationNote }>(
      `/whatsapp/conversations/${id}/notes`,
      { body },
    );
    return data.data;
  },

  async deleteNote(id: string, noteId: string): Promise<void> {
    await ensureCsrfCookie();
    await api.delete(`/whatsapp/conversations/${id}/notes/${noteId}`);
  },
};
