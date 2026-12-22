import {
  Background,
  Handle,
  MiniMap,
  Panel,
  Position,
  ReactFlow,
  ReactFlowProvider,
  addEdge,
  useEdges,
  useEdgesState,
  useNodes,
  useNodesState,
  useReactFlow,
  type Connection,
  type Edge,
  type Node,
  type NodeProps,
  MarkerType,
  ConnectionLineType,
} from '@xyflow/react';
import { createContext, useCallback, useContext, useEffect, useRef, useState, type DragEvent, type ReactNode } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Button,
  DestinationPicker,
  Field,
  Fields,
  Toggle,
  useViewOnly,
  type DestinationCategory,
  type DestinationValue,
} from '@captaincore/ui';
import { isStepKind, isUnlisted, makeRule, readRule, ruleShort, rulesOf, type CallStep, type Rule } from './stepRules';
import './ivr.css';

export type IvrNodeKind = 'play' | 'announcement' | 'moh' | 'menu' | 'destination' | 'ai' | 'agi' | 'dialplan' | 'hangup';

export type IvrGraphNode = {
  id: string;
  kind: IvrNodeKind;
  label: string;
  config: Record<string, unknown>;
  canvas_x: number;
  canvas_y: number;
};

export type IvrGraphEdge = {
  id?: string;
  from_node_id: string;
  to_node_id: string;
  match_key: string;
};

export type IvrGraph = {
  entry_node_id: string | null;
  nodes: IvrGraphNode[];
  edges: IvrGraphEdge[];
};

type FlowNodeData = {
  kind: IvrNodeKind;
  label: string;
  config: Record<string, unknown>;
  isEntry: boolean;
};

const KIND_LABEL: Record<IvrNodeKind, string> = {
  play: 'Play prompt',
  announcement: 'Announcement',
  moh: 'Hold music',
  menu: 'Key menu',
  destination: 'Transfer',
  ai: 'Talk with AI',
  agi: 'AGI script',
  dialplan: 'Dialplan',
  hangup: 'Hang up',
};

const KIND_HINT: Record<IvrNodeKind, string> = {
  play: 'Play audio, then continue',
  announcement: 'Play once, then leave this path',
  moh: 'Set music, then continue',
  menu: 'Extra menu (not the start)',
  destination: 'Extension, hangup, or another target',
  ai: 'A voice agent answers. Calls always have another way out',
  agi: 'Run a script, then go on by its answer',
  dialplan: 'Run own dialplan, then go on by its answer',
  hangup: 'End the call',
};

type DestPreset = 'ivr' | 'queue' | 'ringgroup';

const DEST_PRESETS: Array<{ destType: DestPreset; name: string; hint: string; empty: string; pick: string }> = [
  { destType: 'ivr', name: 'IVR', hint: 'Send to another published IVR', empty: 'Choose an IVR', pick: 'Which IVR' },
  { destType: 'ringgroup', name: 'Ring group', hint: 'Ring several extensions at once', empty: 'Choose a ring group', pick: 'Which ring group' },
  { destType: 'queue', name: 'Queue', hint: 'Send to a call queue', empty: 'Choose a queue', pick: 'Which queue' },
];

const MORE_STEP_KINDS: IvrNodeKind[] = ['play', 'announcement', 'moh', 'menu'];

function destPreset(type: string): (typeof DEST_PRESETS)[number] | undefined {
  return DEST_PRESETS.find((row) => row.destType === type);
}

function destConfig(type: string): Record<string, unknown> {
  return { destination_type: type, destination_id: null, destination_arg: null };
}

function destTargetName(catalog: DestinationCategory[], type: string, id: string | null): string | null {
  if (!id) return null;
  const category = catalog.find((row) => row.type === type);
  return category?.targets.find((row) => row.id === id)?.label ?? null;
}

type AddNextItem = { kind: IvrNodeKind; destType?: string; name: string; hint: string };

const ADD_NEXT_KINDS: AddNextItem[] = [
  { kind: 'destination', destType: 'ivr', name: 'IVR', hint: 'Another published IVR' },
  { kind: 'destination', destType: 'ringgroup', name: 'Ring group', hint: 'Ring several extensions' },
  { kind: 'destination', destType: 'queue', name: 'Queue', hint: 'A call queue' },
  { kind: 'destination', name: 'Send the call', hint: 'Extension, hangup, or other' },
  { kind: 'ai', name: 'Talk with AI', hint: 'A voice agent answers' },
  { kind: 'agi', name: 'AGI script', hint: 'Go on by its answer' },
  { kind: 'dialplan', name: 'Dialplan', hint: 'Go on by its answer' },
  { kind: 'play', name: 'Play a message', hint: 'Then continue' },
  { kind: 'menu', name: 'Ask for a key', hint: 'Another menu' },
  { kind: 'hangup', name: 'Hang up', hint: 'End the call' },
];

type PortRef = { nodeId: string; match: string };

type BuilderChrome = {
  linking: PortRef | null;
  addMenu: PortRef | null;
  setLinking: (v: PortRef | null) => void;
  setAddMenu: (v: PortRef | null) => void;
  pickAddKind: (kind: IvrNodeKind, destType?: string) => void;
  catalog: DestinationCategory[];
  steps: CallStep[];
};

const BuilderChromeContext = createContext<BuilderChrome>({
  linking: null,
  addMenu: null,
  setLinking: () => undefined,
  setAddMenu: () => undefined,
  pickAddKind: () => undefined,
  catalog: [],
  steps: [],
});

function StepKindMenu({ onPick }: { onPick: (kind: IvrNodeKind, destType?: string) => void }) {
  const t = useT('ivr');
  const { catalog, steps } = useContext(BuilderChromeContext);
  const hasAgents = (catalog.find((row) => row.type === 'ai_agent')?.targets.length ?? 0) > 0;
  return (
    <div className="ivr-add-menu nodrag nopan nowheel" role="menu" onClick={(event) => event.stopPropagation()}>
      <p className="ivr-add-menu__title">{t('text.what_happens_next')}</p>
      {ADD_NEXT_KINDS.filter((item) => (item.kind !== 'ai' || hasAgents) && (!isStepKind(item.kind) || steps.some((s) => s.kind === item.kind))).map((item) => (
        <button
          key={`${item.kind}:${item.destType ?? ''}`}
          type="button"
          role="menuitem"
          className="ivr-add-menu__item"
          onClick={() => onPick(item.kind, item.destType)}
        >
          <strong>{item.name}</strong>
          <span>{item.hint}</span>
        </button>
      ))}
    </div>
  );
}

const DIGIT_CHOICES = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'] as const;
const SPECIAL_PORTS = ['timeout', 'invalid'] as const;
const AI_PORTS = ['else', 'finished', 'blocked'] as const;

function defaultMenuConfig(): Record<string, unknown> {
  return {
    prompt_id: null,
    timeout_prompt_id: null,
    invalid_prompt_id: null,
    timeout_seconds: 10,
    invalid_retries: 3,
    timeout_retries: 3,
    direct_dial: false,
    record: 'inherit',
    cid_prefix: '',
    alert_info: '',
    digits: ['1', '2'],
  };
}

function defaultConfigFor(kind: IvrNodeKind, destType?: string): Record<string, unknown> {
  if (kind === 'destination') {
    return destConfig(destType ?? 'hangup');
  }
  if (kind === 'announcement') {
    return { announcement_id: null, return_to_ivr: false };
  }
  if (kind === 'moh') {
    return { moh_class_id: null };
  }
  if (kind === 'menu') {
    return defaultMenuConfig();
  }
  if (kind === 'ai') {
    return destConfig('ai_agent');
  }
  if (kind === 'play') {
    return { prompt_id: null };
  }
  if (isStepKind(kind)) {
    return { step_id: null, rules: [], dial_number: false, prompt_id: null };
  }
  return {};
}

const EDGE_STYLE = { stroke: 'var(--captain-color-muted)', strokeWidth: 2.5 } as const;
const EDGE_MARKER = {
  type: MarkerType.ArrowClosed,
  width: 18,
  height: 18,
  color: 'var(--captain-color-muted)',
} as const;

function crockfordUlid(): string {
  const alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
  let out = '';
  let t = Date.now();
  for (let i = 0; i < 10; i++) {
    out = alphabet[t % 32]! + out;
    t = Math.floor(t / 32);
  }
  const rand = new Uint8Array(16);
  crypto.getRandomValues(rand);
  for (let i = 0; i < 16; i++) {
    out += alphabet[rand[i]! % 32]!;
  }
  return out.slice(0, 26);
}

function portLabel(match: string): string {
  if (match === 'next') return 'next';
  if (match === 'timeout') return 'no key';
  if (match === 'invalid') return 'wrong key';
  return ruleShort(match);
}

