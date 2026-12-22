export type Problem = { code: string; line: number; name: string; text?: string };
export type FileRow = { file: string; left_out: number; saved_by: string | null; updated_at: string | null };
export type FileText = {
  file: string;
  contents: string;
  version: number;
  saved_by: string | null;
  updated_at: string | null;
  can_undo: boolean;
  problems: Problem[];
  ours: string;
};
export type Part = 'config' | 'agi' | 'dialplan';
export type SaveResult = { status: 'applied' | 'blocked' | 'warning'; problems: Problem[]; warnings: Problem[] };
export type BlankType = 'text' | 'number' | 'choice' | 'target';
export type Blank = { name: string; label?: string; type: BlankType; default?: string; options?: string[]; min?: number; max?: number; pattern?: string };
/** Ready-made templates carry no name: their words are in the language file. */
export type Template = { id: string; name?: string; description?: string; file: string; text: string; fields: Blank[]; results?: string[]; starter?: boolean };
export type Target = { id: string; kind: 'trunk' | 'phone'; label: string; organization: string };
export type TemplateDraft = { name: string; description: string; file: string; text: string; fields: Blank[]; results?: string[] };

export const ALL_TRUNKS = '*trunks';
export const ALL_PHONES = '*phones';

/** The text a template gives, shown while the person fills in the blanks. The server fills it again on Add. */
export function fillText(template: Template, values: Record<string, string>, targets: Target[]): string {
  let texts = [template.text];
  for (const field of template.fields) {
    const value = (values[field.name] ?? '').trim();
    let all = [value];
    if (field.type === 'target' && (value === ALL_TRUNKS || value === ALL_PHONES)) {
      all = targets.filter((x) => x.kind === (value === ALL_TRUNKS ? 'trunk' : 'phone')).map((x) => x.id);
    }
    texts = all.flatMap((one) => texts.map((text) => (one === '' ? text : text.split(`{{${field.name}}}`).join(one))));
  }
  return texts.join('\n\n');
}

/** Puts new text under what is already in the file. */
export function appendText(before: string, added: string): string {
  return before.trim() === '' ? added : `${before.replace(/\s+$/, '')}\n\n${added}`;
}

export type LineKind = 'section' | 'comment' | 'setting';

export function lineKind(line: string, comments?: readonly string[]): LineKind {
  const text = line.trim();
  if (comments) {
    return comments.some((mark) => text.startsWith(mark)) ? 'comment' : 'setting';
  }
  return text.startsWith('[') ? 'section' : text.startsWith(';') ? 'comment' : 'setting';
}

/** A value in someone's text that can become a question in their template. */
export type Candidate = { id: string; name: string; shown: string; value: string; type: BlankType; suggested: boolean; lines: number[] };

