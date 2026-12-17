export type Target = { type: string; id: string | null; arg?: string | null };
export type Transfer = Target & { key?: string; name: string; when: string };

export type Protection = {
  preset: string;
  repeat_calls: number;
  off_topic: number;
  abuse: number;
  trick: number;
  spam: boolean;
  threat: boolean;
  silent: string;
  blocked: string;
  wrap_seconds: number;
  topics: string;
  spam_text: string;
  hangup_text: string;
  warning: string;
  wrap_text: string;
  words: string[];
  block_numbers: string[];
  allow_numbers: string[];
};

export type Memory = { scope: string; calls: number; days: number; greeting: string; transcript: boolean; record: boolean; ask: string };
export type Handoff = { unanswered: string; max_wait: number; slow_answers: number; lines: Record<string, string> };
/** The basics callers ask for (AgentDefaults::FACTS). */
export const FACTS = ['what', 'hours', 'address', 'prices'];
export type Faq = { q: string; a: string };

export type Agent = {
  id?: string;
  name: string;
  enabled: boolean;
  language: string;
  voice: string;
  greeting: string;
  prompt: string;
  about: string;
  facts: Record<string, string>;
  notify_email: string;
  max_seconds: number;
  silence_seconds: number;
  fallback: Target;
  transfers: Transfer[];
  protection: Protection;
  memory: Memory;
  handoff: Handoff;
  faqs: Faq[];
};

export type Voice = { id: string; label: string; language: string; languages?: string[]; sample?: string; group?: string };

export type Category = {
  type: string;
  label: string;
  requires_target: boolean;
  targets: Array<{ id: string; label: string }>;
};

export type Texts = { greeting: string; again: string; warning: string; wrap: string; lines: Record<string, string> };

export type Options = {
  presets: Record<string, Partial<Protection>>;
  ready: boolean;
  voices: Voice[];
  /** Every sentence a new agent speaks, for each language. */
  texts: Record<string, Texts>;
  prompt: string;
  categories: Category[];
};

/** What callers hear on the way to a person. Empty means the standard words in the agent's language. */
export const LINES = ['hold', 'sorry', 'back', 'bye', 'wait', 'resume'];
export const HANDOFF: Handoff = { unanswered: 'agent', max_wait: 8, slow_answers: 3, lines: {} };

/** A fallback must not lead back to an AI agent, so menus are left out. */
export const FALLBACK_TYPES = ['queue', 'ringgroup', 'extension', 'voicemail', 'hangup'];
export const TRANSFER_TYPES = ['queue', 'ringgroup', 'extension', 'voicemail', 'ivr'];
/** Voices that speak a language such as pt-BR. */
export function voicesFor(voices: Voice[], language: string): Voice[] {
  const code = language.slice(0, 2);
  // Voices made for the language first, then voices that also speak it.
  return [...voices.filter((v) => v.language === code), ...voices.filter((v) => v.language !== code && v.languages?.includes(code))];
}

/** The languages the AI service has a voice for, by name. */
export function languagesOf(voices: Voice[]): Array<{ code: string; name: string }> {
  return [...new Set(voices.flatMap((v) => [v.language, ...(v.languages ?? [])]))].map((code) => ({ code, name: languageName(code) })).sort((a, b) => a.name.localeCompare(b.name));
}

export function languageName(code: string): string {
  try {
    return new Intl.DisplayNames([document.documentElement.lang || 'en'], { type: 'language' }).of(code) ?? code;
  } catch {
    return code;
  }
}

/** Our sentences in a language. Where we have none, callers hear the greeting and takeover lines in English. */
export function textsIn(options: Options, language: string): Texts {
  const none: Texts = { greeting: '', again: '', warning: '', wrap: '', lines: {} };
  return options.texts[language.slice(0, 2)] ?? { ...(options.texts.en ?? none), again: '', warning: '', wrap: '' };
}

/** Our own sentences follow the language; sentences the organization wrote stay. */
export function inLanguage(agent: Agent, options: Options, language: string): Agent {
  const next = textsIn(options, language);
  const all = Object.values(options.texts);
  const pick = (value: string, get: (x: Texts) => string): string => (value.trim() === '' || all.some((x) => get(x) === value) ? get(next) : value);
  return {
    ...agent,
    language,
    greeting: pick(agent.greeting, (x) => x.greeting),
    // An empty field means "none" here, so it stays empty once the agent exists.
    memory: { ...agent.memory, greeting: agent.id && !agent.memory.greeting ? '' : pick(agent.memory.greeting, (x) => x.again) },
    protection: {
      ...agent.protection,
      warning: agent.id && !agent.protection.warning ? '' : pick(agent.protection.warning, (x) => x.warning),
      wrap_text: agent.id && !agent.protection.wrap_text ? '' : pick(agent.protection.wrap_text, (x) => x.wrap),
    },
    handoff: { ...agent.handoff, lines: Object.fromEntries(LINES.map((k) => [k, pick(agent.handoff.lines[k] ?? '', (x) => x.lines[k] ?? '')])) },
  };
}