type Translate = ReturnType<typeof useT>;

/** Titles of the lines that leave a script or dialplan step. */
function stepPathTitle(match: string, t: Translate): string {
  const rule = readRule(match);
  if (rule === null) return t(match === 'failed' ? 'step.failed' : 'step.else');
  return rule.type === 'bt' ? t('step.between', { from: rule.from, to: rule.to }) : t(rule.type === 'sw' ? 'step.starts' : 'step.is', { word: rule.word });
}

function pathTitle(match: string): string {
  if (match === 'next') return 'Then go to';
  if (match === 'timeout') return 'If no key pressed';
  if (match === 'invalid') return 'If wrong key';
  if (match === 'else') return 'Else: AI cannot talk or fails';
  if (match === 'finished') return 'When the AI is finished';
  if (match === 'blocked') return 'If the caller is blocked';
  return `If caller presses ${match}`;
}

function pathShort(match: string): string {
  if (match === 'next') return 'next';
  if (match === 'timeout') return 'no key';
  if (match === 'invalid') return 'wrong key';
  return ruleShort(match);
}

function makeEdge(source: string, target: string, match: string): Edge {
  return {
    id: `e-${source}-${match}-${target}`,
    source,
    target,
    sourceHandle: match,
    targetHandle: 'in',
    label: match === 'next' ? undefined : portLabel(match),
    type: 'smoothstep',
    pathOptions: { offset: 20, border: 8 },
    style: { ...EDGE_STYLE },
    labelStyle: { fontSize: 11, fontWeight: 600, fill: 'var(--captain-color-text)' },
    labelBgStyle: { fill: 'var(--captain-color-surface-raised)', fillOpacity: 0.95 },
    labelBgPadding: [6, 3] as [number, number],
    labelBgBorderRadius: 4,
    markerEnd: { ...EDGE_MARKER },
  };
}

function activeMenuDigits(config: Record<string, unknown>, wiredKeys: string[]): string[] {
  const raw = config.digits;
  if (Array.isArray(raw) && raw.length > 0) {
    return raw.map(String).filter((d) => (DIGIT_CHOICES as readonly string[]).includes(d));
  }
  const fromWires = wiredKeys.filter((k) => (DIGIT_CHOICES as readonly string[]).includes(k));
  return fromWires.length > 0 ? fromWires : ['1', '2'];
}

function IvrFlowNode({ id, data, selected }: NodeProps<Node<FlowNodeData>>) {
  const t = useT('ivr');
  const edges = useEdges();
  const nodes = useNodes();
  const chrome = useContext(BuilderChromeContext);
  const terminal = data.kind === 'destination' || data.kind === 'hangup' || data.kind === 'announcement';
  const outs = edges.filter((edge) => edge.source === id);
  const wiredKeys = outs.map((edge) => edge.sourceHandle || 'next');
  const digits = data.kind === 'menu' ? activeMenuDigits(data.config, wiredKeys) : [];
  const step = chrome.steps.find((s) => s.kind === data.kind && s.id === data.config.step_id);
  const menuPorts =
    data.kind === 'menu' ? [...digits, ...SPECIAL_PORTS] : data.kind === 'ai' ? AI_PORTS.filter((key) => wiredKeys.includes(key)) : isStepKind(data.kind) ? [...rulesOf(data.config, wiredKeys, step), 'else', 'failed'] : data.kind === 'play' || data.kind === 'moh' ? ['next'] : [];

  function targetLabel(match: string): string | null {
    const edge = outs.find((e) => (e.sourceHandle || 'next') === match);
    if (!edge) return null;
    const target = nodes.find((n) => n.id === edge.target);
    return target ? String((target.data as FlowNodeData).label) : '…';
  }

  const destType = String(data.config.destination_type ?? '');
  const preset = destPreset(destType);
  const badgeKind = data.kind === 'destination' && preset ? destType : data.kind;
  const badgeLabel = data.kind === 'destination' && preset ? preset.name : KIND_LABEL[data.kind];
  const destName = destTargetName(chrome.catalog, destType, (data.config.destination_id as string | null) ?? null);

  const setCount = menuPorts.filter((key) => targetLabel(key)).length;
  const needCount = menuPorts.length;
  const ready = needCount > 0 && setCount === needCount;

  return (
    <div
      className={`ivr-node ivr-node--${data.kind}${selected ? ' is-selected' : ''}${terminal ? ' is-terminal' : ''}${data.isEntry ? ' is-entry' : ''}${chrome.linking?.nodeId === id ? ' is-linking' : ''}${chrome.linking && chrome.linking.nodeId !== id ? ' is-link-target' : ''}`}
    >
      <Handle type="target" position={Position.Left} id="in" className="ivr-handle ivr-handle--in" title={t('title.incoming')} />
      <div className="ivr-node__main">
      <div className="ivr-node__chrome">
        <span className={`ivr-node__badge ivr-node__badge--${badgeKind}`}>{badgeLabel}</span>
        {data.isEntry ? <span className="ivr-node__start">{t('text.start')}</span> : null}
      </div>
      <div className="ivr-node__title">{data.label}</div>
      <div className="ivr-node__body">
        {data.kind === 'menu' ? (
          <>
            <div className="ivr-node__digits" aria-label={t('aria_label.menu_keys')}>
              {digits.map((key) => (
                <span key={key} className={`ivr-node__digit${targetLabel(key) ? ' is-set' : ' is-miss'}`}>
                  {key}
                </span>
              ))}
            </div>
            <div className={`ivr-node__status${ready ? ' is-ready' : ''}`}>
              {ready ? t('text.all_paths_set') : t('text.of_paths_set', { setCount: String(setCount), needCount: String(needCount) })}
            </div>
          </>
        ) : null}
        {data.kind === 'destination' ? (
          <span className={destName || (destType && destType !== 'hangup') ? 'is-set' : 'is-empty'}>
            {destName ?? (preset ? preset.empty : destType ? destType.replace(/_/g, ' ') : t('text.choose_where_to_send_the_call'))}
          </span>
        ) : null}
        {data.kind === 'announcement' ? (
          <span className={data.config.announcement_id ? 'is-set' : 'is-empty'}>
            {data.config.announcement_id ? t('text.announcement_ready') : t('text.pick_an_announcement')}
          </span>
        ) : null}
        {data.kind === 'moh' ? (
          <span className={targetLabel('next') ? 'is-set' : 'is-empty'}>
            {data.config.moh_class_id ? t('text.music_set') : t('text.pick_music')}
            {targetLabel('next') ? ` → ${targetLabel('next')}` : t('text.next')}
          </span>
        ) : null}
        {data.kind === 'play' ? (
          <span className={targetLabel('next') ? 'is-set' : 'is-empty'}>
            {targetLabel('next') ? t('text.then', { next: String(targetLabel('next')) }) : t('text.then_choose_next')}
          </span>
        ) : null}
        {data.kind === 'ai' ? (
          <>
            <span className={destName ? 'is-set' : 'is-empty'}>{destName ?? t('option.choose_a_voice_agent')}</span>
            <div className="ivr-node__status is-ready">
              {targetLabel('else') ? `${t('ai.cannot_help')} → ${targetLabel('else')}` : t('ai.own_fallback')}
            </div>
          </>
        ) : null}
        {isStepKind(data.kind) ? (
          <>
            <span className={step ? 'is-set' : 'is-empty'}>{step?.name ?? t(data.config.step_id ? 'step.gone' : `step.choose_${data.kind}`)}</span>
            <div className={`ivr-node__status${step && wiredKeys.includes('else') ? ' is-ready' : ''}`}>
              {wiredKeys.includes('else') ? t('text.of_paths_set', { setCount: String(setCount), needCount: String(needCount) }) : t('step.connect_else')}
            </div>
          </>
        ) : null}
        {data.kind === 'hangup' ? <span className="is-set">{t('text.ends_the_call')}</span> : null}
      </div>
      </div>
      {!terminal ? (
        <div className={`ivr-node__ports${data.kind === 'menu' || data.kind === 'ai' || isStepKind(data.kind) ? ' ivr-node__ports--menu' : ''}`}>
          {menuPorts.map((key) => {
            const wired = wiredKeys.includes(key);
            const linkingHere = chrome.linking?.nodeId === id && chrome.linking.match === key;
            const menuHere = chrome.addMenu?.nodeId === id && chrome.addMenu.match === key;
            return (
              <div
                key={key}
                className={`ivr-node__port${wired ? ' is-wired' : ''}${linkingHere ? ' is-linking' : ''}`}
                title={isStepKind(data.kind) ? stepPathTitle(key, t) : pathTitle(key)}
              >
                <button
                  type="button"
                  className="ivr-node__port-label nodrag nopan ax-view-ok"
                  onClick={(event) => {
                    event.stopPropagation();
                    chrome.setAddMenu(null);
                    chrome.setLinking(linkingHere ? null : { nodeId: id, match: key });
                  }}
                >
                  {pathShort(key)}
                </button>
                {!wired ? (
                  <button
                    type="button"
                    className="ivr-node__plus nodrag nopan"
                    title={t('title.add_the_next_step')}
                    onClick={(event) => {
                      event.stopPropagation();
                      chrome.setLinking(null);
                      chrome.setAddMenu(menuHere ? null : { nodeId: id, match: key });
                    }}
                  >
                    +
                  </button>
                ) : null}
                <Handle type="source" position={Position.Right} id={key} className="ivr-handle ivr-handle--out" />
                {menuHere ? <StepKindMenu onPick={chrome.pickAddKind} /> : null}
              </div>
            );
          })}
        </div>
      ) : null}
    </div>
  );
}

