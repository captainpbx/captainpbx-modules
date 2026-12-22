import type { DestinationValue } from '@captaincore/ui';
import type { IvrGraph, IvrGraphEdge, IvrGraphNode } from './IvrBuilder';
import { isStepKind } from './stepRules';

export type IvrEditorMode = 'canvas' | 'form';

export type DigitRoute = {
  digit: string;
  label: string;
  destination: DestinationValue;
  return_to_ivr: boolean;
  moh_class_id: string;
  /** Set when the path goes to a voice agent, script or dialplan, which is edited on the canvas. */
  ai?: boolean;
};

export type IvrFormState = {
  welcome_prompt_id: string;
  menu_prompt_id: string;
  timeout_prompt_id: string;
  invalid_prompt_id: string;
  timeout_seconds: number;
  timeout_retries: number;
  invalid_retries: number;
  direct_dial: boolean;
  record: string;
  cid_prefix: string;
  alert_info: string;
  digits: DigitRoute[];
  timeout: Omit<DigitRoute, 'digit'>;
  invalid: Omit<DigitRoute, 'digit'>;
  /** True when more than one menu exists - form edits the primary menu; extras stay on canvas. */
  complex: boolean;
  menu_count: number;
};

const DIGIT_ORDER = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'] as const;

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

function emptyDest(): DestinationValue {
  return { type: 'hangup', id: null, arg: null };
}

function promptIdOf(node: IvrGraphNode | undefined): string {
  if (!node) return '';
  const a = node.config.prompt_id;
  const b = node.config.prompt;
  if (typeof a === 'string' && a !== '') return a;
  if (typeof b === 'string' && b !== '') return b;
  return '';
}

function destFromNode(node: IvrGraphNode | undefined): DestinationValue {
  if (!node) return emptyDest();
  if (node.kind === 'announcement') {
    return {
      type: 'announcement',
      id: (node.config.announcement_id as string | null) ?? null,
      arg: null,
    };
  }
  if (node.kind === 'hangup') {
    return { type: 'hangup', id: null, arg: null };
  }
  if (node.kind !== 'destination') {
    return emptyDest();
  }
  return {
    type: String(node.config.destination_type ?? 'hangup') || 'hangup',
    id: (node.config.destination_id as string | null) ?? null,
    arg: (node.config.destination_arg as string | null) ?? null,
  };
}

/** Steps the form shows but only the canvas can change. */
function canvasOnly(node: IvrGraphNode | undefined): boolean {
  return node !== undefined && (node.kind === 'ai' || isStepKind(node.kind));
}

export function findPrimaryMenu(graph: IvrGraph): IvrGraphNode | null {
  const menus = graph.nodes.filter((n) => n.kind === 'menu');
  if (menus.length === 0) {
    return null;
  }
  const entry = graph.nodes.find((n) => n.id === graph.entry_node_id);
  if (entry?.kind === 'menu') {
    return entry;
  }
  if (entry?.kind === 'play') {
    const next = graph.edges.find(
      (e) => e.from_node_id === entry.id && (e.match_key === 'next' || e.match_key === 'default'),
    );
    const menu = menus.find((m) => m.id === next?.to_node_id);
    if (menu) {
      return menu;
    }
  }
  return menus[0] ?? null;
}

function findWelcomePlay(graph: IvrGraph, menu: IvrGraphNode | null): IvrGraphNode | null {
  if (!menu) {
    const entry = graph.nodes.find((n) => n.id === graph.entry_node_id);
    if (entry?.kind === 'play') {
      return entry;
    }
    return null;
  }
  const into = graph.edges.find(
    (e) => e.to_node_id === menu.id && (e.match_key === 'next' || e.match_key === 'default'),
  );
  if (into) {
    const play = graph.nodes.find((n) => n.id === into.from_node_id && n.kind === 'play');
    if (play) return play;
  }
  const entry = graph.nodes.find((n) => n.id === graph.entry_node_id);
  if (entry?.kind === 'play') {
    return entry;
  }
  return null;
}

function edgeTarget(graph: IvrGraph, from: string, match: string): IvrGraphNode | undefined {
  const edge = graph.edges.find((e) => e.from_node_id === from && e.match_key === match);
  return edge ? graph.nodes.find((n) => n.id === edge.to_node_id) : undefined;
}

/** Nodes owned by the primary Welcome → Menu → digit/timeout/invalid skeleton. */
export function primarySkeletonIds(graph: IvrGraph): Set<string> {
  const ids = new Set<string>();
  const menu = findPrimaryMenu(graph);
  const welcome = findWelcomePlay(graph, menu);
  if (welcome) ids.add(welcome.id);
  if (menu) {
    ids.add(menu.id);
    for (const edge of graph.edges) {
      if (edge.from_node_id === menu.id) {
        ids.add(edge.to_node_id);
      }
    }
  }
  return ids;
}

