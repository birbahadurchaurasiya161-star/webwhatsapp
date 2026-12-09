export type AutomationTrigger =
  | "keyword"
  | "welcome"
  | "outside_hours"
  | "unanswered"
  | "no_customer_reply"
  | "lead_created";

export type AutomationActionType =
  | "send_text"
  | "send_template"
  | "assign_conversation"
  | "create_lead"
  | "assign_lead"
  | "create_task";

export type DayHours = { from: string; to: string } | null;

export interface AutomationConditions {
  number_ids?: number[];
  keywords?: string[];
  match?: "contains" | "exact" | "starts_with";
  returning_after_days?: number;
  timezone?: string | null;
  days?: Record<string, DayHours>;
  after_minutes?: number;
  lead_source_ids?: number[];
}

export interface AutomationAction {
  type: AutomationActionType;
  text?: string;
  template_id?: string;
  template_name?: string;
  variables?: {
    header_text?: string | null;
    body?: string[];
    buttons?: Record<string, string>;
  };
  user_ids?: string[];
  only_if_unassigned?: boolean;
  title?: string;
  assign_to?: "chat_assignee" | "lead_owner" | "user";
  user_id?: string | null;
  due_in_minutes?: number;
  priority?: "low" | "medium" | "high" | "urgent";
}

export interface Automation {
  id: string;
  name: string;
  description: string | null;
  trigger: AutomationTrigger;
  conditions: AutomationConditions;
  actions: AutomationAction[];
  is_active: boolean;
  priority: number;
  stop_processing: boolean;
  cooldown_minutes: number;
  runs_count: number;
  failures_count: number;
  last_run_at: string | null;
  activated_at: string | null;
  created_by: string | null;
  updated_at: string | null;
}

export interface AutomationTemplateOption {
  id: string;
  name: string;
  language: string;
  category: string;
  usable: boolean;
  reason: string | null;
  body: string;
  body_variables: number;
  header_text: string | null;
  header_variables: number;
  footer: string | null;
  buttons: { type: string; text: string; needs_value: boolean }[];
}

export interface AutomationListMeta {
  abilities: { manage: boolean };
  actions_by_trigger: Record<AutomationTrigger, AutomationActionType[]>;
  stop_words: string[];
  start_words: string[];
  max_per_hour: number;
  timezone: string;
  templates?: AutomationTemplateOption[];
  members?: { id: string; name: string; inbox: boolean }[];
  numbers?: { id: number; name: string; phone: string }[];
  lead_sources?: { id: number; name: string }[];
}

export interface AutomationList {
  data: Automation[];
  meta: AutomationListMeta;
}

export type AutomationDraft = Pick<
  Automation,
  | "name"
  | "description"
  | "trigger"
  | "conditions"
  | "actions"
  | "priority"
  | "stop_processing"
  | "cooldown_minutes"
>;

export interface AutomationRunLog {
  id: number;
  automation: { id: string; name: string; deleted: boolean } | null;
  trigger: string;
  status: "succeeded" | "partial" | "skipped" | "failed";
  reason: string | null;
  results: {
    type: string;
    status: "done" | "skipped" | "failed";
    detail: string;
  }[];
  contact: { id: string; name: string | null; phone: string | null } | null;
  conversation_id: string | null;
  created_at: string;
}

export interface AutomationLogPage {
  data: AutomationRunLog[];
  meta: { current_page: number; last_page: number; total: number };
}
