import { api, ensureCsrfCookie } from "@/lib/api";
import type { BillingCycle, BillingOverview, PlanQuote } from "@/types/billing";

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

  async cancelScheduledChange(): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      "/billing/scheduled-change",
    );
    return data.message;
  },
};
