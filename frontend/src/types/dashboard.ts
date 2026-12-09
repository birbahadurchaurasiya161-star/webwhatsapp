// GET /api/v1/dashboard का response (backend/app/Http/Controllers/Api/V1/Tenant/DashboardController.php)

export interface Comparison {
  value: number;
  previous: number;
}

export interface AgentPerformanceRow {
  id: string | null;
  name: string;
  email: string | null;
  availability: "online" | "away" | "offline" | null;
  conversations: number;
  resolved: number;
  avg_first_response_seconds: number | null;
  leads: number;
  won: number;
}

export interface DashboardData {
  range: {
    from: string;
    to: string;
    days: number;
    timezone: string;
    previous_from: string;
    previous_to: string;
  };
  leads: {
    total: number;
    open: number;
    by_status: Record<string, number>;
    new: Comparison;
    converted: Comparison;
    conversion_rate: number | null;
    won_value: number;
  } | null;
  sources: {
    facebook: Comparison;
    instagram: Comparison;
    website: Comparison;
    whatsapp: Comparison;
    breakdown: { type: string; count: number }[];
  } | null;
  trend: {
    bucket: "day" | "week";
    points: { date: string; leads: number; converted: number }[];
  } | null;
  conversations: {
    scope: "all" | "assigned";
    value: number;
    previous: number;
    open: number;
    unassigned: number | null;
    resolved: number;
  } | null;
  agents: AgentPerformanceRow[] | null;
  follow_ups: FollowUps | null;
  pending_follow_ups: {
    scope: "team" | "mine";
    total: number;
    overdue: number;
    leads: number | null;
    tasks: number | null;
  } | null;
  contacts: {
    total: number;
    new: Comparison;
    customers: number;
    opted_in: number;
    opted_out: number;
  } | null;
  messages: MessageStats | null;
  activities: RecentActivity[] | null;
  access: {
    leads: boolean;
    conversations: "all" | "assigned" | null;
    reports: boolean;
    tasks: boolean;
    contacts: boolean;
  };
  generated_at: string;
}

/** Dashboard — मुझे assigned tasks / lead follow-ups जो overdue हैं या आज due */
export interface FollowUps {
  tasks: {
    overdue: number;
    today: number;
    items: {
      id: string;
      title: string;
      priority: string;
      due_at: string;
      is_overdue: boolean;
      related: {
        type: "lead" | "contact" | "customer";
        id: string;
        name: string;
      } | null;
    }[];
  } | null;
  leads: {
    overdue: number;
    today: number;
    items: {
      id: string;
      name: string;
      status: string;
      follow_up_at: string;
      is_overdue: boolean;
    }[];
  } | null;
}

/** WhatsApp message statistics — messages table के असली status (Meta webhooks) से */
export interface MessageStats {
  outbound: Comparison;
  received: Comparison;
  sent: number;
  delivered: number;
  read: number;
  failed: number;
  pending: number;
  templates: number;
  campaign: number;
  delivery_rate: number | null;
  read_rate: number | null;
  trend: {
    bucket: "day" | "week";
    points: { date: string; sent: number; received: number }[];
  };
}

export interface RecentActivity {
  id: string;
  subject_type: "lead" | "contact";
  subject_id: string | null;
  subject_name: string | null;
  type: string;
  description: string;
  user: string | null;
  at: string;
}
