import { api, ensureCsrfCookie } from "@/lib/api";
import { saveBlob } from "@/services/billingService";
import type {
  AdminSubscriptionsResponse,
  AdminWhatsappResponse,
  FailedJob,
  LogsResponse,
  PageMeta,
  PaymentReport,
  SystemOverview,
} from "@/types/adminOps";

function clean(params: Record<string, string | number | undefined>) {
  return Object.fromEntries(
    Object.entries(params).filter(([, v]) => v !== undefined && v !== ""),
  );
}

/** Super Admin: subscriptions, reports, WhatsApp status, system monitoring */
export const adminOpsService = {
  async subscriptions(params: {
    status?: string;
    plan?: string;
    expiring?: string;
    search?: string;
    page?: number;
  }): Promise<AdminSubscriptionsResponse> {
    const { data } = await api.get<AdminSubscriptionsResponse>(
      "/admin/subscriptions",
      { params: clean(params) },
    );
    return data;
  },

  async paymentReport(params: {
    from?: string;
    to?: string;
  }): Promise<PaymentReport> {
    const { data } = await api.get<{ data: PaymentReport }>(
      "/admin/reports/payments",
      {
        params: clean(params),
      },
    );
    return data.data;
  },

  async exportPayments(params: { from?: string; to?: string }): Promise<void> {
    const { data } = await api.get<Blob>("/admin/reports/payments/export", {
      params: clean(params),
      responseType: "blob",
    });
    saveBlob(
      data,
      `payments-${params.from ?? "last-12-months"}-to-${params.to ?? "today"}.csv`,
    );
  },

  async whatsapp(params: {
    status?: string;
    search?: string;
    page?: number;
  }): Promise<AdminWhatsappResponse> {
    const { data } = await api.get<AdminWhatsappResponse>("/admin/whatsapp", {
      params: clean(params),
    });
    return data;
  },

  async system(): Promise<SystemOverview> {
    const { data } = await api.get<{ data: SystemOverview }>("/admin/system");
    return data.data;
  },

  async logs(params: {
    level?: string;
    search?: string;
  }): Promise<LogsResponse> {
    const { data } = await api.get<LogsResponse>("/admin/system/logs", {
      params: clean(params),
    });
    return data;
  },

  async failedJobs(
    page: number,
  ): Promise<{ data: FailedJob[]; meta: PageMeta }> {
    const { data } = await api.get<{ data: FailedJob[]; meta: PageMeta }>(
      "/admin/system/failed-jobs",
      { params: { page } },
    );
    return data;
  },

  async retryJob(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.post<{ message: string }>(
      `/admin/system/failed-jobs/${id}/retry`,
    );
    return data.message;
  },

  async deleteJob(id: string): Promise<string> {
    await ensureCsrfCookie();
    const { data } = await api.delete<{ message: string }>(
      `/admin/system/failed-jobs/${id}`,
    );
    return data.message;
  },
};
