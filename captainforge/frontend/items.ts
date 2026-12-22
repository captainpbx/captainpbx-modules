import type { Problem, TemplateDraft } from './forge';

export type Kind = 'agi' | 'dialplan';
export type Way = 'web' | 'digits' | 'code' | 'remote' | 'dialplan';
export type Settings = {
  url?: string;
  answer_field?: string;
  key_name?: string;
  sound?: string;
  min?: number;
  max?: number;
  tries?: number;
  wait?: number;
  check?: 'none' | 'list' | 'web';
  codes?: string[];
};
export type Organization = { id: string; name: string };
export type ItemRow = {
  id: string;
  name: string;
  way: Way;
  language: string | null;
  results: string[];
  everyone: boolean;
  organizations: number;
  saved_by: string | null;
  updated_at: string | null;
};
/** What a person can change, as it is on the screen. */
export type Form = {
  name: string;
  way: Way;
  language: string | null;
  contents: string;
  settings: Settings;
  /** Undefined keeps the stored key. */
  secret?: string;
  results: string[];
  time_limit: number;
  everyone: boolean;
  organizations: string[];
};
export type Used = { organization_id: string; organization: string; place: string };
export type Item = Form & {
  id: string;
  version: number;
  has_secret: boolean;
  saved_by: string | null;
  updated_at: string | null;
  used_by: Used[];
  previous: Partial<Form> | null;
};
export type ItemSaved = { status: 'applied' | 'saved' | 'blocked' | 'warning'; id?: string; problems: Problem[]; warnings: Problem[] };
export type LogRow = { ms: number; kind: 'request' | 'reply' | 'refused' | 'result' | 'error' | string; text: string };
export type RunResult = { state: string; result: string; reason: string; refused: number; ms: number; log: LogRow[]; values?: Record<string, string>; at?: number; caller?: string };

export const LANGUAGES = ['python', 'php', 'shell', 'perl', 'node'] as const;
export const SOUNDS = ['beep', 'vm-password', 'vm-enter-num-to-call', 'vm-extension'] as const;
export const COMMENTS: Record<string, readonly string[]> = { python: ['#'], shell: ['#'], perl: ['#'], php: ['//', '#', '/*', '*'], node: ['//', '/*', '*'], web: [], digits: [], remote: [] };
/** Values that every call has and that can go into a web address. */
export const CALL_VALUES = ['caller', 'caller_name', 'dialed', 'organization', 'result'] as const;
export const ANSWER = /^[A-Za-z0-9_-]{1,24}$/;

export function emptyForm(way: Way): Form {
  const digits: Settings = { sound: 'beep', min: 4, max: 4, tries: 3, wait: 8, check: 'none' };
  return {
    name: '',
    way,
    language: way === 'code' ? 'python' : null,
    contents: '',
    settings: way === 'digits' ? digits : way === 'web' ? { url: '', answer_field: '', key_name: '' } : way === 'remote' ? { url: '' } : {},
    results: way === 'digits' ? answersOf('none') : [],
    time_limit: 10,
    everyone: true,
    organizations: [],
  };
}

/** The answers a number step always knows. */
export function answersOf(check: Settings['check']): string[] {
  return check === 'list' ? ['ok', 'wrong', 'nothing'] : ['nothing'];
}

/** Adds an answer. Null when it cannot be one or is there already. */
export function withAnswer(results: string[], word: string): string[] | null {
  const next = word.trim();
  return ANSWER.test(next) && next.toLowerCase() !== 'failed' && !results.some((x) => x.toLowerCase() === next.toLowerCase()) ? [...results, next] : null;
}

export function formOf(item: Item): Form {
  const { name, way, language, contents, settings, results, time_limit, everyone, organizations } = item;
  return { name, way, language, contents, settings: Array.isArray(settings) ? {} : settings, results, time_limit, everyone, organizations };
}

export function sameForm(a: Form, b: Form): boolean {
  return JSON.stringify({ ...a, secret: a.secret ?? null }) === JSON.stringify({ ...b, secret: b.secret ?? null });
}

/** The language of an uploaded script, from its first line or its name. */
export function languageOf(fileName: string, text: string): string | null {
  const first = text.split('\n', 1)[0] ?? '';
  const line = first.startsWith('#!') ? first : '';
  const tests: Array<[string, RegExp, RegExp]> = [
    ['python', /python/, /\.py$/i],
    ['php', /php/, /\.(php|phtml)$/i],
    ['perl', /perl/, /\.(pl|pm)$/i],
    ['node', /node/, /\.(m|c)?js$/i],
    ['shell', /\b(ba|da|z)?sh\b/, /\.(sh|bash)$/i],
  ];
  return tests.find(([, mark]) => mark.test(line))?.[0] ?? (first.startsWith('<?php') ? 'php' : (tests.find(([, , end]) => end.test(fileName))?.[0] ?? null));
}

/** A script or dialplan as a template. Keys and code lists stay behind. */
export function draftOf(form: Form): TemplateDraft {
  const { codes: _codes, ...settings } = form.settings;
  const written = form.way === 'code' || form.way === 'dialplan';
  return {
    name: '',
    description: '',
    file: form.way === 'code' ? (form.language ?? 'python') : form.way,
    text: written ? form.contents.trim() : JSON.stringify(settings, null, 2),
    fields: [],
    results: form.results,
  };
}

/** A new script or dialplan from the text a template gave. Null when the text is damaged. */
export function formFromTemplate(file: string, text: string, results: string[], name: string): Form | null {
  if (file === 'dialplan') {
    return { ...emptyForm('dialplan'), name, contents: text, results };
  }
  if (file !== 'web' && file !== 'digits' && file !== 'remote') {
    return { ...emptyForm('code'), name, language: file, contents: text, results };
  }
  try {
    const settings: unknown = JSON.parse(text);
    if (settings === null || typeof settings !== 'object' || Array.isArray(settings)) {
      return null;
    }
    const base = emptyForm(file);
    return { ...base, name, settings: { ...base.settings, ...(settings as Settings) }, results };
  } catch {
    return null;
  }
}
