import {
  Background,
  BackgroundVariant,
  Controls,
  Handle,
  MarkerType,
  MiniMap,
  Position,
  ReactFlow,
  ReactFlowProvider,
  addEdge,
  useEdgesState,
  useNodesState,
  useReactFlow,
  type Connection,
  type Edge,
  type IsValidConnection,
  type NodeProps,
} from "@xyflow/react";
import "@xyflow/react/dist/style.css";
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
} from "react";
import { Link, useNavigate, useParams } from "react-router";
import {
  ActionEditor,
  HoursFields,
  KeywordFields,
  TriggerFields,
  type Errors,
} from "@/components/automation/AutomationFields";
import {
  AlertIcon,
  ArrowLeftIcon,
  BotIcon,
  ClockIcon,
  SpinnerIcon,
  TrashIcon,
  ZapIcon,
} from "@/components/icons";
import { ErrorBlock, LoadingBlock } from "@/components/ui/panel";
import { Field } from "@/components/whatsapp/TemplateParts";
import { getErrorMessage, getValidationErrors } from "@/lib/api";
import {
  MESSAGE_TRIGGERS,
  actionIndex,
  createsCycle,
  freePort,
  fromFlow,
  graphFromActions,
  newNodeId,
  nodeSummary,
  nodeTitle,
  toFlow,
  type FlowNode,
} from "@/lib/automationFlow";
import {
  PRESETS,
  blankAction,
  defaultConditions,
  formatWait,
} from "@/lib/automationRules";
import { inputClass } from "@/lib/formStyles";
import { buttonClass, selectClass } from "@/lib/uiStyles";
import { automationService } from "@/services/automationService";
import type {
  AutomationAction,
  AutomationActionType,
  AutomationConditions,
  AutomationDraft,
  AutomationListMeta,
  AutomationTrigger,
  FlowConditionConfig,
  FlowConditionKind,
  FlowNodeType,
} from "@/types/automation";

/**
 * Visual WhatsApp automation builder.
 * trigger → actions / checks (yes · no) / waits, drawn on a canvas (React Flow).
 * Same engine and WhatsApp policy guards as simple rules; the server re-validates the whole graph.
 */

type Settings = Omit<AutomationDraft, "actions">;

interface FlowCtx {
  settings: Settings;
  meta: AutomationListMeta;
  errors: Errors;
  nodes: FlowNode[];
}

const FlowContext = createContext<FlowCtx | null>(null);

const STYLE: Record<
  FlowNodeType,
  { ring: string; chip: string; icon: typeof ZapIcon; label: string }
> = {
  trigger: {
    ring: "border-brand-300",
    chip: "bg-brand-50 text-brand-700",
    icon: ZapIcon,
    label: "When",
  },
  action: {
    ring: "border-sky-300",
    chip: "bg-sky-50 text-sky-700",
    icon: BotIcon,
    label: "Do",
  },
  condition: {
    ring: "border-amber-300",
    chip: "bg-amber-50 text-amber-800",
    icon: AlertIcon,
    label: "If",
  },
  wait: {
    ring: "border-violet-300",
    chip: "bg-violet-50 text-violet-700",
    icon: ClockIcon,
    label: "Wait",
  },
};

function nodeErrors(
  errors: Errors,
  nodes: FlowNode[],
  node: FlowNode,
): string[] {
  const out = Object.entries(errors)
    .filter(
      ([k]) => k === `nodes.${node.id}` || k.startsWith(`nodes.${node.id}.`),
    )
    .map(([, v]) => v);
  if (node.type === "action") {
    const i = actionIndex(nodes, node.id);
    out.push(
      ...Object.entries(errors)
        .filter(([k]) => k.startsWith(`actions.${i}.`))
        .map(([, v]) => v),
    );
  }
  if (node.type === "trigger") {
    out.push(
      ...Object.entries(errors)
        .filter(([k]) => k === "trigger" || k.startsWith("conditions."))
        .map(([, v]) => v),
    );
  }
  return out;
}

