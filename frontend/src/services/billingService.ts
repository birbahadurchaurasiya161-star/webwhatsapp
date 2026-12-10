import { api, ensureCsrfCookie } from "@/lib/api";
import type {
  BillingCycle,
  BillingOverview,
  OnlinePaymentResult,
  PlanQuote,
} from "@/types/billing";

export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * Billing — current workspace का plan / usage / payment requests।
 * tenant_id कभी नहीं भेजते; plan सिर्फ़ असली payment confirm होने पर बदलता है।
 */
export const billingService = {
  async overview(): Promise<BillingOverview> {
    const { data } = await api.get<{ data: BillingOverview }>("/billing");
    return data.data;
  },

  async quote(planId: number, cycle: BillingCycle): Promise<PlanQuote> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: PlanQuote }>("/billing/quote", {
      plan_id: planId,
      billing_cycle: cycle,
    });
    return data.data;
  },

  async change(planId: number, cycle: BillingCycle): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>("/billing/change", {
      plan_id: planId,
      billing_cycle: cycle,
    });
    return data.message;
  },

  async cancelOrder(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/billing/orders/${id}/cancel`,
    );
    return data.message;
  },

  /** Online (UPI) payment शुरू करो → gateway का payment page URL */
  async payOnline(id: string, mobile: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ data: { payment_url: string } }>(
      `/billing/orders/${id}/pay`,
      { mobile },
    );
    return data.data.payment_url;
  },

  /** Gateway से लौटने पर — server gateway से असली status पूछता है */
  async verifyPayment(
    id: string,
  ): Promise<{ message: string; result: OnlinePaymentResult }> {
    await ensureCsrfCookie();
    const { data } = await api.post<{
      message: string;
      data: { result: OnlinePaymentResult };
    }>(`/billing/orders/${id}/verify`);
    return { message: data.message, result: data.data.result };
  },

  /** Invoice PDF — session cookie के साथ blob, फिर browser download */
  async downloadInvoice(id: string, number: string): Promise<void> {
    const { data } = await api.get<Blob>(`/billing/invoices/${id}/pdf`, {
      responseType: "blob",
    });
    saveBlob(data, `${number.replaceAll("/", "-")}.pdf`);
  },

  async cancelScheduledChange(): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      "/billing/scheduled-change",
    );
    return data.message;
  },
};