const SECRET = /(password|secret|passwd|md5_cred|token|pin)/i;
const BLANK = /\{\{|[;[\]{}#]/;

export function findCandidates(text: string, targets: Target[]): Candidate[] {
  const ids = new Set(targets.map((x) => x.id));
  const found = new Map<string, Candidate>();
  const names = new Set([...text.matchAll(/\{\{([a-z][a-z0-9_]*)\}\}/g)].map((m) => m[1]));
  const add = (id: string, wish: string, more: Omit<Candidate, 'id' | 'name' | 'lines'>, line: number): void => {
    const known = found.get(id);
    if (known) {
      known.lines.push(line);
      return;
    }
    const base = wish.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^[^a-z]+/, '').slice(0, 26) || 'value';
    let name = base;
    for (let n = 2; names.has(name); n++) {
      name = `${base}_${n}`;
    }
    names.add(name);
    found.set(id, { id, name, ...more, lines: [line] });
  };
  text.split('\n').forEach((line, i) => {
    const section = /^\s*\[([^[\]]+)\]/.exec(line)?.[1]?.trim();
    if (section !== undefined) {
      if (ids.has(section)) {
        add(`[${section}`, 'who', { shown: section, value: section, type: 'target', suggested: true }, i);
      }
      return;
    }
    const part = splitSetting(line);
    if (part && part.value !== '' && part.key.toLowerCase() !== 'type' && !BLANK.test(part.value)) {
      const type = /^\d{1,9}$/.test(part.value) ? 'number' : 'text';
      add(`${part.key}=${part.value}`, part.key, { shown: `${part.key} = ${part.value}`, value: part.value, type, suggested: SECRET.test(part.key) }, i);
    }
  });
  return [...found.values()];
}

/** The first context gets a free name in every copy, the others are named after it. */
export function contextBlanks(text: string): string {
  const names = [...new Set([...text.matchAll(/^[ \t]*\[([^\]\n]+)\]/gm)].map((m) => (m[1] ?? '').trim()))].filter((name) => !name.includes('{{'));
  const main = text.includes('{{context}}') ? undefined : names[0];
  // Longest first, so a name that starts like another one is not cut in two.
  return [...names]
    .sort((a, b) => b.length - a.length)
    .reduce((out, name) => out.replace(new RegExp(`(?<![\\w-])${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\\w-])`, 'g'), name === main ? '{{context}}' : `{{context}}-${name}`), text);
}

const CODE_VALUES = [
  /["'](https?:\/\/[^"'\s\\`$]{4,400})["']/g,
  /([A-Za-z_][A-Za-z0-9_]*)["']?\s*(?:=>?|:)\s*["']([^"'\\`$]{2,200})["']/g,
  /([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(\d{3,9})\b/g,
];

/** Values in a script or in dialplan that can become a question: addresses, texts with a name, and longer numbers. */
export function findCodeCandidates(text: string, part: 'agi' | 'dialplan'): Candidate[] {
  const found = new Map<string, Candidate>();
  const names = new Set(['context', ...[...text.matchAll(/\{\{([a-z][a-z0-9_]*)\}\}/g)].map((m) => m[1] ?? '')]);
  const add = (value: string, wish: string, at: number): void => {
    const known = found.get(value);
    if (known) {
      known.lines.push(at);
      return;
    }
    if (value.includes('{{') || value.startsWith('#')) {
      return;
    }
    const base = wish.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^[^a-z]+/, '').slice(0, 26) || 'value';
    let name = base;
    for (let n = 2; names.has(name); n++) {
      name = `${base}_${n}`;
    }
    names.add(name);
    found.set(value, { id: value, name, shown: value, value, type: /^\d{1,9}$/.test(value) ? 'number' : 'text', suggested: SECRET.test(wish) || /^https?:/.test(value), lines: [at] });
  };
  text.split('\n').forEach((line, i) => {
    if (part === 'dialplan') {
      for (const m of line.replace(/;.*$/, '').matchAll(/(?<![\w{.-])(\d{3,20})(?![\w.-])/g)) {
        add(m[1] ?? '', 'number', i);
      }
      return;
    }
    for (const m of line.matchAll(CODE_VALUES[0]!)) {
      add(m[1] ?? '', 'address', i);
    }
    for (const pattern of CODE_VALUES.slice(1)) {
      for (const m of line.matchAll(pattern)) {
        add(m[2] ?? '', /^https?:/.test(m[2] ?? '') ? 'address' : (m[1] ?? ''), i);
      }
    }
  });
  return [...found.values()].slice(0, 40);
}

/** Replaces the chosen values everywhere on the lines they were found on. */
export function withCodeBlanks(text: string, chosen: Candidate[]): string {
  const lines = text.split('\n');
  for (const one of [...chosen].sort((a, b) => b.value.length - a.value.length)) {
    const whole = new RegExp(`(?<!\\w)${one.value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?!\\w)`, 'g');
    for (const i of one.lines) {
      lines[i] = (lines[i] ?? '').replace(whole, `{{${one.name}}}`);
    }
  }
  return lines.join('\n');
}

function splitSetting(line: string): { before: string; key: string; value: string; after: string } | null {
  if (lineKind(line) !== 'setting') {
    return null;
  }
  const m = /^(\s*([^=\s][^=]*?)\s*=>?\s*)(.*?)(\s*(?:;.*)?)$/.exec(line);
  return m ? { before: m[1] ?? '', key: m[2] ?? '', value: m[3] ?? '', after: m[4] ?? '' } : null;
}

/** Replaces the chosen values with blanks. A chosen value is not kept in the template. */
export function withBlanks(text: string, chosen: Candidate[]): string {
  const lines = text.split('\n');
  for (const one of chosen) {
    for (const i of one.lines) {
      const line = lines[i] ?? '';
      if (one.type === 'target') {
        lines[i] = line.replace(`[${one.value}]`, `[{{${one.name}}}]`);
      } else {
        const part = splitSetting(line);
        lines[i] = part ? `${part.before}{{${one.name}}}${part.after}` : line;
      }
    }
  }
  return lines.join('\n');
}

const MARK = 'captainpbx-template';

export function exportTemplate(t: TemplateDraft, part: Part = 'config'): string {
  const { name, description, file, text, fields, results } = t;
  return JSON.stringify({ kind: MARK, part, name, description, file, text, fields, ...(results?.length ? { results } : {}) }, null, 2);
}

/** Reads a downloaded template. Null when the file is something else. */
export function importTemplate(raw: string, part: Part = 'config'): TemplateDraft | null {
  try {
    const x = JSON.parse(raw) as Record<string, unknown>;
    if (x === null || x.kind !== MARK || x.part !== part || typeof x.text !== 'string' || typeof x.file !== 'string' || !Array.isArray(x.fields)) {
      return null;
    }
    const fields = (x.fields as Record<string, unknown>[]).map((f) => ({
      name: String(f.name ?? ''),
      label: String(f.label ?? f.name ?? ''),
      type: (['number', 'target'].includes(String(f.type)) ? f.type : 'text') as BlankType,
    }));
    return { name: String(x.name ?? ''), description: String(x.description ?? ''), file: x.file, text: x.text, fields, ...(Array.isArray(x.results) ? { results: x.results.map(String) } : {}) };
  } catch {
    return null;
  }
}