function StepNode({ id, type, data, selected }: NodeProps<FlowNode>) {
  const ctx = useContext(FlowContext);
  if (!ctx) return null;
  const t = type as FlowNodeType;
  const s = STYLE[t];
  const Icon = s.icon;
  const node = ctx.nodes.find((n) => n.id === id);
  const problems = node ? nodeErrors(ctx.errors, ctx.nodes, node) : [];

  return (
    <div
      className={`w-64 rounded-xl border-2 bg-white shadow-sm ${problems.length ? "border-rose-400" : s.ring} ${selected ? "ring-4 ring-brand-200" : ""}`}
    >
      {t !== "trigger" && (
        <Handle
          type="target"
          position={Position.Top}
          className="!size-3 !border-2 !border-white !bg-slate-400"
        />
      )}
      <div className="flex items-start gap-2 p-3">
        <span
          className={`flex size-7 shrink-0 items-center justify-center rounded-lg ${s.chip}`}
        >
          <Icon className="size-4" />
        </span>
        <div className="min-w-0">
          <p className="text-[11px] font-semibold tracking-wide text-slate-400 uppercase">
            {s.label}
          </p>
          <p className="truncate text-sm font-semibold text-slate-900">
            {nodeTitle(t, data.config, ctx.settings.trigger)}
          </p>
          <p className="line-clamp-2 text-xs text-slate-500">
            {nodeSummary(
              t,
              data.config,
              ctx.settings.trigger,
              ctx.settings.conditions,
              ctx.meta,
            )}
          </p>
          {problems.length > 0 && (
            <p className="mt-1 line-clamp-2 text-xs text-rose-600">
              {problems[0]}
            </p>
          )}
        </div>
      </div>
      {t === "condition" ? (
        <>
          <div className="flex justify-between px-6 pb-1 text-[11px] font-semibold">
            <span className="text-emerald-600">Yes</span>
            <span className="text-rose-600">No</span>
          </div>
          <Handle
            id="yes"
            type="source"
            position={Position.Bottom}
            style={{ left: "25%" }}
            className="!size-3 !border-2 !border-white !bg-emerald-500"
          />
          <Handle
            id="no"
            type="source"
            position={Position.Bottom}
            style={{ left: "75%" }}
            className="!size-3 !border-2 !border-white !bg-rose-500"
          />
        </>
      ) : (
        <Handle
          id="next"
          type="source"
          position={Position.Bottom}
          className="!size-3 !border-2 !border-white !bg-slate-500"
        />
      )}
    </div>
  );
}

const nodeTypes = {
  trigger: StepNode,
  action: StepNode,
  condition: StepNode,
  wait: StepNode,
};

const edgeOptions = {
  markerEnd: { type: MarkerType.ArrowClosed, width: 18, height: 18 },
  style: { strokeWidth: 2 },
};

function edgeStyle(e: Edge): Edge {
  const color =
    e.sourceHandle === "yes"
      ? "#059669"
      : e.sourceHandle === "no"
        ? "#e11d48"
        : "#64748b";
  return {
    ...e,
    label:
      e.sourceHandle === "yes"
        ? "Yes"
        : e.sourceHandle === "no"
          ? "No"
          : undefined,
    style: { stroke: color, strokeWidth: 2 },
    markerEnd: { type: MarkerType.ArrowClosed, color },
  };
}

export function AutomationFlowPage() {
  return (
    <ReactFlowProvider>
      <FlowEditor />
    </ReactFlowProvider>
  );
}

