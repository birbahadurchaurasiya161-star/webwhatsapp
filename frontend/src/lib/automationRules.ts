import type {
  Automation,
  AutomationAction,
  AutomationActionType,
  AutomationConditions,
  AutomationDraft,
  AutomationTrigger,
} from "@/types/automation";

/** Shared automation labels, presets and helpers (rules page + flow builder) */

export const TRIGGERS: Record<
  AutomationTrigger,
  { label: string; help: string }
> = {
  keyword: {
    label: "Message contains a keyword",
    help: "When a customer's WhatsApp message matches one of your keywords.",
  },
  welcome: {
    label: "First message (welcome)",
    help: "When a customer writes to you for the first time (or returns after a while).",
  },
  outside_hours: {
    label: "Message outside business hours",
    help: "When a customer writes while your business is closed.",
  },
  unanswered: {
    label: "Team hasn't replied",
    help: "When a customer's message is still unanswered by your team after some time. Checked every 5 minutes.",
  },
  no_customer_reply: {
    label: "Customer hasn't replied",
    help: "When your team's last message got no reply after some time. Checked every 5 minutes.",
  },
  lead_created: {
    label: "New lead created",
    help: "When a lead is added — by your team, a form, Facebook Lead Ads or another automation.",
  },
};

export const ACTIONS: Record<AutomationActionType, string> = {
  send_text: "Send a WhatsApp message",
  send_template: "Send an approved template",
  assign_conversation: "Assign the chat (round-robin)",
  create_lead: "Create a lead",
  assign_lead: "Assign the lead (round-robin)",
  create_task: "Create a follow-up reminder",
};

export const DAYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"] as const;
export const DAY_LABEL: Record<string, string> = {
  mon: "Mon",
  tue: "Tue",
  wed: "Wed",
  thu: "Thu",
  fri: "Fri",
  sat: "Sat",
  sun: "Sun",
};

export const PRESETS: { label: string; draft: AutomationDraft }[] = [
  {
    label: "Welcome message",
    draft: {
      name: "Welcome new customers",
      description: null,
      trigger: "welcome",
      conditions: { returning_after_days: 0 },
      actions: [
        {
          type: "send_text",
          text: "Hi {{contact.first_name}}, thanks for contacting {{business.name}}! A team member will reply shortly.",
        },
      ],
      priority: 10,
      stop_processing: true,
      cooldown_minutes: 0,
    },
  },
  {
    label: "Keyword reply",
    draft: {
      name: "Price enquiry",
      description: null,
      trigger: "keyword",
      conditions: { keywords: ["price", "rate", "cost"], match: "contains" },
      actions: [
        {
          type: "send_text",
          text: "Hi {{contact.first_name}}, thanks for asking! Our team will share the latest prices with you shortly.",
        },
      ],
      priority: 50,
      stop_processing: true,
      cooldown_minutes: 60,
    },
  },
  {
    label: "Business hours reply",
    draft: {
      name: "Closed now",
      description: null,
      trigger: "outside_hours",
      conditions: {
        days: Object.fromEntries(
          DAYS.map((d) => [
            d,
            d === "sun" ? null : { from: "09:00", to: "18:00" },
          ]),
        ),
      },
      actions: [
        {
          type: "send_text",
          text: "Thanks for your message! We're closed right now and will reply when we open (Mon–Sat, 9 AM–6 PM).",
        },
      ],
      priority: 20,
      stop_processing: true,
      cooldown_minutes: 240,
    },
  },
  {
    label: "Lead assignment",
    draft: {
      name: "Assign new leads",
      description: null,
      trigger: "lead_created",
      conditions: { lead_source_ids: [] },
      actions: [
        { type: "assign_lead", user_ids: [], only_if_unassigned: true },
      ],
      priority: 100,
      stop_processing: true,
      cooldown_minutes: 0,
    },
  },
  {
    label: "Follow-up reminder",
    draft: {
      name: "Unanswered chat reminder",
      description: null,
      trigger: "unanswered",
      conditions: { after_minutes: 30 },
      actions: [
        {
          type: "create_task",
          title: "Reply to {{contact.name}} on WhatsApp",
          assign_to: "chat_assignee",
          due_in_minutes: 0,
          priority: "high",
        },
      ],
      priority: 100,
      stop_processing: false,
      cooldown_minutes: 0,
    },
  },
];

export function blankAction(type: AutomationActionType): AutomationAction {
  switch (type) {
    case "send_text":
      return { type, text: "" };
    case "send_template":
      return { type, template_id: "", variables: { body: [], buttons: {} } };
    case "assign_conversation":
    case "assign_lead":
      return { type, user_ids: [], only_if_unassigned: true };
    case "create_lead":
      return { type, user_ids: [] };
    case "create_task":
      return {
        type,
        title: "Follow up with {{contact.name}}",
        assign_to: "chat_assignee",
        due_in_minutes: 60,
        priority: "medium",
      };
  }
}

export function triggerSummary(
  a: Pick<Automation, "trigger" | "conditions">,
): string {
  const c = a.conditions;
  switch (a.trigger) {
    case "keyword":
      return `Message ${c.match === "exact" ? "is" : c.match === "starts_with" ? "starts with" : "contains"} ${(c.keywords ?? []).map((k) => `“${k}”`).join(", ")}`;
    case "welcome":
      return c.returning_after_days
        ? `First message, or back after ${c.returning_after_days} days`
        : "Customer's first message";
    case "outside_hours":
      return "Message while closed";
    case "unanswered":
      return `No team reply after ${c.after_minutes} min`;
    case "no_customer_reply":
      return `No customer reply after ${c.after_minutes} min`;
    case "lead_created":
      return "New lead created";
  }
}

/** Default trigger settings when the trigger changes */
export function defaultConditions(t: AutomationTrigger): AutomationConditions {
  const conditions: AutomationConditions =
    t === "keyword"
      ? { keywords: [], match: "contains" }
      : t === "welcome"
        ? { returning_after_days: 0 }
        : t === "outside_hours"
          ? (PRESETS[2].draft.conditions as AutomationConditions)
          : t === "lead_created"
            ? { lead_source_ids: [] }
            : { after_minutes: 60 };
  return structuredClone(conditions);
}

/** 90 → "1 hour 30 minutes" style labels for wait steps */
export function formatWait(minutes: number): string {
  if (!minutes || minutes < 1) return "Wait time not set";
  const parts: string[] = [];
  const days = Math.floor(minutes / 1440);
  const hours = Math.floor((minutes % 1440) / 60);
  const mins = minutes % 60;
  if (days) parts.push(`${days} day${days === 1 ? "" : "s"}`);
  if (hours) parts.push(`${hours} hour${hours === 1 ? "" : "s"}`);
  if (mins) parts.push(`${mins} minute${mins === 1 ? "" : "s"}`);
  return `Wait ${parts.join(" ")}`;
}
