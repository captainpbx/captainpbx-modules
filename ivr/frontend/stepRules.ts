/** A script or a piece of dialplan from Captain Forge that this organization may use. */
export type CallStep = { kind: 'agi' | 'dialplan'; id: string; name: string; results: string[]; asks: boolean };

type GraphLike = {
  nodes: Array<{ id: string; kind: string; label: string }>;
  edges: Array<{ from_node_id: string; to_node_id: string }>;
};

const RULE = /^(?:(is|sw):([A-Za-z0-9_-]{1,24})|bt:(-?\d{1,12}):(-?\d{1,12}))$/;

export type Rule = { type: 'is' | 'sw'; word: string } | { type: 'bt'; from: number; to: number };

export function isStepKind(kind: string): kind is 'agi' | 'dialplan' {
  return kind === 'agi' || kind === 'dialplan';
}

/** The match key of a line, read back. Null for "else", "failed" and everything that is no rule. */
export function readRule(key: string): Rule | null {
  const m = RULE.exec(key);
  if (!m) return null;
  return m[1] ? { type: m[1] as 'is' | 'sw', word: m[2] ?? '' } : { type: 'bt', from: Number(m[3]), to: Number(m[4]) };
}

/** Null when the person has not typed something usable yet. */
export function makeRule(type: Rule['type'], first: string, second: string): string | null {
  let key = `${type}:${first.trim()}`;
  if (type === 'bt') {
    const [a, b] = [first.trim(), second.trim()];
    if (a === '' || b === '') return null;
    key = Number(a) <= Number(b) ? `bt:${a}:${b}` : `bt:${b}:${a}`;
  }
  return readRule(key) ? key : null;
}

/** The closest rule comes first: a word, then the longest start, then the smallest range. The server sorts the same way. */
function rank(key: string): [number, number] {
  const rule = readRule(key);
  if (rule?.type === 'bt') return [2, Math.abs(rule.to - rule.from)];
  return rule?.type === 'sw' ? [1, -rule.word.length] : [0, 0];
}

function unique(keys: string[]): string[] {
  const seen = new Set<string>();
  return keys.filter((key) => {
    const low = key.toLowerCase();
    return readRule(key) !== null && !seen.has(low) && seen.add(low) !== undefined;
  });
}

/** Every answer of a step that can have its own line: connected ones, own rules, and what the script says it gives back. */
export function rulesOf(config: Record<string, unknown>, connected: string[], step: CallStep | undefined): string[] {
  const own = Array.isArray(config.rules) ? config.rules.map(String) : [];
  const all = unique([...connected, ...own, ...(step?.results ?? []).map((word) => `is:${word}`)]);
  return all
    .map((key, at) => ({ key, at, rank: rank(key) }))
    .sort((a, b) => a.rank[0] - b.rank[0] || a.rank[1] - b.rank[1] || a.at - b.at)
    .map((x) => x.key);
}

/** True when a line waits for a word the script does not list. It still works, but may be out of date. */
export function isUnlisted(key: string, step: CallStep | undefined): boolean {
  const rule = readRule(key);
  return rule?.type === 'is' && step !== undefined && step.results.length > 0 && !step.results.some((word) => word.toLowerCase() === rule.word.toLowerCase());
}

/** Short words for the board: vip, 90…, 1–99. */
export function ruleShort(key: string): string {
  const rule = readRule(key);
  if (rule === null) return key;
  if (rule.type === 'bt') return `${rule.from}–${rule.to}`;
  return rule.type === 'sw' ? `${rule.word}…` : rule.word;
}

/** Names of the steps that form a circle no caller can leave by pressing a key. Empty when there is none. */
export function findCircle(graph: GraphLike): string[] {
  const nodes = new Map(graph.nodes.filter((n) => n.kind !== 'menu' && n.kind !== 'ai').map((n) => [n.id, n]));
  const state = new Map<string, 'open' | 'done'>();
  const path: string[] = [];
  const visit = (id: string): string[] => {
    state.set(id, 'open');
    path.push(id);
    for (const edge of graph.edges) {
      if (edge.from_node_id !== id || !nodes.has(edge.to_node_id)) continue;
      if (state.get(edge.to_node_id) === 'open') {
        const circle = path.slice(path.indexOf(edge.to_node_id)).map((x) => nodes.get(x)!);
        if (circle.some((n) => isStepKind(n.kind))) return circle.map((n) => n.label);
      } else if (!state.has(edge.to_node_id)) {
        const found = visit(edge.to_node_id);
        if (found.length > 0) return found;
      }
    }
    path.pop();
    state.set(id, 'done');
    return [];
  };
  for (const id of nodes.keys()) {
    const found = state.has(id) ? [] : visit(id);
    if (found.length > 0) return found;
  }
  return [];
}