const nodeTypes = { ivr: IvrFlowNode };

type Props = {
  graph: IvrGraph;
  onChange: (graph: IvrGraph) => void;
};

function toFlowEdges(graphEdges: IvrGraphEdge[]): Edge[] {
  return graphEdges
    .filter((edge) => edge.from_node_id && edge.to_node_id && edge.from_node_id !== edge.to_node_id)
    .map((edge, index) => {
      const match = edge.match_key || 'next';
      return {
        ...makeEdge(edge.from_node_id, edge.to_node_id, match),
        id: edge.id ?? `e-${edge.from_node_id}-${match}-${index}`,
      };
    });
}

function toFlowNodes(graph: IvrGraph): Node<FlowNodeData>[] {
  return graph.nodes.map((node) => ({
    id: node.id,
    type: 'ivr',
    position: { x: node.canvas_x, y: node.canvas_y },
    data: {
      kind: node.kind,
      label: node.label,
      config: node.config,
      isEntry: node.id === graph.entry_node_id,
    },
    sourcePosition: Position.Right,
    targetPosition: Position.Left,
  }));
}

function CanvasPanels({ empty, onTidy }: { empty: boolean; onTidy: () => void }) {
  const t = useT('ivr');
  const { zoomIn, zoomOut, fitView } = useReactFlow();
  return (
    <>
      <Background gap={28} size={1} color="var(--captain-color-line)" />
      {empty ? (
        <Panel position="top-center" className="ivr-empty-guide">
          <strong>{t('text.start_your_call_flow')}</strong>
          <p>
            Click or drag <em>{t('text.main_menu')}</em> from the left onto this board.
          </p>
          <p className="ivr-empty-guide__sub">{t('text.then_tap_on_a_path_to_add_the_next_step_no_p')}</p>
        </Panel>
      ) : null}
      <Panel position="bottom-left" className="ivr-zoom">
        <button type="button" className="ivr-zoom__btn ax-view-ok" onClick={() => zoomIn({ duration: 160 })} title={t('title.zoom_in')}>
          +
        </button>
        <button type="button" className="ivr-zoom__btn ax-view-ok" onClick={() => zoomOut({ duration: 160 })} title={t('title.zoom_out')}>
          −
        </button>
        <button type="button" className="ivr-zoom__btn ax-view-ok" onClick={() => fitView({ padding: 0.2, duration: 200 })} title={t('title.fit')}>
          {t('title.fit')}
        </button>
        {empty ? null : (
          <button type="button" className="ivr-zoom__btn" onClick={onTidy} title={t('action.tidy_help')}>
            {t('action.tidy')}
          </button>
        )}
      </Panel>
      <Panel position="bottom-right" className="ivr-minimap-wrap">
        <MiniMap
          pannable
          zoomable
          nodeStrokeWidth={2}
          bgColor="var(--captain-color-surface)"
          maskColor="color-mix(in srgb, var(--captain-color-bg) 72%, transparent)"
          nodeColor="var(--captain-color-surface-raised)"
          nodeStrokeColor="var(--captain-color-line)"
        />
      </Panel>
    </>
  );
}

type PathRowProps = {
  match: string;
  title?: string;
  note?: string;
  /** Not needed to publish, so it is not marked red. */
  optional?: boolean;
  /** Takes the answer itself out of the list. */
  onRemove?: () => void;
  value: string;
  options: Node<FlowNodeData>[];
  onChange: (toId: string | null) => void;
  onAdd: (kind: IvrNodeKind, destType?: string) => void;
  onClear: () => void;
  onJump?: (id: string) => void;
};

function PathRow({ match, title, note, optional, onRemove, value, options, onChange, onAdd, onClear, onJump }: PathRowProps) {
  const t = useT('ivr');
  const [picking, setPicking] = useState(false);
  const set = value !== '';
  return (
    <div className={`ivr-path${set ? ' ivr-path--set' : optional ? '' : ' ivr-path--empty'}`}>
      <div className="ivr-path__badge" aria-hidden>
        {pathShort(match)}
      </div>
      <div className="ivr-path__main">
        <div className="ivr-path__title">{title ?? pathTitle(match)}</div>
        {note ? <p className="ivr-paths__hint">{note}</p> : null}
        <select
          className="ivr-path__select"
          aria-label={title ?? pathTitle(match)}
          value={value}
          onChange={(event) => onChange(event.target.value === '' ? null : event.target.value)}
        >
          <option value="">{t('text.choose_next_step')}</option>
          {options.map((node) => (
            <option key={node.id} value={node.id}>
              {node.data.label}
            </option>
          ))}
        </select>
        <div className="ivr-path__actions">
          <button
            type="button"
            className="ivr-path__btn ivr-path__btn--primary"
            onClick={() => setPicking((open) => !open)}
          >
            {t('text.new_step')}
          </button>
          {set ? (
            <>
              <button type="button" className="ivr-path__btn ax-view-ok" onClick={() => onJump?.(value)}>
                {t('text.open')}
              </button>
              <button type="button" className="ivr-path__btn" onClick={onClear}>
                {t('text.clear')}
              </button>
            </>
          ) : null}
          {onRemove ? (
            <button type="button" className="ivr-path__btn" onClick={onRemove}>
              {t('step.remove')}
            </button>
          ) : null}
        </div>
        {picking ? (
          <StepKindMenu
            onPick={(kind, destType) => {
              setPicking(false);
              onAdd(kind, destType);
            }}
          />
        ) : null}
      </div>
    </div>
  );
}

function firstOpenPort(node: Node<FlowNodeData> | undefined, wired: string[], steps: CallStep[]): string | null {
  if (!node) return null;
  if (node.data.kind === 'play' || node.data.kind === 'moh') {
    return wired.includes('next') ? null : 'next';
  }
  if (node.data.kind === 'ai') {
    return null; // complete as it is, its other paths are optional
  }
  if (isStepKind(node.data.kind)) {
    const step = steps.find((s) => s.kind === node.data.kind && s.id === node.data.config.step_id);
    return [...rulesOf(node.data.config, wired, step), 'else', 'failed'].find((key) => !wired.includes(key)) ?? null;
  }
  if (node.data.kind === 'menu') {
    const digits = activeMenuDigits(node.data.config, wired);
    for (const key of [...digits, ...SPECIAL_PORTS]) {
      if (!wired.includes(key)) return key;
    }
  }
  return null;
}

type StepSettingsProps = {
  kind: 'agi' | 'dialplan';
  config: Record<string, unknown>;
  steps: CallStep[];
  prompts: Array<{ id: string; name: string }>;
  connected: string[];
  onChoose: (id: string | null) => void;
  onConfig: (config: Record<string, unknown>) => void;
  onRemoveLine: (match: string) => void;
  path: (match: string, extra: { note?: string; onRemove?: () => void }) => ReactNode;
};

