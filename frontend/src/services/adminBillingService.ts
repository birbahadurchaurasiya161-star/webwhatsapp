import { api, ensureCsrfCookie } from "@/lib/api";
import { saveBlob } from "@/services/billingService";
import type {
  AdminBillingOrder,
  AdminPayment,
  BillingPayment,
  GatewayStatus,
  RefundStatus,
} from "@/types/billing";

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

  /** सारे payments (gateway + manual) + gateway का status (कोई token नहीं) */
  async payments(params: {
    status?: string;
    refund_status?: string;
    mode?: string;
    search?: string;
    page?: number;
  }) {
    const query = Object.fromEntries(
      Object.entries(params).filter(([, v]) => v !== undefined && v !== ""),
    );
    const { data } = await api.get<{
      data: AdminPayment[];
      meta: {
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
      };
      gateway: GatewayStatus;
    }>("/admin/billing/payments", { params: query });
    return data;
  },

  async recordRefund(
    id: string,
    input: {
      status: Exclude<RefundStatus, "none">;
      amount: number;
      reference?: string;
      reason: string;
    },
  ): Promise<{ message: string; payment: BillingPayment }> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string; data: BillingPayment }>(
      `/admin/billing/payments/${id}/refund`,
      input,
    );
    return { message: data.message, payment: data.data };
  },

  async downloadInvoice(id: string, number: string): Promise<void> {
    const { data } = await api.get<Blob>(`/admin/billing/invoices/${id}/pdf`, {
      responseType: "blob",
    });
    saveBlob(data, `${number.replaceAll("/", "-")}.pdf`);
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