function emptyForm(menuCount: number, complex: boolean): IvrFormState {
  return {
    welcome_prompt_id: '',
    menu_prompt_id: '',
    timeout_prompt_id: '',
    invalid_prompt_id: '',
    timeout_seconds: 10,
    timeout_retries: 3,
    invalid_retries: 3,
    direct_dial: false,
    record: 'inherit',
    cid_prefix: '',
    alert_info: '',
    digits: [
      { digit: '1', label: 'Press 1', destination: emptyDest(), return_to_ivr: false, moh_class_id: '' },
      { digit: '2', label: 'Press 2', destination: emptyDest(), return_to_ivr: false, moh_class_id: '' },
    ],
    timeout: { label: 'On timeout', destination: emptyDest(), return_to_ivr: false, moh_class_id: '' },
    invalid: { label: 'On wrong key', destination: emptyDest(), return_to_ivr: false, moh_class_id: '' },
    complex,
    menu_count: menuCount,
  };
}

export function graphToForm(graph: IvrGraph): IvrFormState {
  const menuCount = graph.nodes.filter((n) => n.kind === 'menu').length;
  const menu = findPrimaryMenu(graph);
  const welcome = findWelcomePlay(graph, menu);
  const complex = menuCount > 1;

  if (!menu) {
    const base = emptyForm(menuCount, complex || graph.nodes.length > 0);
    if (welcome) {
      base.welcome_prompt_id = promptIdOf(welcome);
    }
    return base;
  }

  const digitList = Array.isArray(menu.config.digits)
    ? (menu.config.digits as string[]).filter((d) => /^[0-9*#]$/.test(d))
    : [];
  const fromEdges = graph.edges
    .filter((e) => e.from_node_id === menu.id && /^[0-9*#]$/.test(e.match_key))
    .map((e) => e.match_key);
  const orderedDigits = DIGIT_ORDER.filter((d) => digitList.includes(d) || fromEdges.includes(d));
  const digits: DigitRoute[] = (orderedDigits.length > 0 ? orderedDigits : (['1', '2'] as const)).map((digit) => {
    const destNode = edgeTarget(graph, menu.id, digit);
    return {
      digit,
      label: destNode?.label || `Press ${digit}`,
      destination: destFromNode(destNode),
      ai: canvasOnly(destNode),
      return_to_ivr: Boolean(destNode?.config.return_to_ivr),
      moh_class_id: String(destNode?.config.moh_class_id ?? ''),
    };
  });

  const timeoutNode = edgeTarget(graph, menu.id, 'timeout');
  const invalidNode = edgeTarget(graph, menu.id, 'invalid');

  return {
    welcome_prompt_id: promptIdOf(welcome ?? undefined),
    menu_prompt_id: promptIdOf(menu),
    timeout_prompt_id: String(menu.config.timeout_prompt_id ?? ''),
    invalid_prompt_id: String(menu.config.invalid_prompt_id ?? ''),
    timeout_seconds: Number(menu.config.timeout_seconds ?? 10) || 10,
    timeout_retries: Number(menu.config.timeout_retries ?? 3) || 0,
    invalid_retries: Number(menu.config.invalid_retries ?? 3) || 0,
    direct_dial: Boolean(menu.config.direct_dial),
    record: String(menu.config.record ?? 'inherit'),
    cid_prefix: String(menu.config.cid_prefix ?? ''),
    alert_info: String(menu.config.alert_info ?? ''),
    digits,
    timeout: {
      label: timeoutNode?.label || 'On timeout',
      destination: destFromNode(timeoutNode),
      ai: canvasOnly(timeoutNode),
      return_to_ivr: Boolean(timeoutNode?.config.return_to_ivr),
      moh_class_id: String(timeoutNode?.config.moh_class_id ?? ''),
    },
    invalid: {
      label: invalidNode?.label || 'On wrong key',
      destination: destFromNode(invalidNode),
      ai: canvasOnly(invalidNode),
      return_to_ivr: Boolean(invalidNode?.config.return_to_ivr),
      moh_class_id: String(invalidNode?.config.moh_class_id ?? ''),
    },
    complex,
    menu_count: menuCount,
  };
}

function destConfig(route: { destination: DestinationValue; return_to_ivr: boolean; moh_class_id: string }) {
  return {
    destination_type: route.destination.type || 'hangup',
    destination_id: route.destination.id,
    destination_arg: route.destination.arg,
    return_to_ivr: route.return_to_ivr,
    moh_class_id: route.moh_class_id || null,
  };
}

/**
 * Write form fields into the graph as Welcome → Menu → destinations.
 * Preserves canvas-only nodes (extra menus, MOH, announcements) outside the primary skeleton.
 */
export function formToGraph(form: IvrFormState, previous: IvrGraph): IvrGraph {
  const oldPrimary = primarySkeletonIds(previous);
  const prevMenu = findPrimaryMenu(previous);
  const prevWelcome = findWelcomePlay(previous, prevMenu);
  const playId = prevWelcome?.id ?? crockfordUlid();
  const menuId = prevMenu?.id ?? crockfordUlid();

  const reuseDest = (match: string, label: string): string => {
    const edge = previous.edges.find((e) => e.from_node_id === menuId && e.match_key === match);
    if (edge?.to_node_id) {
      return edge.to_node_id;
    }
    const byLabel = previous.nodes.find(
      (n) => (n.kind === 'destination' || n.kind === 'announcement' || n.kind === 'hangup') && n.label === label,
    );
    return byLabel?.id ?? crockfordUlid();
  };

  const digitNodes = form.digits.map((row) => ({ id: reuseDest(row.digit, row.label), row }));
  const timeoutId = reuseDest('timeout', form.timeout.label);
  const invalidId = reuseDest('invalid', form.invalid.label);

  const coreNodes: IvrGraphNode[] = [
    {
      id: playId,
      kind: 'play',
      label: prevWelcome?.label || 'Welcome',
      config: { prompt_id: form.welcome_prompt_id || null },
      canvas_x: prevWelcome?.canvas_x ?? 420,
      canvas_y: prevWelcome?.canvas_y ?? 40,
    },
    {
      id: menuId,
      kind: 'menu',
      label: prevMenu?.label || 'Main menu',
      config: {
        prompt_id: form.menu_prompt_id || null,
        timeout_prompt_id: form.timeout_prompt_id || null,
        invalid_prompt_id: form.invalid_prompt_id || null,
        timeout_seconds: form.timeout_seconds,
        timeout_retries: form.timeout_retries,
        invalid_retries: form.invalid_retries,
        direct_dial: form.direct_dial,
        record: form.record,
        cid_prefix: form.cid_prefix,
        alert_info: form.alert_info,
        digits: form.digits.map((d) => d.digit),
      },
      canvas_x: prevMenu?.canvas_x ?? 380,
      canvas_y: prevMenu?.canvas_y ?? 200,
    },
  ];

  let x = 40;
  for (const { id, row } of digitNodes) {
    const prev = previous.nodes.find((n) => n.id === id);
    coreNodes.push({
      id,
      kind: 'destination',
      label: row.label || `Press ${row.digit}`,
      config: destConfig(row),
      canvas_x: prev?.canvas_x ?? x,
      canvas_y: prev?.canvas_y ?? 420,
    });
    x += 220;
  }
  const prevTimeout = previous.nodes.find((n) => n.id === timeoutId);
  coreNodes.push({
    id: timeoutId,
    kind: 'destination',
    label: form.timeout.label || 'On timeout',
    config: destConfig(form.timeout),
    canvas_x: prevTimeout?.canvas_x ?? x,
    canvas_y: prevTimeout?.canvas_y ?? 420,
  });
  x += 220;
  const prevInvalid = previous.nodes.find((n) => n.id === invalidId);
  coreNodes.push({
    id: invalidId,
    kind: 'destination',
    label: form.invalid.label || 'On wrong key',
    config: destConfig(form.invalid),
    canvas_x: prevInvalid?.canvas_x ?? x,
    canvas_y: prevInvalid?.canvas_y ?? 420,
  });

  // Voice agents, scripts and dialplan keep their own settings and paths; the form only shows them.
  const aiIds = new Set(previous.nodes.filter((n) => canvasOnly(n)).map((n) => n.id));
  for (let i = 0; i < coreNodes.length; i++) {
    const kept = aiIds.has(coreNodes[i]!.id) ? previous.nodes.find((n) => n.id === coreNodes[i]!.id) : undefined;
    if (kept) coreNodes[i] = { ...kept, label: coreNodes[i]!.label || kept.label };
  }

  const coreIds = new Set(coreNodes.map((n) => n.id));
  const keep = new Set(previous.edges.filter((e) => aiIds.has(e.from_node_id)).map((e) => e.to_node_id));
  const extras = previous.nodes.filter((n) => (!oldPrimary.has(n.id) || keep.has(n.id)) && !coreIds.has(n.id));
  const nodes = [...coreNodes, ...extras];

  const coreEdges: IvrGraphEdge[] = [
    {
      from_node_id: playId,
      to_node_id:
        previous.edges.find((e) => e.from_node_id === playId && e.match_key === 'next' && aiIds.has(e.to_node_id))?.to_node_id ?? menuId,
      match_key: 'next',
    },
    ...digitNodes.map(({ id, row }) => ({
      from_node_id: menuId,
      to_node_id: id,
      match_key: row.digit,
    })),
    { from_node_id: menuId, to_node_id: timeoutId, match_key: 'timeout' },
    { from_node_id: menuId, to_node_id: invalidId, match_key: 'invalid' },
  ];

  const nodeIdSet = new Set(nodes.map((n) => n.id));
  const extraEdges = previous.edges.filter((e) => {
    if (aiIds.has(e.from_node_id)) {
      return nodeIdSet.has(e.from_node_id) && nodeIdSet.has(e.to_node_id);
    }
    if (oldPrimary.has(e.from_node_id) || oldPrimary.has(e.to_node_id)) {
      return false;
    }
    return nodeIdSet.has(e.from_node_id) && nodeIdSet.has(e.to_node_id);
  });

  let entry = previous.entry_node_id;
  if (!entry || !nodeIdSet.has(entry) || oldPrimary.has(entry)) {
    entry = playId;
  }

  return {
    entry_node_id: entry,
    nodes,
    edges: [...coreEdges, ...extraEdges],
  };
}
