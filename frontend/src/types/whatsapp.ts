/** WhatsApp Cloud API connection — backend WhatsappAccountController */

export interface WhatsAppNumber {
  id: number;
  phone_number_id: string;
  display_phone_number: string;
  verified_name: string | null;
  name_status: string | null;
  code_verification_status: string | null;
  status: "pending" | "connected" | "flagged" | "restricted" | "disconnected";
  quality_rating: "green" | "yellow" | "red" | "unknown";
  messaging_limit_tier: string | null;
  throughput_level: string | null;
  is_test_number: boolean;
  is_registered: boolean;
  is_default: boolean;
  last_synced_at: string | null;
}

export interface WhatsAppAccount {
  id: number;
  name: string | null;
  waba_id: string;
  provider: string;
  connection_method: "manual" | "embedded_signup";
  status:
    "pending" | "active" | "disconnected" | "restricted" | "banned" | "error";
  currency: string | null;
  meta_business_id: string | null;
  account_review_status: string | null;
  business_verification_status: string | null;
  token_type: string | null;
  token_expires_at: string | null;
  has_token: boolean;
  granted_scopes: string[];
  webhook_subscribed_at: string | null;
  last_health_check_at: string | null;
  last_error: string | null;
  connected_by?: string | null;
  numbers: WhatsAppNumber[];
  created_at: string | null;
}

export interface WhatsAppSetup {
  provider_configured: boolean;
  app_id: string | null;
  app_secret_set: boolean;
  webhook_verify_token_set: boolean;
  embedded_signup_configured: boolean;
  graph_version: string;
  required_permissions: string[];
  webhooks_ready: boolean;
  webhook_callback_url: string;
  webhook_fields: string[];
}

export interface WhatsAppOverview {
  accounts: WhatsAppAccount[];
  setup: WhatsAppSetup;
  canManage: boolean;
}

export interface WhatsAppResult {
  message: string;
  tone: "success" | "error";
  data: WhatsAppAccount[];
}

export interface WhatsAppApiLog {
  id: number;
  operation: string;
  method: string;
  endpoint: string;
  http_status: number | null;
  success: boolean;
  error_kind: string | null;
  error_code: string | null;
  error_message: string | null;
  fbtrace_id: string | null;
  duration_ms: number | null;
  created_at: string | null;
}

export interface WhatsAppWebhookEvent {
  id: number;
  type: string;
  status: "received" | "processing" | "processed" | "failed" | "ignored";
  attempts: number;
  error: string | null;
  result: Record<string, number> | null;
  received_at: string | null;
  processed_at: string | null;
}

export interface WhatsAppWebhookEvents {
  events: WhatsAppWebhookEvent[];
  last24h: Partial<Record<WhatsAppWebhookEvent["status"], number>>;
  lastReceivedAt: string | null;
}

/* ───────────── Inbox (messaging) ───────────── */

export type WhatsAppMessageStatus =
  "queued" | "accepted" | "sent" | "delivered" | "read" | "failed" | "received";

export interface WhatsAppInboxNumber {
  id: number;
  display_phone_number: string;
  verified_name: string | null;
  status: string | null;
  is_default: boolean;
  is_test_number: boolean;
}

export interface WhatsAppConversation {
  id: string;
  name: string | null;
  phone: string | null;
  contact_id: string | null;
  status: "open" | "pending" | "resolved" | "closed";
  number: {
    id: number;
    display_phone_number: string;
    verified_name: string | null;
  } | null;
  last_message_at: string | null;
  last_message_preview: string | null;
  unread_count: number;
  window_expires_at: string | null;
  window_open: boolean;
  blocked_reason: string | null;
}

export interface WhatsAppMessage {
  id: number;
  direction: "in" | "out";
  type: string;
  body: string | null;
  media: {
    url: string | null;
    mime_type: string | null;
    size: number | null;
    filename: string | null;
    state: "ready" | "downloading" | "unavailable";
    error: string | null;
  } | null;
  reply_to: { id: number; body: string } | null;
  status: WhatsAppMessageStatus;
  error_code: string | null;
  error_message: string | null;
  sent_by: string | null;
  created_at: string | null;
  sent_at: string | null;
  delivered_at: string | null;
  read_at: string | null;
  failed_at: string | null;
}

export interface WhatsAppInboxAbilities {
  reply: boolean;
  view_all: boolean;
}

export interface WhatsAppConversationList {
  data: WhatsAppConversation[];
  meta: {
    abilities: WhatsAppInboxAbilities;
    numbers: WhatsAppInboxNumber[];
    total: number;
  };
}

export interface WhatsAppThread {
  data: WhatsAppConversation & {
    messages: WhatsAppMessage[];
    has_more: boolean;
  };
  meta: { abilities: WhatsAppInboxAbilities };
}
