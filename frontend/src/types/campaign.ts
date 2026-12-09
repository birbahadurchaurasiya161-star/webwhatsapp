export type CampaignStatus =
  | "draft"
  | "scheduled"
  | "running"
  | "paused"
  | "completed"
  | "canceled"
  | "failed";

export type RecipientStatus =
  "pending" | "queued" | "sent" | "delivered" | "read" | "failed" | "skipped";

export interface CampaignAudience {
  list_ids?: string[];
  exclude_list_ids?: string[];
  sources?: string[];
  country_codes?: string[];
  owner_ids?: string[];
  created_from?: string;
  created_to?: string;
  active_within_days?: number;
  lead_statuses?: string[];
  lead_source_ids?: number[];
}

export interface CampaignVariables {
  header_text?: string | null;
  body: string[];
  buttons: Record<string, string>;
}

export interface CampaignStats {
  recipients: number;
  sent: number;
  delivered: number;
  read: number;
  replied: number;
  failed: number;
  skipped: number;
  delivery_rate: number | null;
  read_rate: number | null;
}

export interface Campaign {
  id: string;
  name: string;
  status: CampaignStatus;
  pause_reason: string | null;
  number: { id: number; name: string; phone: string } | null;
  template: {
    id: string | null;
    name: string;
    language: string;
    category: string | null;
    status: string | null;
  };
  rate_per_minute: number;
  scheduled_at: string | null;
  started_at: string | null;
  paused_at: string | null;
  completed_at: string | null;
  canceled_at: string | null;
  stats: CampaignStats;
  created_by: string | null;
  created_at: string | null;
}

export interface CampaignDetail extends Campaign {
  template_variables: CampaignVariables;
  audience_filter: CampaignAudience;
  report: {
    pending: number;
    sending: number;
    skipped_by_reason: Record<string, number>;
    errors: { code: string | null; message: string | null; count: number }[];
    reasons: Record<string, string>;
  };
  abilities: CampaignAbilities;
}

export interface CampaignAbilities {
  create: boolean;
  send: boolean;
}

export interface CampaignListResponse {
  data: Campaign[];
  meta: {
    current_page: number;
    last_page: number;
    total: number;
    counts: Partial<Record<CampaignStatus, number>>;
    abilities: CampaignAbilities;
  };
}

export interface CampaignTemplateOption {
  id: string;
  name: string;
  language: string;
  category: string;
  account_id: number;
  usable: boolean;
  reason: string | null;
  body: string;
  body_variables: number;
  header_text: string | null;
  header_variables: number;
  footer: string | null;
  buttons: { type: string; text: string; needs_value: boolean }[];
}

export interface CampaignOptions {
  numbers: {
    id: number;
    name: string;
    phone: string;
    account_id: number;
    quality: string | null;
    daily_limit: number | null;
    remaining_today: number;
    limit_known: boolean;
  }[];
  templates: CampaignTemplateOption[];
  lists: { id: string; name: string }[];
  sources: string[];
  country_codes: string[];
  owners: { id: string; name: string }[];
  lead_statuses: string[];
  lead_sources: { id: number; name: string }[];
  reasons: Record<string, string>;
  frequency_cap_hours: number;
}

export interface CampaignDraft {
  name: string;
  whatsapp_number_id: number | null;
  template_id: string;
  variables: CampaignVariables;
  audience: CampaignAudience;
  rate_per_minute: number;
}

export interface AudiencePreview {
  matched: number;
  eligible: number;
  excluded: Record<string, number>;
  sample: { id: string; name: string | null; phone: string }[];
  marketing: boolean;
}

export interface CampaignRecipientRow {
  id: number;
  contact: { id: string; name: string | null; phone: string } | null;
  status: RecipientStatus;
  skip_reason: string | null;
  error_code: string | null;
  error_message: string | null;
  sent_at: string | null;
  delivered_at: string | null;
  read_at: string | null;
  replied_at: string | null;
  failed_at: string | null;
}

export interface PagedRecipients {
  data: CampaignRecipientRow[];
  meta: { current_page: number; last_page: number; total: number };
}

export interface SavedContactList {
  id: string;
  name: string;
  description: string | null;
  created_at: string | null;
  members_count: number;
  opted_in_count: number;
  opted_out_count: number;
}

export interface SavedListMember {
  id: string;
  name: string | null;
  phone: string;
  opt_in_status: string;
  stopped_marketing: boolean;
}