function FlowEditor() {
  const { id: routeId } = useParams();
  const navigate = useNavigate();
  const { screenToFlowPosition, fitView } = useReactFlow();
  const isNew = routeId === "new";

  const [meta, setMeta] = useState<AutomationListMeta | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [isActive, setIsActive] = useState(false);
  const [nodes, setNodes, onNodesChange] = useNodesState<FlowNode>([]);
  const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([]);
  const [selectedId, setSelectedId] = useState<string | null>("trigger");
  const [errors, setErrors] = useState<Errors>({});
  const [notice, setNotice] = useState<{
    tone: "success" | "error";
    text: string;
  } | null>(null);
  const [saving, setSaving] = useState(false);
  const [dirty, setDirty] = useState(false);

  // Load automation (or start a new one from the welcome preset)
  useEffect(() => {
    let cancelled = false;
    automationService
      .list()
      .then((res) => {
        if (cancelled) return;
        if (!res.meta.abilities.manage) {
          setLoadError("You do not have permission to edit automations.");
          return;
        }
        setMeta(res.meta);
        const existing = isNew ? null : res.data.find((a) => a.id === routeId);
        if (!isNew && !existing) {
          setLoadError("This automation was not found.");
          return;
        }
        const base = existing ?? PRESETS[1].draft;
        setSettings({
          name: isNew ? "New flow" : base.name,
          description: base.description,
          trigger: base.trigger,
          conditions: structuredClone(base.conditions),
          priority: base.priority,
          stop_processing: base.stop_processing,
          cooldown_minutes: base.cooldown_minutes,
        });
        setIsActive(existing?.is_active ?? false);
        const flow = toFlow(
          existing?.graph ?? graphFromActions(structuredClone(base.actions)),
        );
        setNodes(flow.nodes);
        setEdges(flow.edges.map(edgeStyle));
        setTimeout(() => fitView({ padding: 0.3, maxZoom: 1 }), 50);
      })
      .catch((e) => !cancelled && setLoadError(getErrorMessage(e)));
    return () => {
      cancelled = true;
    };
  }, [routeId, isNew, setNodes, setEdges, fitView]);

  const selected = nodes.find((n) => n.id === selectedId) ?? null;

  const updateConfig = useCallback(
    (nodeId: string, config: Record<string, unknown>) => {
      setNodes((ns) =>
        ns.map((n) => (n.id === nodeId ? { ...n, data: { config } } : n)),
      );
      setDirty(true);
    },
    [setNodes],
  );

  const isValidConnection: IsValidConnection = useCallback(
    (c) => {
      if (!c.source || !c.target || c.source === c.target) return false;
      if (c.target === "trigger") return false;
      if (
        edges.some(
          (e) => e.source === c.source && e.sourceHandle === c.sourceHandle,
        )
      ) {
        return false; // one path per output
      }
      return !createsCycle(edges, c.source, c.target);
    },
    [edges],
  );

  const onConnect = useCallback(
    (c: Connection) => {
      setEdges((es) =>
        addEdge(
          edgeStyle({
            ...c,
            id: `${c.source}:${c.sourceHandle ?? "next"}`,
          } as Edge),
          es,
        ),
      );
      setDirty(true);
    },
    [setEdges],
  );

  function addStep(type: Exclude<FlowNodeType, "trigger">) {
    if (!meta || !settings) return;
    const allowed = meta.actions_by_trigger[settings.trigger];
    const config: Record<string, unknown> =
      type === "action"
        ? { ...blankAction(allowed[0]) }
        : type === "condition"
          ? { kind: "opted_in" }
          : { minutes: 60 };
    const from = selected ?? nodes[nodes.length - 1];
    const port = from ? freePort(from, edges) : null;
    const id = newNodeId(type);
    const offsetX =
      port === "yes" ? -170 : port === "no" ? 170 : port ? 0 : 320;
    const start = from
      ? { x: from.position.x + offsetX, y: from.position.y + 170 }
      : screenToFlowPosition({
          x: window.innerWidth / 2,
          y: window.innerHeight / 2,
        });
    // Don't drop the new step on top of another one
    const position = { ...start };
    while (
      nodes.some(
        (n) =>
          Math.abs(n.position.x - position.x) < 240 &&
          Math.abs(n.position.y - position.y) < 110,
      )
    ) {
      position.y += 130;
    }
    setNodes((ns) => [
      ...ns.map((n) => ({ ...n, selected: false })),
      { id, type, position, data: { config }, selected: true },
    ]);
    if (from && port) {
      setEdges((es) => [
        ...es,
        edgeStyle({
          id: `${from.id}:${port}`,
          source: from.id,
          target: id,
          sourceHandle: port,
        }),
      ]);
    }
    setSelectedId(id);
    setDirty(true);
  }

  function removeSelected() {
    if (!selected || selected.type === "trigger") return;
    setNodes((ns) => ns.filter((n) => n.id !== selected.id));
    setEdges((es) =>
      es.filter((e) => e.source !== selected.id && e.target !== selected.id),
    );
    setSelectedId("trigger");
    setDirty(true);
  }

  async function save() {
    if (!settings) return;
    setSaving(true);
    setErrors({});
    setNotice(null);
    try {
      const saved = await automationService.saveFlow(
        isNew ? null : (routeId ?? null),
        settings,
        fromFlow(nodes, edges),
      );
      setDirty(false);
      setNotice({
        tone: "success",
        text: isNew
          ? "Flow created. It is off — review it, then switch it on from the automation list."
          : "Flow saved.",
      });
      if (isNew) navigate(`/automation/flow/${saved.id}`, { replace: true });
    } catch (err) {
      const v = getValidationErrors(err);
      if (v) setErrors(v);
      setNotice({
        tone: "error",
        text: v
          ? "Some steps need attention — they are outlined in red."
          : getErrorMessage(err),
      });
    } finally {
      setSaving(false);
    }
  }

  const ctx = useMemo<FlowCtx | null>(
    () => (meta && settings ? { meta, settings, errors, nodes } : null),
    [meta, settings, errors, nodes],
  );

  if (loadError) {
    return (
      <div className="p-6">
        <ErrorBlock message={loadError} />
        <Link
          to="/automation"
          className="mt-4 inline-block text-sm text-brand-700"
        >
          Back to automations
        </Link>
      </div>
    );
  }
  if (!ctx || !settings || !meta) return <LoadingBlock />;

  return (
    <FlowContext.Provider value={ctx}>
      <div className="flex h-[calc(100vh-4rem)] flex-col bg-white">
        {/* Top bar */}
        <div className="flex flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-2">
          <Link
            to="/automation"
            className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"
            aria-label="Back to automations"
          >
            <ArrowLeftIcon className="size-5" />
          </Link>
          <input
            aria-label="Flow name"
            className={`${inputClass(!!errors.name)} max-w-xs`}
            value={settings.name}
            maxLength={120}
            onChange={(e) => {
              setSettings({ ...settings, name: e.target.value });
              setDirty(true);
            }}
          />
          <span
            className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ${isActive ? "bg-emerald-50 text-emerald-700 ring-emerald-200" : "bg-slate-100 text-slate-500 ring-slate-200"}`}
          >
            {isActive ? "On" : "Off"}
          </span>
          <div className="flex flex-wrap gap-1.5">
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={() => addStep("action")}
            >
              + Action
            </button>
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={() => addStep("condition")}
            >
              + Check (yes / no)
            </button>
            <button
              type="button"
              className={buttonClass("secondary")}
              onClick={() => addStep("wait")}
            >
              + Wait
            </button>
          </div>
          <div className="ml-auto flex items-center gap-3">
            {dirty && (
              <span className="text-xs text-slate-400">Unsaved changes</span>
            )}
            <button
              type="button"
              className={buttonClass("primary")}
              disabled={saving}
              onClick={() => void save()}
            >
              {saving && <SpinnerIcon className="size-4 animate-spin" />}
              {isNew ? "Create (off)" : "Save"}
            </button>
          </div>
        </div>
        {notice && (
          <p
            role="status"
            className={`px-4 py-2 text-sm ${notice.tone === "success" ? "bg-emerald-50 text-emerald-800" : "bg-rose-50 text-rose-800"}`}
          >
            {notice.text}
            {errors.graph && <span className="block">{errors.graph}</span>}
          </p>
        )}

        <div className="flex min-h-0 flex-1">
          <div className="min-w-0 flex-1">
            <ReactFlow
              nodes={nodes}
              edges={edges}
              nodeTypes={nodeTypes}
              defaultEdgeOptions={edgeOptions}
              onNodesChange={(changes) => {
                onNodesChange(changes);
                if (
                  changes.some(
                    (c) =>
                      c.type === "remove" ||
                      (c.type === "position" && c.dragging === false),
                  )
                ) {
                  setDirty(true);
                }
              }}
              onEdgesChange={(changes) => {
                onEdgesChange(changes);
                if (changes.some((c) => c.type === "remove")) setDirty(true);
              }}
              onConnect={onConnect}
              isValidConnection={isValidConnection}
              onNodeClick={(_, n) => setSelectedId(n.id)}
              onPaneClick={() => setSelectedId(null)}
              onNodesDelete={(deleted) => {
                if (deleted.some((n) => n.id === selectedId)) {
                  setSelectedId("trigger");
                }
              }}
              deleteKeyCode={["Delete", "Backspace"]}
              fitView
              minZoom={0.3}
              maxZoom={1.5}
              proOptions={{ hideAttribution: false }}
            >
              <Background variant={BackgroundVariant.Dots} gap={18} size={1} />
              <Controls showInteractive={false} />
              <MiniMap pannable zoomable className="!hidden md:!block" />
            </ReactFlow>
          </div>

          {/* Settings panel */}
          <aside className="@container w-72 shrink-0 overflow-x-hidden xl:w-96 overflow-y-auto border-l border-slate-200 bg-slate-50/60 p-4">
            {!selected ? (
              <div className="space-y-3 text-sm text-slate-600">
                <h2 className="font-semibold text-slate-900">How it works</h2>
                <ul className="list-disc space-y-1 pl-5">
                  <li>Click a step to edit it.</li>
                  <li>
                    Drag from the dot under a step to the top of another step to
                    connect them. A check has a Yes and a No path.
                  </li>
                  <li>
                    Select a step and add a new one — it is connected
                    automatically.
                  </li>
                  <li>Select a step or line and press Delete to remove it.</li>
                </ul>
                <p className="text-xs text-slate-500">
                  Every message still follows WhatsApp rules: no messages to
                  customers who opted out, free text only within 24 hours of
                  their last message, otherwise Meta-approved templates only.
                </p>
              </div>
            ) : (
              <StepSettings
                key={selected.id}
                node={selected}
                nodes={nodes}
                settings={settings}
                meta={meta}
                errors={errors}
                onSettings={(s) => {
                  setSettings(s);
                  setDirty(true);
                }}
                onConfig={(config) => updateConfig(selected.id, config)}
                onDelete={removeSelected}
              />
            )}
          </aside>
        </div>
      </div>
    </FlowContext.Provider>
  );
}

function StepSettings({
  node,
  nodes,
  settings,
  meta,
  errors,
  onSettings,
  onConfig,
  onDelete,
}: {
  node: FlowNode;
  nodes: FlowNode[];
  settings: Settings;
  meta: AutomationListMeta;
  errors: Errors;
  onSettings: (s: Settings) => void;
  onConfig: (config: Record<string, unknown>) => void;
  onDelete: () => void;
}) {
  const type = node.type as FlowNodeType;
  const config = node.data.config;
  const problems = nodeErrors(errors, nodes, node);

  const header = (title: string) => (
    <div className="mb-3 flex items-center justify-between gap-2">
      <h2 className="font-semibold text-slate-900">{title}</h2>
      {type !== "trigger" && (
        <button
          type="button"
          className="flex items-center gap-1 rounded-md px-2 py-1 text-sm text-rose-600 hover:bg-rose-50"
          onClick={onDelete}
        >
          <TrashIcon className="size-4" />
          Delete step
        </button>
      )}
    </div>
  );

  const generalProblems = problems.filter(
    (p) => errors[`nodes.${node.id}`] === p,
  );

  if (type === "trigger") {
    const setCond = (patch: Partial<AutomationConditions>) =>
      onSettings({
        ...settings,
        conditions: { ...settings.conditions, ...patch },
      });
    return (
      <div className="space-y-4 text-sm">
        {header("When this happens")}
        {generalProblems.map((p) => (
          <p key={p} className="text-xs text-rose-600">
            {p}
          </p>
        ))}
        <TriggerFields
          trigger={settings.trigger}
          conditions={settings.conditions}
          meta={meta}
          errors={errors}
          onTrigger={(t: AutomationTrigger) =>
            onSettings({
              ...settings,
              trigger: t,
              conditions: defaultConditions(t),
            })
          }
          setCond={setCond}
        />
        <p className="text-xs text-slate-500">
          Actions available for this trigger:{" "}
          {meta.actions_by_trigger[settings.trigger].length} of 6. Steps that
          don’t fit the trigger are flagged when you save.
        </p>
        <details className="rounded-lg border border-slate-200 bg-white p-3">
          <summary className="cursor-pointer font-medium text-slate-800">
            Advanced
          </summary>
          <div className="mt-3 space-y-3">
            <Field
              label="Priority"
              hint="Lower runs first (1–1000)."
              error={errors.priority}
            >
              <input
                type="number"
                min={1}
                max={1000}
                className={inputClass(!!errors.priority)}
                value={settings.priority}
                onChange={(e) =>
                  onSettings({ ...settings, priority: Number(e.target.value) })
                }
              />
            </Field>
            <Field
              label="Cooldown per customer (minutes)"
              hint="Don't start again for the same customer within this time. 0 = no limit."
              error={errors.cooldown_minutes}
            >
              <input
                type="number"
                min={0}
                max={43200}
                className={inputClass(!!errors.cooldown_minutes)}
                value={settings.cooldown_minutes}
                onChange={(e) =>
                  onSettings({
                    ...settings,
                    cooldown_minutes: Number(e.target.value),
                  })
                }
              />
            </Field>
            <label className="flex items-start gap-2">
              <input
                type="checkbox"
                className="mt-0.5"
                checked={settings.stop_processing}
                onChange={(e) =>
                  onSettings({ ...settings, stop_processing: e.target.checked })
                }
              />
              <span>Stop other automations after this one runs</span>
            </label>
          </div>
        </details>
      </div>
    );
  }

  if (type === "action") {
    const index = actionIndex(nodes, node.id);
    const allowed = meta.actions_by_trigger[settings.trigger];
    const action = config as unknown as AutomationAction;
    return (
      <div className="space-y-3 text-sm">
        {header("Do this")}
        {generalProblems.map((p) => (
          <p key={p} className="text-xs text-rose-600">
            {p}
          </p>
        ))}
        <ActionEditor
          index={index}
          action={action}
          allowed={
            allowed.includes(action.type) ? allowed : [action.type, ...allowed]
          }
          meta={meta}
          errors={errors}
          onChange={(patch) => onConfig({ ...config, ...patch })}
          onReplace={(t: AutomationActionType) =>
            onConfig({ ...blankAction(t) })
          }
        />
        <p className="text-xs text-slate-400">
          Placeholders: {"{{contact.name}}"}, {"{{contact.first_name}}"},{" "}
          {"{{contact.phone}}"}, {"{{business.name}}"}, {"{{lead.name}}"}
        </p>
      </div>
    );
  }

  if (type === "wait") {
    const minutes = Number(config.minutes ?? 60);
    const err = errors[`nodes.${node.id}.minutes`];
    return (
      <div className="space-y-3 text-sm">
        {header("Wait")}
        {generalProblems.map((p) => (
          <p key={p} className="text-xs text-rose-600">
            {p}
          </p>
        ))}
        <Field
          label="Wait (minutes)"
          hint={`${formatWait(minutes)}. 1 minute to 30 days. The next step re-checks WhatsApp rules (opt-out, 24-hour window) when it runs.`}
          error={err}
        >
          <input
            type="number"
            min={1}
            max={meta.flow.max_wait_minutes}
            className={inputClass(!!err)}
            value={minutes}
            onChange={(e) => onConfig({ minutes: Number(e.target.value) })}
          />
        </Field>
        <div className="flex flex-wrap gap-2">
          {[
            [30, "30 min"],
            [60, "1 hour"],
            [240, "4 hours"],
            [1440, "1 day"],
            [4320, "3 days"],
          ].map(([m, label]) => (
            <button
              key={m}
              type="button"
              className="rounded-full border border-slate-200 bg-white px-3 py-1 text-xs text-slate-600 hover:bg-slate-50"
              onClick={() => onConfig({ minutes: m })}
            >
              {label}
            </button>
          ))}
        </div>
      </div>
    );
  }

  // condition
  const c = config as unknown as FlowConditionConfig;
  const prefix = `nodes.${node.id}.`;
  const condErrors: Errors = Object.fromEntries(
    Object.entries(errors)
      .filter(([k]) => k.startsWith(prefix))
      .map(([k, v]) => [`conditions.${k.slice(prefix.length)}`, v]),
  );
  const kinds = Object.entries(meta.flow.conditions) as [
    FlowConditionKind,
    string,
  ][];
  const setKind = (kind: FlowConditionKind) =>
    onConfig(
      kind === "message_contains"
        ? { kind, keywords: [], match: "contains" }
        : kind === "business_hours"
          ? {
              kind,
              days: structuredClone(
                (PRESETS[2].draft.conditions as AutomationConditions).days,
              ),
            }
          : { kind },
    );

  return (
    <div className="space-y-3 text-sm">
      {header("Check (yes / no)")}
      {generalProblems.map((p) => (
        <p key={p} className="text-xs text-rose-600">
          {p}
        </p>
      ))}
      <Field label="Check whether" error={condErrors["conditions.kind"]}>
        <select
          className={`${selectClass} w-full`}
          value={c.kind}
          onChange={(e) => setKind(e.target.value as FlowConditionKind)}
        >
          {kinds.map(([k, label]) => (
            <option
              key={k}
              value={k}
              disabled={
                k === "message_contains" &&
                !MESSAGE_TRIGGERS.includes(settings.trigger)
              }
            >
              {label}
            </option>
          ))}
        </select>
      </Field>
      {c.kind === "message_contains" && (
        <KeywordFields
          conditions={c}
          meta={meta}
          errors={condErrors}
          setCond={(patch) => onConfig({ ...config, ...patch })}
        />
      )}
      {c.kind === "business_hours" && (
        <HoursFields
          conditions={c}
          meta={meta}
          errors={condErrors}
          setCond={(patch) => onConfig({ ...config, ...patch })}
        />
      )}
      {c.kind === "opted_in" && (
        <p className="text-xs text-slate-500">
          Yes when the customer has opted in to WhatsApp messages (needed for
          template messages outside the 24-hour window).
        </p>
      )}
      {c.kind === "window_open" && (
        <p className="text-xs text-slate-500">
          Yes when the customer wrote in the last 24 hours, so a free-form
          message is allowed. Use the No path for an approved template.
        </p>
      )}
      <p className="text-xs text-slate-500">
        Connect the green dot for <b>Yes</b> and the red dot for <b>No</b>. A
        path can be left empty to stop there.
      </p>
    </div>
  );
}
