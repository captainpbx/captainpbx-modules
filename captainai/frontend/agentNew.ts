import { api } from '@captaincore/api';
import { FALLBACK_TYPES, HANDOFF, LINES, inLanguage, textsIn, voicesFor, type Agent, type Options, type Protection, type Target, type Transfer } from './agentTypes';

/** Saves what the agent can really do: choices without a destination and unfinished answers are dropped. */
export async function saveAgent(agent: Agent, options: Options) {
  // Our own takeover lines are not stored, so they stay right when the agent's language changes.
  const ours = textsIn(options, agent.language).lines;
  const lines = Object.fromEntries(LINES.map((k) => [k, agent.handoff.lines[k] === ours[k] ? '' : (agent.handoff.lines[k] ?? '')]));
  const body = {
    ...agent,
    handoff: { ...agent.handoff, lines },
    transfers: agent.transfers.filter((x) => x.type !== ''),
    faqs: agent.faqs.filter((x) => x.q.trim() && x.a.trim()),
  };
  return agent.id
    ? api('PUT', `/api/v1/captainai/tenant/agents/${agent.id}`, body)
    : api('POST', '/api/v1/captainai/tenant/agents', body);
}

/** Somebody to take over: a team first, then a single phone. The form shows the choice at the top. */
function firstPerson(options: Options): Target {
  for (const type of ['ringgroup', 'queue', ...FALLBACK_TYPES]) {
    const c = options.categories.find((x) => x.type === type);
    if (c && !c.requires_target) return { type, id: null };
    if (c?.targets[0]) return { type, id: c.targets[0].id };
  }
  return { type: '', id: null };
}

/** Suggestions without a destination. They are only saved once somebody chooses one. */
export function usualTeams(t: (key: string) => string): Transfer[] {
  return ['reception', 'sales', 'support'].map((k) => ({ type: '', id: null, name: t(`def.tr.${k}`), when: t(`def.tr.${k}_when`) }));
}

/** A complete agent that can be saved as it is. */
export function newAgent(options: Options, t: (key: string) => string): Agent {
  const lang = document.documentElement.lang.slice(0, 2);
  const language = voicesFor(options.voices, lang).length > 0 ? lang : 'en';
  const blank: Agent = {
    name: t('agent.default_name'),
    enabled: true,
    language,
    voice: '',
    greeting: '',
    prompt: options.prompt,
    about: '',
    facts: {},
    notify_email: '',
    max_seconds: 600,
    silence_seconds: 20,
    fallback: firstPerson(options),
    transfers: usualTeams(t),
    memory: { scope: 'agent', calls: 5, days: 90, greeting: '', transcript: true, record: false, ask: 'transfer' },
    handoff: HANDOFF,
    faqs: [1, 2, 3, 4, 5].map((n) => ({ q: t(`def.faq${n}.q`), a: t(`def.faq${n}.a`) })),
    protection: {
      topics: t('def.topics'),
      spam_text: t('def.spam_text'),
      hangup_text: t('def.hangup_text'),
      words: [],
      warning: '',
      wrap_text: '',
      block_numbers: [],
      allow_numbers: [],
      ...options.presets.balanced,
      preset: 'balanced',
    } as Protection,
  };
  return inLanguage(blank, options, language);
}
