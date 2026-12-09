import { api, ensureCsrfCookie } from "@/lib/api";
import type { AdminBillingOrder } from "@/types/billing";

/** Super Admin: payment requests — असली payment मिलने पर reference के साथ confirm */
export const adminBillingService = {
  async orders(params: { status?: string; search?: string; page?: number }) {
    const query = Object.fromEntries(
      Object.entries(params).filter(([, v]) => v !== undefined && v !== ""),
    );
    const { data } = await api.get<{
      data: AdminBillingOrder[];
      meta: {
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
      };
      payment_methods: string[];
    }>("/admin/billing/orders", { params: query });
    return data;
  },

  async markPaid(
    id: string,
    input: {
      payment_method: string;
      payment_reference: string;
      paid_at?: string;
    },
  ): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/admin/billing/orders/${id}/mark-paid`,
      input,
    );
    return data.message;
  },

  async cancel(id: string, reason: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/admin/billing/orders/${id}/cancel`,
      { reason },
    );
    return data.message;
  },
};