/** Settings of a script or dialplan step: which one, and where each answer goes. */
function StepSettings({ kind, config, steps, prompts, connected, onChoose, onConfig, onRemoveLine, path }: StepSettingsProps) {
  const t = useT('ivr');
  const [adding, setAdding] = useState(false);
  const [type, setType] = useState<Rule['type']>('is');
  const [first, setFirst] = useState('');
  const [second, setSecond] = useState('');
  const id = String(config.step_id ?? '');
  const step = steps.find((s) => s.kind === kind && s.id === id);
  const rules = rulesOf(config, connected, step);
  const own = Array.isArray(config.rules) ? config.rules.map(String) : [];
  const next = makeRule(type, first, second);
  const twice = next !== null && rules.some((key) => key.toLowerCase() === next.toLowerCase());
  const listed = (key: string): boolean => (step?.results ?? []).some((word) => `is:${word}`.toLowerCase() === key.toLowerCase());

  function add(): void {
    if (next === null || twice) return;
    onConfig({ rules: [...own, next] });
    setAdding(false);
    setFirst('');
    setSecond('');
  }

  return (
    <>
      <section className="ivr-props-block">
        <header className="ivr-props-block__head">
          <span className="ivr-props-block__num">1</span>
          <div>
            <div className="ivr-props-block__title">{KIND_LABEL[kind]}</div>
            <p className="ivr-props-block__hint">{t('step.from_forge')}</p>
          </div>
        </header>
        <Fields>
          <Field name="step_id" label={t(`step.which_${kind}`)} help={t('step.which_help')}>
            <select value={id} onChange={(event) => onChoose(event.target.value || null)}>
              <option value="">{t(`step.choose_${kind}`)}</option>
              {id !== '' && !step ? <option value={id}>{t('step.gone')}</option> : null}
              {steps.filter((s) => s.kind === kind).map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          </Field>
          {step?.asks ? (
            <Field name="step_prompt" label={t('step.prompt')} help={t('step.prompt_help')}>
              <select value={String(config.prompt_id ?? '')} onChange={(event) => onConfig({ prompt_id: event.target.value || null })}>
                <option value="">{t('step.prompt_none')}</option>
                {prompts.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}
                  </option>
                ))}
              </select>
            </Field>
          ) : null}
        </Fields>
      </section>
      <section className="ivr-props-block">
        <header className="ivr-props-block__head">
          <span className="ivr-props-block__num">2</span>
          <div>
            <div className="ivr-props-block__title">{t('step.when')}</div>
            <p className="ivr-props-block__hint">{t('step.when_help')}</p>
          </div>
        </header>
        <div className="ivr-paths">
          {rules.map((key) =>
            path(key, {
              note: isUnlisted(key, step) ? t('step.unlisted') : undefined,
              onRemove: listed(key)
                ? undefined
                : () => {
                    onConfig({ rules: own.filter((x) => x !== key) });
                    onRemoveLine(key);
                  },
            }),
          )}
          {adding ? (
            <form
              className="ivr-rule"
              onSubmit={(event) => {
                event.preventDefault();
                add();
              }}
            >
              <select aria-label={t('step.rule')} value={type} onChange={(event) => setType(event.target.value as Rule['type'])}>
                <option value="is">{t('step.rule_is')}</option>
                <option value="sw">{t('step.rule_starts')}</option>
                <option value="bt">{t('step.rule_between')}</option>
              </select>
              <input
                autoFocus
                aria-label={t(type === 'bt' ? 'step.lowest' : 'step.word')}
                placeholder={type === 'is' ? 'vip' : type === 'sw' ? '90' : '1'}
                inputMode={type === 'bt' ? 'numeric' : undefined}
                maxLength={24}
                value={first}
                onChange={(event) => setFirst(event.target.value)}
              />
              {type === 'bt' ? (
                <input aria-label={t('step.highest')} placeholder="99" inputMode="numeric" maxLength={13} value={second} onChange={(event) => setSecond(event.target.value)} />
              ) : null}
              <p className="ivr-paths__hint" role="status">
                {twice ? t('step.twice') : t('step.rule_help')}
              </p>
              <div className="ivr-path__actions">
                <Button type="submit" variant="primary" disabled={next === null || twice}>
                  {t('step.add')}
                </Button>
                <Button onClick={() => setAdding(false)}>{t('action.cancel')}</Button>
              </div>
            </form>
          ) : (
            <Button onClick={() => setAdding(true)}>{t('step.add_result')}</Button>
          )}
          {path('else', { note: connected.includes('else') ? undefined : t('step.else_needed') })}
          {path('failed', { note: t('step.failed_help') })}
        </div>
        <Fields>
          <Field name="dial_number" label={t('step.dial')} help={t('step.dial_help')}>
            <Toggle checked={Boolean(config.dial_number)} onChange={(on) => onConfig({ dial_number: on })} />
          </Field>
        </Fields>
      </section>
    </>
  );
}

