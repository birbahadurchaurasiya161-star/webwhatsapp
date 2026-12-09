import { api } from "@/lib/api";
import type { CampaignLeadRow, MarketingReport } from "@/types/marketingReport";

/** Marketing campaign analytics — current workspace (reports.view) */
export const reportService = {
  async marketing(from: string, to: string): Promise<MarketingReport> {
    const { data } = await api.get<{ data: MarketingReport }>(
      "/reports/marketing",
      { params: { from, to } },
    );
    return data.data;
  },

  async campaignLeads(
    from: string,
    to: string,
    source: string | null,
    campaign: string | null,
  ): Promise<CampaignLeadRow[]> {
    const { data } = await api.get<{ data: CampaignLeadRow[] }>(
      "/reports/marketing/campaign-leads",
      {
        params: { from, to, source: source ?? "", campaign: campaign ?? "" },
      },
    );
    return data.data;
  },

  /** CSV / PDF → browser download (वही numbers जो screen पर) */
  async export(format: "csv" | "pdf", from: string, to: string): Promise<void> {
    const response = await api.get<Blob>("/reports/marketing/export", {
      params: { format, from, to },
      responseType: "blob",
      timeout: 120_000,
    });
    const disposition = String(response.headers["content-disposition"] ?? "");
    const filename =
      /filename="?([^";]+)"?/.exec(disposition)?.[1] ??
      `marketing-report.${format}`;
    const url = URL.createObjectURL(response.data);
    const link = document.createElement("a");
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  },
};
