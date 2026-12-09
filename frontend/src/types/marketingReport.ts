// GET /api/v1/reports/marketing (backend/app/Services/Reports/MarketingReport.php)

export type Channel =
  | "facebook"
  | "instagram"
  | "youtube"
  | "google_ads"
  | "website"
  | "whatsapp"
  | "other";

export interface Metrics {
  leads: number;
  converted: number;
  lost: number;
  open: number;
  conversion_rate: number | null;
  converted_value: number;
}

export interface NamedMetrics extends Metrics {
  name: string;
}

export interface YouTubeLinkRow extends Metrics {
  id: string;
  name: string;
  video_title: string | null;
  campaign: string | null;
  placement: string;
  clicks: number;
  click_to_lead_rate: number | null;
}

export interface YouTubeCampaignRow extends Metrics {
  name: string;
  links: number;
  clicks: number;
  click_to_lead_rate: number | null;
}

export interface UtmCampaignRow extends Metrics {
  source: string | null;
  medium: string | null;
  campaign: string | null;
  first_lead_at: string | null;
  last_lead_at: string | null;
}

export interface DailyPoint extends Record<Channel, number> {
  date: string;
  leads: number;
  converted: number;
}

export interface MarketingReport {
  range: {
    from: string;
    to: string;
    days: number;
    timezone: string;
    previous_from: string;
    previous_to: string;
  };
  summary: Metrics & {
    previous: {
      leads: number;
      converted: number;
      conversion_rate: number | null;
    };
  };
  channels: (Metrics & { channel: Channel; share: number | null })[];
  sources: (Metrics & {
    name: string;
    type: string | null;
    share: number | null;
  })[];
  facebook: {
    connected: { pages: number; forms: number };
    totals: Metrics;
    paid: Metrics;
    organic: Metrics;
    platforms: { facebook: Metrics; instagram: Metrics; unknown: Metrics };
    campaigns: NamedMetrics[];
    adsets: NamedMetrics[];
    ads: NamedMetrics[];
    forms: NamedMetrics[];
  };
  instagram: {
    connected: { accounts: number };
    dm_leads: Metrics;
    from_ads: Metrics;
    organic: Metrics;
    conversations: { started: number; from_ads: number };
    lead_ads: Metrics;
    ads: NamedMetrics[];
  };
  youtube: {
    connected: { channels: number; links: number };
    clicks: number;
    mobile_clicks: number;
    totals: Metrics & { click_to_lead_rate: number | null };
    all_leads: Metrics;
    links: YouTubeLinkRow[];
    campaigns: YouTubeCampaignRow[];
  };
  campaigns: { rows: UtmCampaignRow[]; without_utm: Metrics };
  daily: { bucket: "day" | "week"; points: DailyPoint[] };
  not_available: {
    facebook: string[];
    instagram: string[];
    youtube: string[];
    reason: string;
  };
  generated_at: string;
}

export interface CampaignLeadRow {
  id: string;
  name: string | null;
  phone: string | null;
  status: string;
  value: number | null;
  source: string | null;
  utm_medium: string | null;
  created_at: string;
}