function BuilderInner({ graph, onChange }: Props) {
  const viewOnly = useViewOnly();
  const t = useT('ivr');
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [promptOptions, setPromptOptions] = useState<Array<{ id: string; name: string }>>([]);
  const [announcementOptions, setAnnouncementOptions] = useState<Array<{ id: string; name: string }>>([]);
  const [mohOptions, setMohOptions] = useState<Array<{ id: string; name: string }>>([]);
  const [destCatalog, setDestCatalog] = useState<DestinationCategory[]>([]);
  const [steps, setSteps] = useState<CallStep[]>([]);
  const [linking, setLinking] = useState<PortRef | null>(null);
  const [addMenu, setAddMenu] = useState<PortRef | null>(null);
  const paletteDragRef = useRef(false);
  const [nodes, setNodes, onNodesChange] = useNodesState(toFlowNodes(graph));
  const [edges, setEdges, onEdgesChange] = useEdgesState(toFlowEdges(graph.edges));
  const { screenToFlowPosition, setCenter, getZoom, fitView } = useReactFlow();

  useEffect(() => {
    void Promise.all([
      api('GET', '/api/v1/prompts'),
      api('GET', '/api/v1/announcements'),
      api('GET', '/api/v1/moh/classes'),
      api('GET', '/api/v1/destinations/catalog'),
      api('GET', '/api/v1/ivr/steps'),
    ]).then(([promptsRes, annRes, mohRes, destRes, stepsRes]) => {
      setSteps(stepsRes.ok && Array.isArray(stepsRes.data.steps) ? (stepsRes.data.steps as CallStep[]) : []);
      if (promptsRes.ok) {
        const list = (promptsRes.data.prompts as Array<{ id: string; name: string; status?: string }>) ?? [];
        setPromptOptions(
          list.filter((p) => !p.status || p.status === 'ready').map((p) => ({ id: p.id, name: p.name })),
        );
      } else {
        setPromptOptions([]);
      }
      if (annRes.ok) {
        const list = (annRes.data.announcements as Array<{ id: string; name: string; enabled?: boolean }>) ?? [];
        setAnnouncementOptions(
          list.filter((row) => row.enabled !== false).map((row) => ({ id: row.id, name: row.name })),
        );
      } else {
        setAnnouncementOptions([]);
      }
      if (mohRes.ok) {
        const list = (mohRes.data.classes as Array<{ id: string; name: string; enabled?: boolean }>) ?? [];
        setMohOptions(
          list.filter((row) => row.enabled !== false).map((row) => ({ id: row.id, name: row.name })),
        );
      } else {
        setMohOptions([]);
      }
      if (destRes.ok) {
        const list = Array.isArray(destRes.data.categories) ? (destRes.data.categories as DestinationCategory[]) : [];
        setDestCatalog(list);
      } else {
        setDestCatalog([]);
      }
    });
  }, []);

  // Names make the steps wider, so fit the board again once they are known.
  useEffect(() => {
    if (destCatalog.length > 0) {
      const timer = window.setTimeout(() => void fitView({ padding: 0.12, maxZoom: 1 }), 120);
      return () => window.clearTimeout(timer);
    }
    return undefined;
  }, [destCatalog, fitView]);

  useEffect(() => {
    function onKey(event: KeyboardEvent): void {
      if (event.key === 'Escape') {
        setLinking(null);
        setAddMenu(null);
      }
    }
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  const emit = useCallback(
    (nextNodes: Node<FlowNodeData>[], nextEdges: Edge[], entry: string | null) => {
      onChange({
        entry_node_id: entry,
        nodes: nextNodes.map((node) => ({
          id: node.id,
          kind: node.data.kind,
          label: node.data.label,
          config: node.data.config,
          canvas_x: Math.round(node.position.x),
          canvas_y: Math.round(node.position.y),
        })),
        edges: nextEdges.map((edge) => ({
          id: edge.id,
          from_node_id: edge.source,
          to_node_id: edge.target,
          match_key: edge.sourceHandle && edge.sourceHandle !== '' ? edge.sourceHandle : 'next',
        })),
      });
    },
    [onChange],
  );

  useEffect(() => {
    emit(nodes as Node<FlowNodeData>[], edges, graph.entry_node_id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [nodes, edges]);

  const isValidConnection = useCallback((connection: Connection | Edge) => {
    const source = connection.source;
    const target = connection.target;
    if (!source || !target || source === target) return false;
    if (connection.targetHandle && connection.targetHandle !== 'in') return false;
    return true;
  }, []);

  const onConnect = useCallback(
    (connection: Connection) => {
      if (!isValidConnection(connection)) return;
      const match = connection.sourceHandle && connection.sourceHandle !== '' ? connection.sourceHandle : 'next';
      setEdges((eds) => {
        const without = eds.filter((edge) => !(edge.source === connection.source && edge.sourceHandle === match));
        return addEdge(makeEdge(connection.source!, connection.target!, match), without);
      });
    },
    [isValidConnection, setEdges],
  );

  function setRoute(fromId: string, match: string, toId: string | null): void {
    setEdges((eds) => {
      const without = eds.filter((edge) => !(edge.source === fromId && (edge.sourceHandle || 'next') === match));
      if (!toId) return without;
      return [...without, makeEdge(fromId, toId, match)];
    });
  }

  function createAndWire(fromId: string, match: string, kind?: IvrNodeKind, destType?: string): void {
    const from = nodes.find((node) => node.id === fromId) as Node<FlowNodeData> | undefined;
    const id = crockfordUlid();
    const siblings = edges.filter((edge) => edge.source === fromId).length;
    const nextKind: IvrNodeKind =
      kind ??
      (match === 'next' && (from?.data.kind === 'play' || from?.data.kind === 'moh') ? 'menu' : 'destination');
    const preset = destType ? destPreset(destType) : undefined;
    const label = preset
      ? preset.name
      : from && isStepKind(from.data.kind)
        ? readRule(match) ? ruleShort(match) : stepPathTitle(match, t)
      : nextKind === 'menu'
        ? match === 'next'
          ? 'Main menu'
          : `Menu after ${pathShort(match)}`
        : match === 'timeout'
          ? 'No key pressed'
          : match === 'invalid'
            ? 'Wrong key'
            : match === 'next'
              ? KIND_LABEL[nextKind]
              : match === 'else'
                ? 'If AI cannot talk'
                : match === 'finished'
                  ? 'After AI'
                  : match === 'blocked'
                    ? 'Blocked caller'
                    : `Press ${match}`;
    const x = Math.round((from?.position.x ?? 80) + 300);
    const y = Math.round((from?.position.y ?? 80) + siblings * 110);
    const node: Node<FlowNodeData> = {
      id,
      type: 'ivr',
      position: { x, y },
      data: { kind: nextKind, label, config: defaultConfigFor(nextKind, destType), isEntry: false },
      sourcePosition: Position.Right,
      targetPosition: Position.Left,
    };
    setNodes((prev) => [...prev, node]);
    setRoute(fromId, match, id);
    setSelectedId(id);
    setAddMenu(null);
    setLinking(null);
    requestAnimationFrame(() => {
      setCenter(x + 90, y + 40, { zoom: getZoom(), duration: 180 });
    });
  }

  function pickAddKind(kind: IvrNodeKind, destType?: string): void {
    if (!addMenu) return;
    createAndWire(addMenu.nodeId, addMenu.match, kind, destType);
  }

  function placementInView(): { x: number; y: number } {
    const selected = selectedId ? nodes.find((node) => node.id === selectedId) : undefined;
    if (selected) {
      return { x: Math.round(selected.position.x + 300), y: Math.round(selected.position.y) };
    }
    const pane = document.querySelector('.ivr-builder__canvas .react-flow') as HTMLElement | null;
    if (pane) {
      const rect = pane.getBoundingClientRect();
      const center = screenToFlowPosition({
        x: rect.left + rect.width / 2,
        y: rect.top + rect.height / 2,
      });
      return { x: Math.round(center.x - 90), y: Math.round(center.y - 48) };
    }
    return { x: 80, y: 80 };
  }

  function addNode(
    kind: IvrNodeKind,
    opts?: {
      label?: string;
      asEntry?: boolean;
      position?: { x: number; y: number };
      wireToSelected?: boolean;
      destType?: string;
    },
  ): void {
    const id = crockfordUlid();
    const selected = selectedId ? (nodes.find((node) => node.id === selectedId) as Node<FlowNodeData> | undefined) : undefined;
    const wired = selected
      ? edges.filter((edge) => edge.source === selected.id).map((edge) => edge.sourceHandle || 'next')
      : [];
    const open = opts?.wireToSelected ? firstOpenPort(selected, wired, steps) : null;
    let x: number;
    let y: number;
    if (opts?.position) {
      x = Math.round(opts.position.x);
      y = Math.round(opts.position.y);
    } else if (open && selected) {
      const siblings = edges.filter((edge) => edge.source === selected.id).length;
      x = Math.round(selected.position.x + 300);
      y = Math.round(selected.position.y + siblings * 110);
    } else {
      ({ x, y } = placementInView());
    }
    const config = defaultConfigFor(kind, opts?.destType);
    const label = opts?.label ?? destPreset(opts?.destType ?? '')?.name ?? KIND_LABEL[kind];
    const makeEntry = opts?.asEntry === true || nodes.length === 0;
    const node: Node<FlowNodeData> = {
      id,
      type: 'ivr',
      position: { x, y },
      data: {
        kind,
        label,
        config,
        isEntry: makeEntry,
      },
      sourcePosition: Position.Right,
      targetPosition: Position.Left,
    };
    setNodes((prev) => {
      const next = makeEntry
        ? [...prev.map((n) => ({ ...n, data: { ...n.data, isEntry: false } })), node]
        : [...prev, node];
      return next;
    });
    if (open && selected) {
      setRoute(selected.id, open, id);
    }
    if (makeEntry) {
      onChange({
        entry_node_id: id,
        nodes: [
          ...nodes.map((n) => ({
            id: n.id,
            kind: n.data.kind,
            label: n.data.label,
            config: n.data.config,
            canvas_x: Math.round(n.position.x),
            canvas_y: Math.round(n.position.y),
          })),
          {
            id,
            kind,
            label,
            config,
            canvas_x: x,
            canvas_y: y,
          },
        ],
        edges: [
          ...edges.map((edge) => ({
            id: edge.id,
            from_node_id: edge.source,
            to_node_id: edge.target,
            match_key: edge.sourceHandle && edge.sourceHandle !== '' ? edge.sourceHandle : 'next',
          })),
          ...(open && selected
            ? [{ id: `e-${selected.id}-${open}-${id}`, from_node_id: selected.id, to_node_id: id, match_key: open }]
            : []),
        ],
      });
    }
    setSelectedId(id);
    setAddMenu(null);
    setLinking(null);
    requestAnimationFrame(() => {
      setCenter(x + 90, y + 50, { zoom: getZoom(), duration: 180 });
    });
  }

  /** Primary start action - menu node labeled Main menu, entry when canvas is empty. */
  function addMainMenu(): void {
    addNode('menu', { label: t('text.main_menu'), asEntry: nodes.length === 0, wireToSelected: nodes.length > 0 });
  }

  function onPaletteDragStart(
    event: DragEvent<HTMLButtonElement>,
    kind: IvrNodeKind,
    asStart = false,
    destType?: string,
  ): void {
    paletteDragRef.current = true;
    event.dataTransfer.setData('application/ivr-kind', kind);
    event.dataTransfer.setData('application/ivr-start', asStart ? '1' : '0');
    event.dataTransfer.setData('application/ivr-dest', destType ?? '');
    event.dataTransfer.setData('text/plain', destType ? `${kind}:${destType}` : kind);
    event.dataTransfer.effectAllowed = 'copy';
  }

  function onPaletteClick(action: () => void): void {
    if (paletteDragRef.current) {
      paletteDragRef.current = false;
      return;
    }
    action();
  }

  function onCanvasDragOver(event: DragEvent<HTMLDivElement>): void {
    event.preventDefault();
    event.dataTransfer.dropEffect = 'copy';
  }

  function onCanvasDrop(event: DragEvent<HTMLDivElement>): void {
    event.preventDefault();
    const rawKind = event.dataTransfer.getData('application/ivr-kind') || event.dataTransfer.getData('text/plain');
    const kind = (rawKind.split(':')[0] || rawKind) as IvrNodeKind;
    const destType = event.dataTransfer.getData('application/ivr-dest') || undefined;
    if (!(kind in KIND_LABEL)) return;
    const position = screenToFlowPosition({ x: event.clientX, y: event.clientY });
    const asStart = event.dataTransfer.getData('application/ivr-start') === '1';
    addNode(kind, {
      position,
      wireToSelected: true,
      asEntry: asStart && nodes.length === 0,
      destType: destType || undefined,
      label: asStart ? t('text.main_menu') : destPreset(destType ?? '')?.name,
    });
  }

  function jumpTo(id: string): void {
    const node = nodes.find((n) => n.id === id);
    if (!node) return;
    setSelectedId(id);
    setCenter(node.position.x + 90, node.position.y + 40, { zoom: getZoom(), duration: 180 });
  }

  function autoArrange(): void {
    const entry = graph.entry_node_id ?? nodes[0]?.id;
    if (!entry) return;
    const children = new Map<string, string[]>();
    for (const edge of edges) {
      const list = children.get(edge.source) ?? [];
      list.push(edge.target);
      children.set(edge.source, list);
    }
    const depth = new Map<string, number>();
    const queue: string[] = [entry];
    depth.set(entry, 0);
    while (queue.length > 0) {
      const id = queue.shift()!;
      for (const child of children.get(id) ?? []) {
        if (!depth.has(child)) {
          depth.set(child, (depth.get(id) ?? 0) + 1);
          queue.push(child);
        }
      }
    }
    for (const node of nodes) {
      if (!depth.has(node.id)) depth.set(node.id, 0);
    }
    const layers = new Map<number, string[]>();
    for (const [id, d] of depth) {
      const row = layers.get(d) ?? [];
      row.push(id);
      layers.set(d, row);
    }
    const portRank = (from: string, to: string): number => {
      const edge = edges.find((e) => e.source === from && e.target === to);
      const key = edge?.sourceHandle || 'next';
      const order = ['next', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#', 'timeout', 'invalid', 'else', 'failed', 'finished', 'blocked'];
      const idx = order.indexOf(key);
      return idx >= 0 ? idx : 12; // the answers of a script come before "anything else"
    };
    const COL = 300;
    const ROW = 170;
    setNodes((prev) =>
      prev.map((node) => {
        const d = depth.get(node.id) ?? 0;
        const row = layers.get(d) ?? [node.id];
        const sorted = [...row].sort((a, b) => {
          const ea = edges.find((e) => e.target === a && depth.get(e.source) === d - 1);
          const eb = edges.find((e) => e.target === b && depth.get(e.source) === d - 1);
          if (ea && eb && ea.source === eb.source) return portRank(ea.source, a) - portRank(eb.source, b);
          return a.localeCompare(b);
        });
        layers.set(d, sorted);
        const index = sorted.indexOf(node.id);
        const x = 48 + d * COL;
        const y = 48 + index * ROW;
        return {
          ...node,
          position: { x, y },
          sourcePosition: Position.Right,
          targetPosition: Position.Left,
        };
      }),
    );
    requestAnimationFrame(() => {
      fitView({ padding: 0.22, duration: 220 });
    });
  }

  const selected = (nodes as Node<FlowNodeData>[]).find((node) => node.id === selectedId);

  function patchSelected(patch: Partial<FlowNodeData> & { config?: Record<string, unknown> }): void {
    if (!selectedId) return;
    setNodes((prev) =>
      prev.map((node) =>
        node.id === selectedId
          ? {
              ...node,
              data: {
                ...node.data,
                ...patch,
                config: patch.config ? { ...node.data.config, ...patch.config } : node.data.config,
                isEntry: node.id === graph.entry_node_id,
              },
            }
          : node,
      ),
    );
  }

  function menuWiredTarget(match: string): string {
    if (!selectedId) return '';
    const edge = edges.find((e) => e.source === selectedId && (e.sourceHandle || 'next') === match);
    return edge?.target ?? '';
  }

  function setMenuDigits(next: string[]): void {
    const sorted = DIGIT_CHOICES.filter((d) => next.includes(d));
    patchSelected({ config: { digits: sorted } });
    if (selectedId) {
      setEdges((eds) =>
        eds.filter((edge) => {
          if (edge.source !== selectedId) return true;
          const key = edge.sourceHandle || 'next';
          if (SPECIAL_PORTS.includes(key as (typeof SPECIAL_PORTS)[number]) || key === 'next') return true;
          return sorted.includes(key);
        }),
      );
    }
  }

  const linkingFrom = linking ? (nodes as Node<FlowNodeData>[]).find((node) => node.id === linking.nodeId) : undefined;

  const agents = destCatalog.find((row) => row.type === 'ai_agent')?.targets ?? [];

  const destinationValue: DestinationValue = {
    type: String(selected?.data.config.destination_type ?? ''),
    id: (selected?.data.config.destination_id as string | null) ?? null,
    arg: (selected?.data.config.destination_arg as string | null) ?? null,
  };

  const selectedDigits =
    selected?.data.kind === 'menu'
      ? activeMenuDigits(
          selected.data.config,
          edges.filter((e) => e.source === selectedId).map((e) => e.sourceHandle || ''),
        )
      : [];

  const otherNodes = (nodes as Node<FlowNodeData>[]).filter((node) => node.id !== selectedId);

  function pathEditor(matches: string[], title: string, hint: string): ReactNode {
    if (!selectedId) return null;
    return (
      <div className="ivr-paths">
        <div className="ivr-paths__head">
          <div className="ivr-paths__title">{title}</div>
          <p className="ivr-paths__hint">{hint}</p>
        </div>
        {matches.map((match) => (
          <PathRow
            key={match}
            match={match}
            value={menuWiredTarget(match)}
            options={otherNodes}
            onChange={(toId) => setRoute(selectedId, match, toId)}
            onAdd={(kind, destType) => createAndWire(selectedId, match, kind, destType)}
            onClear={() => setRoute(selectedId, match, null)}
            onJump={jumpTo}
          />
        ))}
      </div>
    );
  }

  return (
    <BuilderChromeContext.Provider
      value={{ linking, addMenu, setLinking, setAddMenu, pickAddKind, catalog: destCatalog, steps }}
    >
    <div className={`ivr-builder${linking ? ' is-connecting' : ''}${selected ? ' has-step' : ''}`}>
      <aside className="ivr-builder__palette">
        <h3>{t('text.start')}</h3>
        <button
          type="button"
          className="ivr-palette-item ivr-palette-item--start"
          draggable
          onDragStart={(event) => onPaletteDragStart(event, 'menu', true)}
          onClick={() => onPaletteClick(() => addMainMenu())}
        >
          <span className="ivr-palette-item__name">{t('text.main_menu')}</span>
          <span className="ivr-palette-item__hint">{t('text.the_first_thing_callers_hear')}</span>
        </button>
        <h3>{t('text.send_the_call')}</h3>
        {DEST_PRESETS.map((item) => (
          <button
            key={item.destType}
            type="button"
            className={`ivr-palette-item ivr-palette-item--${item.destType}`}
            draggable
            onDragStart={(event) => onPaletteDragStart(event, 'destination', false, item.destType)}
            onClick={() =>
              onPaletteClick(() =>
                addNode('destination', { wireToSelected: true, destType: item.destType, label: item.name }),
              )
            }
          >
            <span className="ivr-palette-item__name">{item.name}</span>
            <span className="ivr-palette-item__hint">{item.hint}</span>
          </button>
        ))}
        <button
          type="button"
          className="ivr-palette-item"
          draggable
          onDragStart={(event) => onPaletteDragStart(event, 'destination')}
          onClick={() => onPaletteClick(() => addNode('destination', { wireToSelected: true }))}
        >
          <span className="ivr-palette-item__name">{t('report.kind.destination')}</span>
          <span className="ivr-palette-item__hint">{KIND_HINT.destination}</span>
        </button>
        <button
          type="button"
          className="ivr-palette-item"
          draggable
          onDragStart={(event) => onPaletteDragStart(event, 'hangup')}
          onClick={() => onPaletteClick(() => addNode('hangup', { wireToSelected: true }))}
        >
          <span className="ivr-palette-item__name">{KIND_LABEL.hangup}</span>
          <span className="ivr-palette-item__hint">{KIND_HINT.hangup}</span>
        </button>
        <h3>{t('text.more_steps')}</h3>
        {[...(agents.length > 0 ? (['ai'] as IvrNodeKind[]) : []), ...(['agi', 'dialplan'] as const).filter((kind) => steps.some((s) => s.kind === kind)), ...MORE_STEP_KINDS].map((kind) => (
          <button
            key={kind}
            type="button"
            className="ivr-palette-item"
            draggable
            onDragStart={(event) => onPaletteDragStart(event, kind)}
            onClick={() => onPaletteClick(() => addNode(kind, { wireToSelected: true }))}
          >
            <span className="ivr-palette-item__name">{KIND_LABEL[kind]}</span>
            <span className="ivr-palette-item__hint">{KIND_HINT[kind]}</span>
          </button>
        ))}
        <p className="ivr-palette-hint">
          {t('text.click_a_step_to_add_it_after_the_selected_on')}
        </p>
      </aside>

      <div className="ivr-builder__canvas" onDragOver={onCanvasDragOver} onDrop={onCanvasDrop}>
        <ReactFlow
          nodes={nodes}
          edges={edges}
          nodeTypes={nodeTypes}
          onNodesChange={onNodesChange}
          onEdgesChange={onEdgesChange}
          onConnect={onConnect}
          isValidConnection={isValidConnection}
          onDragOver={onCanvasDragOver}
          onDrop={onCanvasDrop}
          onPaneClick={() => {
            setLinking(null);
            setAddMenu(null);
          }}
          onNodeClick={(_, node) => {
            if (linking && node.id !== linking.nodeId) {
              setRoute(linking.nodeId, linking.match, node.id);
              setLinking(null);
              setSelectedId(node.id);
              return;
            }
            setSelectedId(node.id);
          }}
          onSelectionChange={({ nodes: sel }) => {
            if (!linking) setSelectedId(sel[0]?.id ?? null);
          }}
          defaultEdgeOptions={{
            type: 'smoothstep',
            style: { ...EDGE_STYLE },
            markerEnd: { ...EDGE_MARKER },
          }}
          connectionLineStyle={{ stroke: 'var(--captain-color-accent)', strokeWidth: 2.5 }}
          connectionLineType={ConnectionLineType.SmoothStep}
          fitView
          fitViewOptions={{ padding: 0.12, maxZoom: 1 }}
          minZoom={0.25}
          maxZoom={1.75}
          nodesDraggable={!viewOnly}
          nodesConnectable={!viewOnly}
          edgesReconnectable={!viewOnly}
          elementsSelectable
          panOnDrag
          zoomOnScroll
          deleteKeyCode={viewOnly ? null : ['Backspace', 'Delete']}
          proOptions={{ hideAttribution: true }}
        >
          {linking ? (
            <Panel position="top-center" className="ivr-link-banner">
              Click a step to connect <strong>{linkingFrom && isStepKind(linkingFrom.data.kind) ? stepPathTitle(linking.match, t) : pathTitle(linking.match)}</strong>. Esc to cancel.
            </Panel>
          ) : null}
          <CanvasPanels empty={nodes.length === 0} onTidy={autoArrange} />
        </ReactFlow>
      </div>

      <aside className="ivr-builder__props">
        {selected ? (
          <>
            <div className={`ivr-props-hero ivr-props-hero--${selected.data.kind}`}>
              <div className="ivr-props-hero__kind">
                Edit · {KIND_LABEL[selected.data.kind]}
                {selected.data.isEntry ? t('text.start_2') : ''}
              </div>
              <h3>{selected.data.label}</h3>
              <p className="ivr-props-hero__hint">{KIND_HINT[selected.data.kind]}</p>
              <div className="ax-row-actions">
                <Button variant="ghost" disabled={selected.data.isEntry} onClick={() => onChange({ ...graph, entry_node_id: selected.id })}>
                  {t('action.set_start')}
                </Button>
                <Button
                  variant="danger"
                  onClick={() => {
                    setNodes((prev) => prev.filter((node) => node.id !== selected.id));
                    setEdges((prev) => prev.filter((edge) => edge.source !== selected.id && edge.target !== selected.id));
                    setSelectedId(null);
                  }}
                >
                  {t('action.delete_step')}
                </Button>
              </div>
            </div>

            {selected.data.kind === 'menu' ? (
              <>
                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">1</span>
                    <div>
                      <div className="ivr-props-block__title">{t('form.hear')}</div>
                      <p className="ivr-props-block__hint">{t('text.menu_prompt_while_waiting_for_a_key')}</p>
                    </div>
                  </header>
                  <Fields>
                    <Field name="menu_prompt" label={t('label.menu_prompt')}>
                      <select
                        value={String(selected.data.config.prompt_id ?? selected.data.config.prompt ?? '')}
                        onChange={(e) => patchSelected({ config: { prompt_id: e.target.value || null } })}
                      >
                        <option value="">{t('text.silence_placeholder')}</option>
                        {promptOptions.map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Field name="label" label={t('label.name_on_canvas')}>
                      <input
                        value={selected.data.label}
                        onChange={(event) => patchSelected({ label: event.target.value })}
                      />
                    </Field>
                  </Fields>
                </section>

                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">2</span>
                    <div>
                      <div className="ivr-props-block__title">{t('aria_label.menu_keys')}</div>
                      <p className="ivr-props-block__hint">{t('text.turn_keys_on_or_off_for_this_menu')}</p>
                    </div>
                  </header>
                  <div className="ivr-routes__chips">
                    {DIGIT_CHOICES.map((digit) => {
                      const on = selectedDigits.includes(digit);
                      return (
                        <button
                          key={digit}
                          type="button"
                          className={`ivr-routes__chip ax-view-ok${on ? ' ivr-routes__chip--on' : ''}`}
                          onClick={() =>
                            setMenuDigits(on ? selectedDigits.filter((d) => d !== digit) : [...selectedDigits, digit])
                          }
                        >
                          {digit}
                        </button>
                      );
                    })}
                  </div>
                </section>

                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">3</span>
                    <div>
                      <div className="ivr-props-block__title">{t('form.keys')}</div>
                      <p className="ivr-props-block__hint">{t('text.pick_an_existing_step_or_add_a_new_one')}</p>
                    </div>
                  </header>
                  {pathEditor(selectedDigits, 'Key presses', 'One destination per key.')}
                  {pathEditor(
                    [...SPECIAL_PORTS],
                    'If they don’t press a valid key',
                    'No key = timeout. Wrong key = invalid.',
                  )}
                </section>

                <details className="ivr-more">
                  <summary>{t('text.advanced_retries_recording')}</summary>
                  <Fields>
                    <Field name="timeout_seconds" label={t('label.wait_for_key_seconds')}>
                      <input
                        type="number"
                        min={1}
                        max={60}
                        value={Number(selected.data.config.timeout_seconds ?? 10)}
                        onChange={(event) =>
                          patchSelected({ config: { timeout_seconds: Number(event.target.value) || 10 } })
                        }
                      />
                    </Field>
                    <Field name="timeout_retries" label={t('label.replay_if_no_key_times')}>
                      <input
                        type="number"
                        min={0}
                        max={9}
                        value={Number(selected.data.config.timeout_retries ?? 3)}
                        onChange={(event) =>
                          patchSelected({ config: { timeout_retries: Number(event.target.value) || 0 } })
                        }
                      />
                    </Field>
                    <Field name="timeout_prompt" label={t('label.timeout_message')}>
                      <select
                        value={String(selected.data.config.timeout_prompt_id ?? '')}
                        onChange={(e) =>
                          patchSelected({ config: { timeout_prompt_id: e.target.value || null } })
                        }
                      >
                        <option value="">{t('text.none_replay_menu')}</option>
                        {promptOptions.map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Field name="invalid_retries" label={t('label.replay_if_wrong_key_times')}>
                      <input
                        type="number"
                        min={0}
                        max={9}
                        value={Number(selected.data.config.invalid_retries ?? 3)}
                        onChange={(event) =>
                          patchSelected({ config: { invalid_retries: Number(event.target.value) || 0 } })
                        }
                      />
                    </Field>
                    <Field name="invalid_prompt" label={t('label.wrong_key_message')}>
                      <select
                        value={String(selected.data.config.invalid_prompt_id ?? '')}
                        onChange={(e) =>
                          patchSelected({ config: { invalid_prompt_id: e.target.value || null } })
                        }
                      >
                        <option value="">{t('text.none_replay_menu')}</option>
                        {promptOptions.map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Field name="direct_dial" label={t('label.allow_dialing_an_extension')}>
                      <Toggle
                        checked={Boolean(selected.data.config.direct_dial)}
                        onChange={(next) => patchSelected({ config: { direct_dial: next } })}
                      />
                    </Field>
                    <Field name="record" label={t('label.recording')}>
                      <select
                        value={String(selected.data.config.record ?? 'inherit')}
                        onChange={(event) => patchSelected({ config: { record: event.target.value } })}
                      >
                        <option value="inherit">{t('text.same_as_inbound')}</option>
                        <option value="yes">{t('text.always_record')}</option>
                        <option value="no">{t('text.never_record')}</option>
                        <option value="ondemand">{t('form.record.ondemand')}</option>
                      </select>
                    </Field>
                    <Field name="cid_prefix" label={t('form.cid_prefix')}>
                      <input
                        value={String(selected.data.config.cid_prefix ?? '')}
                        placeholder={t('placeholder.optional')}
                        onChange={(event) => patchSelected({ config: { cid_prefix: event.target.value } })}
                      />
                    </Field>
                    <Field name="alert_info" label={t('label.distinctive_ring_alert_info')}>
                      <input
                        value={String(selected.data.config.alert_info ?? '')}
                        placeholder={t('placeholder.optional')}
                        onChange={(event) => patchSelected({ config: { alert_info: event.target.value } })}
                      />
                    </Field>
                  </Fields>
                </details>
              </>
            ) : null}

            {selected.data.kind !== 'menu' ? (
              <Fields>
                <Field name="label" label={t('label.name_on_canvas')}>
                  <input
                    value={selected.data.label}
                    onChange={(event) => patchSelected({ label: event.target.value })}
                  />
                </Field>
              </Fields>
            ) : null}

            {selected.data.kind === 'play' ? (
              <>
                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">1</span>
                    <div>
                      <div className="ivr-props-block__title">{t('text.prompt')}</div>
                      <p className="ivr-props-block__hint">{t('text.audio_played_once_then_continue')}</p>
                    </div>
                  </header>
                  <Fields>
                    <Field name="play_prompt" label={t('label.prompt_to_play')}>
                      <select
                        value={String(selected.data.config.prompt_id ?? selected.data.config.prompt ?? '')}
                        onChange={(e) => patchSelected({ config: { prompt_id: e.target.value || null } })}
                      >
                        <option value="">{t('text.silence_placeholder')}</option>
                        {promptOptions.map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                  </Fields>
                </section>
                {pathEditor(['next'], 'Then go to', 'Where the call continues after the prompt.')}
              </>
            ) : null}

            {selected.data.kind === 'announcement' ? (
              <section className="ivr-props-block">
                <header className="ivr-props-block__head">
                  <span className="ivr-props-block__num">1</span>
                  <div>
                    <div className="ivr-props-block__title">{t('report.kind.announcement')}</div>
                    <p className="ivr-props-block__hint">{t('text.plays_then_follows_that_announcement_s_routi')}</p>
                  </div>
                </header>
                <Fields>
                  <Field name="announcement" label={t('report.kind.announcement')}>
                    <select
                      value={String(selected.data.config.announcement_id ?? '')}
                      onChange={(e) => patchSelected({ config: { announcement_id: e.target.value || null } })}
                    >
                      <option value="">{t('text.select_announcement')}</option>
                      {announcementOptions.map((row) => (
                        <option key={row.id} value={row.id}>
                          {row.name}
                        </option>
                      ))}
                    </select>
                  </Field>
                </Fields>
                <details className="ivr-more">
                  <summary>{t('form.advanced')}</summary>
                  <Fields>
                    <Field
                      name="return_to_ivr"
                      label={t('label.return_to_this_ivr_after')}
                      help={t('help.sets_a_return_point_so_announcements_that_re')}
                    >
                      <Toggle
                        checked={Boolean(selected.data.config.return_to_ivr)}
                        onChange={(next) => patchSelected({ config: { return_to_ivr: next } })}
                      />
                    </Field>
                  </Fields>
                </details>
              </section>
            ) : null}

            {selected.data.kind === 'moh' ? (
              <>
                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">1</span>
                    <div>
                      <div className="ivr-props-block__title">{t('form.moh')}</div>
                      <p className="ivr-props-block__hint">{t('text.class_used_while_the_call_continues')}</p>
                    </div>
                  </header>
                  <Fields>
                    <Field name="moh" label={t('label.music_class')}>
                      <select
                        value={String(selected.data.config.moh_class_id ?? '')}
                        onChange={(e) => patchSelected({ config: { moh_class_id: e.target.value || null } })}
                      >
                        <option value="">{t('text.default')}</option>
                        {mohOptions.map((row) => (
                          <option key={row.id} value={row.id}>
                            {row.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                  </Fields>
                </section>
                {pathEditor(['next'], 'Then go to', 'Where the call continues after setting music.')}
              </>
            ) : null}

            {selected.data.kind === 'destination' ? (
              <section className="ivr-props-block">
                <header className="ivr-props-block__head">
                  <span className="ivr-props-block__num">1</span>
                  <div>
                    <div className="ivr-props-block__title">
                      {destPreset(String(selected.data.config.destination_type ?? ''))?.name ?? t('text.send_the_call')}
                    </div>
                    <p className="ivr-props-block__hint">
                      {destPreset(String(selected.data.config.destination_type ?? ''))?.hint ??
                        t('text.extension_hangup_another_ivr_and_more')}
                    </p>
                  </div>
                </header>
                <Fields>
                  <Field
                    name="destination"
                    label={destPreset(String(selected.data.config.destination_type ?? ''))?.pick ?? t('label.send_the_caller_to')}
                  >
                    <DestinationPicker
                      value={destinationValue}
                      lockType={
                        destPreset(String(selected.data.config.destination_type ?? ''))
                          ? String(selected.data.config.destination_type)
                          : undefined
                      }
                      targetLabel={destPreset(String(selected.data.config.destination_type ?? ''))?.pick}
                      onChange={(next) => {
                        const named = destTargetName(destCatalog, next.type, next.id);
                        const generic = destPreset(String(selected.data.config.destination_type ?? ''))?.name
                          ?? KIND_LABEL.destination;
                        patchSelected({
                          label:
                            named && (selected.data.label === generic || selected.data.label === KIND_LABEL.destination)
                              ? named
                              : selected.data.label,
                          config: {
                            destination_type: next.type,
                            destination_id: next.id,
                            destination_arg: next.arg,
                          },
                        });
                      }}
                    />
                  </Field>
                </Fields>
                <details className="ivr-more">
                  <summary>{t('form.advanced')}</summary>
                  <Fields>
                    <Field name="return_to_ivr" label={t('label.return_to_this_ivr_after')}>
                      <Toggle
                        checked={Boolean(selected.data.config.return_to_ivr)}
                        onChange={(next) => patchSelected({ config: { return_to_ivr: next } })}
                      />
                    </Field>
                  </Fields>
                </details>
              </section>
            ) : null}

            {selected.data.kind === 'ai' ? (
              <>
                <section className="ivr-props-block">
                  <header className="ivr-props-block__head">
                    <span className="ivr-props-block__num">1</span>
                    <div>
                      <div className="ivr-props-block__title">{t('report.kind.ai')}</div>
                      <p className="ivr-props-block__hint">{t('text.the_agent_talks_with_the_caller_and_can_tran')}</p>
                    </div>
                  </header>
                  <Fields>
                    <Field
                      name="ai_agent"
                      label={t('label.voice_agent')}
                      help={t('help.ai_step_agent')}
                    >
                      <select
                        value={String(selected.data.config.destination_id ?? '')}
                        onChange={(event) => patchSelected({ config: { destination_id: event.target.value || null } })}
                      >
                        <option value="">{t('option.choose_a_voice_agent')}</option>
                        {agents.map((row) => (
                          <option key={row.id} value={row.id}>
                            {row.label}
                          </option>
                        ))}
                      </select>
                    </Field>
                  </Fields>
                </section>
                <p className="ivr-props-note">{t('help.ai_fallback')}</p>
                <details className="ivr-more" open={AI_PORTS.some((key) => menuWiredTarget(key) !== '') || undefined}>
                  <summary>{t('label.ai_more')}</summary>
                  {pathEditor([...AI_PORTS], t('label.ai_paths'), t('help.ai_paths'))}
                </details>
              </>
            ) : null}

            {isStepKind(selected.data.kind) ? (
              <StepSettings
                key={selected.id}
                kind={selected.data.kind}
                config={selected.data.config}
                steps={steps}
                prompts={promptOptions}
                connected={edges.filter((e) => e.source === selected.id).map((e) => e.sourceHandle || 'next')}
                onChoose={(id) => {
                  const name = steps.find((s) => s.id === id)?.name;
                  const named = steps.some((s) => s.name === selected.data.label) || selected.data.label === KIND_LABEL[selected.data.kind];
                  patchSelected({ label: name && named ? name : selected.data.label, config: { step_id: id, rules: [] } });
                }}
                onConfig={(config) => patchSelected({ config })}
                path={(match, extra) => (
                  <PathRow
                    key={match}
                    match={match}
                    {...extra}
                    title={stepPathTitle(match, t)}
                    optional={match !== 'else'}
                    value={menuWiredTarget(match)}
                    options={otherNodes}
                    onChange={(toId) => setRoute(selected.id, match, toId)}
                    onAdd={(kind, destType) => createAndWire(selected.id, match, kind, destType)}
                    onClear={() => setRoute(selected.id, match, null)}
                    onJump={jumpTo}
                  />
                )}
                onRemoveLine={(match) => setRoute(selected.id, match, null)}
              />
            ) : null}

            {selected.data.kind === 'hangup' ? (
              <p className="ivr-props-note">{t('text.this_step_ends_the_call_no_further_paths')}</p>
            ) : null}
          </>
        ) : null}
      </aside>

    </div>
    </BuilderChromeContext.Provider>
  );
}

export function IvrBuilder(props: Props) {
  return (
    <ReactFlowProvider>
      <BuilderInner {...props} />
    </ReactFlowProvider>
  );
}
