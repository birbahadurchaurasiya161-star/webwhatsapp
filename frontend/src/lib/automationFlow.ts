import type { Edge, Node } from "@xyflow/react";
import {
  ACTIONS,
  TRIGGERS,
  formatWait,
  triggerSummary,
} from "@/lib/automationRules";
import type {
  AutomationAction,
  AutomationConditions,
  AutomationGraph,
  AutomationListMeta,
  AutomationTrigger,
  FlowConditionConfig,
  FlowNodeType,
} from "@/types/automation";

/** Flow builder helpers: graph ↔ React Flow, summaries, connection rules */

export interface FlowNodeData extends Record<string, unknown> {
  config: Record<string, unknown>;
}

export type FlowNode = Node<FlowNodeData, FlowNodeType>;

export const PORTS: Record<FlowNodeType, ("next" | "yes" | "no")[]> = {
  trigger: ["next"],
  action: ["next"],
  wait: ["next"],
  condition: ["yes", "no"],
};

/** "Message contains" needs a customer message */
export const MESSAGE_TRIGGERS: AutomationTrigger[] = [
  "keyword",
  "welcome",
  "outside_hours",
  "unanswered",
];

let counter = 0;
export function newNodeId(type: FlowNodeType): string {
  counter += 1;
  return `${type.slice(0, 4)}-${Date.now().toString(36)}-${counter}`;
}

export function toFlow(graph: AutomationGraph): {
  nodes: FlowNode[];
  edges: Edge[];
} {
  return {
    nodes: graph.nodes.map((n) => ({
      id: n.id,
      type: n.type,
      position: n.position,
      data: { config: n.config ?? {} },
      deletable: n.type !== "trigger",
    })),
    edges: graph.edges.map((e) => ({
      id: `${e.from}:${e.port}`,
      source: e.from,
      target: e.to,
      sourceHandle: e.port,
    })),
  };
}

export function fromFlow(nodes: FlowNode[], edges: Edge[]): AutomationGraph {
  return {
    nodes: nodes.map((n) => ({
      id: n.id,
      type: n.type as FlowNodeType,
      config: n.data.config,
      position: { x: Math.round(n.position.x), y: Math.round(n.position.y) },
    })),
    edges: edges.map((e) => ({
      from: e.source,
      to: e.target,
      port: (e.sourceHandle ?? "next") as "next" | "yes" | "no",
    })),
  };
}

/** A simple rule (trigger → actions in order) as a straight-line flow */
export function graphFromActions(actions: AutomationAction[]): AutomationGraph {
  const nodes: AutomationGraph["nodes"] = [
    {
      id: "trigger",
      type: "trigger",
      config: {},
      position: { x: 0, y: 0 },
    },
  ];
  const edges: AutomationGraph["edges"] = [];
  let prev = "trigger";
  actions.forEach((a, i) => {
    const id = `action-${i + 1}`;
    nodes.push({
      id,
      type: "action",
      config: { ...a },
      position: { x: 0, y: 160 * (i + 1) },
    });
    edges.push({ from: prev, to: id, port: "next" });
    prev = id;
  });
  return { nodes, edges };
}

/** Order of action nodes = server's actions.{i} error index */
export function actionIndex(nodes: FlowNode[], id: string): number {
  return nodes.filter((n) => n.type === "action").findIndex((n) => n.id === id);
}

/** Would source → target create a loop? */
export function createsCycle(
  edges: Edge[],
  source: string,
  target: string,
): boolean {
  const next = new Map<string, string[]>();
  for (const e of edges) {
    next.set(e.source, [...(next.get(e.source) ?? []), e.target]);
  }
  const stack = [target];
  const seen = new Set<string>();
  while (stack.length) {
    const id = stack.pop() as string;
    if (id === source) return true;
    if (seen.has(id)) continue;
    seen.add(id);
    stack.push(...(next.get(id) ?? []));
  }
  return false;
}

export function freePort(
  node: FlowNode,
  edges: Edge[],
): "next" | "yes" | "no" | null {
  const used = new Set(
    edges.filter((e) => e.source === node.id).map((e) => e.sourceHandle),
  );
  return PORTS[node.type as FlowNodeType].find((p) => !used.has(p)) ?? null;
}

export function nodeTitle(
  type: FlowNodeType,
  config: Record<string, unknown>,
  trigger: AutomationTrigger,
): string {
  switch (type) {
    case "trigger":
      return TRIGGERS[trigger].label;
    case "action":
      return ACTIONS[(config as unknown as AutomationAction).type] ?? "Action";
    case "condition":
      return "Check";
    case "wait":
      return "Wait";
  }
}

export function nodeSummary(
  type: FlowNodeType,
  config: Record<string, unknown>,
  trigger: AutomationTrigger,
  conditions: AutomationConditions,
  meta: AutomationListMeta,
): string {
  if (type === "trigger") return triggerSummary({ trigger, conditions });
  if (type === "wait") {
    return `${formatWait(Number(config.minutes ?? 0))}, then continue`;
  }
  if (type === "condition") {
    const c = config as unknown as FlowConditionConfig;
    const label = meta.flow.conditions[c.kind] ?? "Choose what to check";
    return c.kind === "message_contains" && c.keywords?.length
      ? `${label}: ${c.keywords.filter(Boolean).join(", ")}`
      : label;
  }
  const a = config as unknown as AutomationAction;
  switch (a.type) {
    case "send_text":
      return a.text?.trim() ? `“${a.text.trim()}”` : "Message not written yet";
    case "send_template":
      return (
        meta.templates?.find((t) => t.id === a.template_id)?.name ??
        a.template_name ??
        "Choose an approved template"
      );
    case "assign_conversation":
    case "assign_lead":
    case "create_lead":
      return a.user_ids?.length
        ? `${a.user_ids.length} teammate${a.user_ids.length === 1 ? "" : "s"}, round-robin`
        : a.type === "create_lead"
          ? "Unassigned"
          : "Choose teammates";
    case "create_task":
      return a.title || "Reminder";
    default:
      return "";
  }
}
