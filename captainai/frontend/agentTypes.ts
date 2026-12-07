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

export type Memory = { scope: string; calls: number; days: number; greeting: string; transcript: boolean; ask: string };
export type Faq = { q: string; a: string };

export type Agent = {
  id?: string;
  name: string;
  enabled: boolean;
  language: string;
  voice: string;
  greeting: string;
  prompt: string;
  notify_email: string;
  template: string;
  max_seconds: number;
  silence_seconds: number;
  fallback: Target;
  transfers: Transfer[];
  protection: Protection;
  memory: Memory;
  faqs: Faq[];
};

export type Template = {
  id: string;
  group: string;
  name: string;
  about: string;
  greeting: string;
  prompt: string;
  transfers: Array<{ name: string; when: string }>;
  max_seconds: number;
  ask: string;
  faqs: Faq[];
};

export type Voice = { id: string; name: string; language: string };

export type Category = {
  type: string;
  label: string;
  requires_target: boolean;
  targets: Array<{ id: string; label: string }>;
};

export type Options = {
  templates: Template[];
  presets: Record<string, Partial<Protection>>;
  ready: boolean;
  voices: Voice[];
  business: string;
  categories: Category[];
};

/** A fallback must not lead back to an AI agent, so menus are left out. */
export const FALLBACK_TYPES = ['queue', 'ringgroup', 'extension', 'voicemail', 'hangup'];
export const TRANSFER_TYPES = ['queue', 'ringgroup', 'extension', 'voicemail', 'ivr'];
export const LANGUAGES = ['en', 'es', 'de', 'fr', 'it', 'pt-BR', 'zh-CN'];

const BLANK = /\[([^\][]{2,120})\]/g;

/** The [blanks] a template leaves for the organization, in reading order. */
export function blanks(...texts: string[]): string[] {
  const found = new Set<string>();
  for (const text of texts) for (const m of text.matchAll(BLANK)) found.add(m[1] ?? '');
  return [...found];
}

export function fillBlanks(text: string, answers: Record<string, string>, unknown: string): string {
  return text.replace(BLANK, (_, key: string) => answers[key]?.trim() || unknown);
}

export function isBusinessName(blank: string): boolean {
  return /name\]?$/.test(blank) || ['dental office', 'restaurant', 'hotel', 'company', 'workshop', 'property company', 'agency', 'law office', 'insurance agency', 'shop', 'school', 'charity'].includes(blank);
}
