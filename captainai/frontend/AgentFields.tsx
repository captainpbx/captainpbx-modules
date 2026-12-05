import { useT } from '@captaincore/i18n';
import { Button, Field, Fields, Toggle } from '@captaincore/ui';
import { FALLBACK_TYPES, LANGUAGES, TRANSFER_TYPES, type Agent, type Category, type Faq, type Memory, type Options, type Protection, type Target } from './agentTypes';

type Edit = { agent: Agent; options: Options; onChange: (agent: Agent) => void };

function TargetSelect({ id, value, types, categories, onChange, empty, ...rest }: {
  id?: string;
  'aria-describedby'?: string;
  'aria-label'?: string;
  value: Target;
  types: string[];
  categories: Category[];
  onChange: (t: Target) => void;
  empty: string;
}) {
  const t = useT('captainai');
  const current = value.type === '' ? '' : JSON.stringify([value.type, value.id]);
  const shown = types.flatMap((x) => categories.filter((c) => c.type === x));
  const known = shown.some((c) => c.type === value.type && (!c.requires_target || c.targets.some((x) => x.id === value.id)));
  return (
    <select
      id={id}
      aria-describedby={rest['aria-describedby']}
      aria-label={rest['aria-label']}
      value={current}
      onChange={(e) => {
        const [type, target] = e.target.value === '' ? ['', null] : (JSON.parse(e.target.value) as [string, string | null]);
        onChange({ type, id: target, arg: null });
      }}
    >
      <option value="">{empty}</option>
      {current !== '' && !known ? <option value={current}>{t('agent.target_missing')}</option> : null}
      {shown.map((c) =>
        c.requires_target ? (
          <optgroup key={c.type} label={c.label}>
            {c.targets.map((x) => (
              <option key={x.id} value={JSON.stringify([c.type, x.id])}>
                {x.label}
              </option>
            ))}
          </optgroup>
        ) : (
          <option key={c.type} value={JSON.stringify([c.type, null])}>
            {c.label}
          </option>
        ),
      )}
    </select>
  );
}

export function BasicFields({ agent, options, onChange, showPrompt = true }: Edit & { showPrompt?: boolean }) {
  const t = useT('captainai');
  const set = (patch: Partial<Agent>): void => onChange({ ...agent, ...patch });
  const voices = options.voices.filter((v) => v.language === agent.language.slice(0, 2));
  return (
    <Fields>
      <Field name="agent_name" label={t('agent.name')} help={t('help.agent.name')}>
        <input value={agent.name} maxLength={64} onChange={(e) => set({ name: e.target.value })} />
      </Field>
      <Field name="agent_language" label={t('agent.language')} help={t('help.agent.language')}>
        <select value={agent.language} onChange={(e) => set({ language: e.target.value, voice: '' })}>
          {LANGUAGES.map((l) => (
            <option key={l} value={l}>
              {t(`lang.${l}`)}
            </option>
          ))}
          {LANGUAGES.includes(agent.language) ? null : <option value={agent.language}>{agent.language}</option>}
        </select>
      </Field>
      <Field name="agent_voice" label={t('agent.voice')} help={t('help.agent.voice')}>
        <select value={agent.voice} onChange={(e) => set({ voice: e.target.value })}>
          <option value="">{t('agent.voice_default')}</option>
          {voices.map((v) => (
            <option key={v.id} value={v.id}>
              {v.name}
            </option>
          ))}
          {agent.voice !== '' && !voices.some((v) => v.id === agent.voice) ? <option value={agent.voice}>{agent.voice}</option> : null}
        </select>
      </Field>
      <Field name="agent_greeting" label={t('agent.greeting')} help={t('help.agent.greeting')}>
        <textarea rows={2} value={agent.greeting} maxLength={1000} onChange={(e) => set({ greeting: e.target.value })} />
      </Field>
      {showPrompt ? (
        <Field name="agent_prompt" label={t('agent.prompt')} help={t('help.agent.prompt')}>
          <textarea rows={10} value={agent.prompt} maxLength={12000} onChange={(e) => set({ prompt: e.target.value })} />
        </Field>
      ) : null}
      <Field name="agent_email" label={t('agent.email')} help={t('help.agent.email')}>
        <input type="email" value={agent.notify_email} maxLength={190} onChange={(e) => set({ notify_email: e.target.value })} />
      </Field>
    </Fields>
  );
}

export function RouteFields({ agent, options, onChange }: Edit) {
  const t = useT('captainai');
  const set = (i: number, patch: Partial<Agent['transfers'][number]>): void =>
    onChange({ ...agent, transfers: agent.transfers.map((x, n) => (n === i ? { ...x, ...patch } : x)) });
  return (
    <>
      <Fields>
        <Field name="agent_fallback" label={t('agent.fallback')} help={t('help.agent.fallback')}>
          <TargetSelect value={agent.fallback} types={FALLBACK_TYPES} categories={options.categories} onChange={(fallback) => onChange({ ...agent, fallback })} empty={t('agent.choose')} />
        </Field>
      </Fields>
      <h3>{t('agent.transfers')}</h3>
      <p className="cai-hint">{t('agent.transfers_hint')}</p>
      {agent.transfers.map((x, i) => (
        <div key={x.key ?? i} className="cai-transfer">
          <Field name={`tr_name_${i}`} label={t('agent.transfer_name')} help={t('help.agent.transfer_name')}>
            <input value={x.name} maxLength={64} onChange={(e) => set(i, { name: e.target.value })} />
          </Field>
          <Field name={`tr_when_${i}`} label={t('agent.transfer_when')} help={t('help.agent.transfer_when')}>
            <input value={x.when} maxLength={300} onChange={(e) => set(i, { when: e.target.value })} />
          </Field>
          <Field name={`tr_to_${i}`} label={t('agent.transfer_to')} help={t('help.agent.transfer_to')}>
            <TargetSelect value={x} types={TRANSFER_TYPES} categories={options.categories} onChange={(to) => set(i, to)} empty={t('agent.transfer_skip')} />
          </Field>
          <Button variant="ghost" onClick={() => onChange({ ...agent, transfers: agent.transfers.filter((_, n) => n !== i) })}>
            {t('action.remove')}
          </Button>
        </div>
      ))}
      {agent.transfers.length < 9 ? (
        <Button variant="secondary" onClick={() => onChange({ ...agent, transfers: [...agent.transfers, { type: '', id: null, name: '', when: '' }] })}>
          {t('agent.transfer_add')}
        </Button>
      ) : null}
    </>
  );
}

/** Questions callers often ask, with the answer the agent gives. */
export function FaqFields({ agent, onChange }: Edit) {
  const t = useT('captainai');
  const set = (i: number, patch: Partial<Faq>): void => onChange({ ...agent, faqs: agent.faqs.map((x, n) => (n === i ? { ...x, ...patch } : x)) });
  return (
    <>
      <p className="cai-hint">{t('faq.hint')}</p>
      {agent.faqs.map((x, i) => (
        <div key={i} className="cai-transfer">
          <Field name={`faq_q_${i}`} label={t('faq.q')} help={t('help.faq.q')}>
            <input value={x.q} maxLength={300} onChange={(e) => set(i, { q: e.target.value })} />
          </Field>
          <Field name={`faq_a_${i}`} label={t('faq.a')} help={t('help.faq.a')}>
            <textarea rows={2} value={x.a} maxLength={1000} onChange={(e) => set(i, { a: e.target.value })} />
          </Field>
          <Button variant="ghost" onClick={() => onChange({ ...agent, faqs: agent.faqs.filter((_, n) => n !== i) })}>
            {t('action.remove')}
          </Button>
        </div>
      ))}
      {agent.faqs.length < 30 ? (
        <Button variant="secondary" onClick={() => onChange({ ...agent, faqs: [...agent.faqs, { q: '', a: '' }] })}>
          {t('faq.add')}
        </Button>
      ) : null}
    </>
  );
}

export function AskField({ agent, onChange }: Edit) {
  const t = useT('captainai');
  return (
    <Field name="mem_ask" label={t('mem.ask')} help={t('help.mem.ask')}>
      <select value={agent.memory.ask} onChange={(e) => onChange({ ...agent, memory: { ...agent.memory, ask: e.target.value } })}>
        {['no', 'transfer'].map((s) => (
          <option key={s} value={s}>
            {t(`mem.ask.${s}`)}
          </option>
        ))}
      </select>
    </Field>
  );
}

/** How many earlier calls the agent gets. */
export function MemoryCalls({ agent, onChange }: Edit) {
  const t = useT('captainai');
  return (
    <Field name="mem_calls" label={t('mem.calls')} help={t('help.mem.calls')}>
      <input type="number" min={1} max={20} value={agent.memory.calls} onChange={(e) => onChange({ ...agent, memory: { ...agent.memory, calls: Math.max(1, Math.min(20, Number(e.target.value) || 1)) } })} />
    </Field>
  );
}

export function MemoryScope({ agent, onChange }: Edit) {
  const t = useT('captainai');
  return (
    <Field name="mem_scope" label={t('mem.scope')} help={t('help.mem.scope')}>
      <select value={agent.memory.scope} onChange={(e) => onChange({ ...agent, memory: { ...agent.memory, scope: e.target.value } })}>
        {['agent', 'all', 'off'].map((s) => (
          <option key={s} value={s}>
            {t(`mem.scope.${s}`)}
          </option>
        ))}
      </select>
    </Field>
  );
}

export function MemoryFields(edit: Edit) {
  const t = useT('captainai');
  const { agent, onChange } = edit;
  const m = agent.memory;
  const set = (patch: Partial<Memory>): void => onChange({ ...agent, memory: { ...m, ...patch } });
  return (
    <>
      <p className="cai-hint">{t('mem.hint')}</p>
      <Fields>
        <AskField {...edit} />
        <MemoryScope {...edit} />
        {m.scope !== 'off' ? (
          <>
            <MemoryCalls {...edit} />
            <Field name="mem_days" label={t('mem.days')} help={t('help.mem.days')}>
              <input type="number" min={1} max={365} value={m.days} onChange={(e) => set({ days: Math.max(1, Math.min(365, Number(e.target.value) || 1)) })} />
            </Field>
            <Field name="mem_greeting" label={t('mem.greeting')} help={t('help.mem.greeting')}>
              <textarea rows={2} maxLength={1000} value={m.greeting} onChange={(e) => set({ greeting: e.target.value })} />
            </Field>
          </>
        ) : null}
        <Field name="mem_transcript" label={t('mem.transcript')} help={t('help.mem.transcript')}>
          <Toggle checked={m.transcript} onChange={(transcript) => set({ transcript })} />
        </Field>
      </Fields>
    </>
  );
}

export function PresetField({ agent, options, onChange }: Edit) {
  const t = useT('captainai');
  const pick = (preset: string): void =>
    onChange({ ...agent, protection: { ...agent.protection, ...(options.presets[preset] ?? {}), preset } });
  return (
    <Field name="prot_preset" label={t('prot.preset')} help={t('help.prot.preset')}>
      <select value={agent.protection.preset} onChange={(e) => pick(e.target.value)}>
        {[...Object.keys(options.presets), 'custom'].map((p) => (
          <option key={p} value={p}>
            {t(`prot.preset.${p}`)}
          </option>
        ))}
      </select>
    </Field>
  );
}

export function ProtectionFields(edit: Edit) {
  const t = useT('captainai');
  const { agent, options, onChange } = edit;
  const p = agent.protection;
  const set = (patch: Partial<Protection>): void => {
    // Lists and texts fit any preset; changing a rule makes it the organization's own.
    const rule = Object.keys(patch).some((k) => k in (options.presets.balanced ?? {}));
    onChange({ ...agent, protection: { ...p, ...patch, preset: rule ? 'custom' : p.preset } });
  };
  const num = (key: 'repeat_calls' | 'off_topic' | 'abuse' | 'trick' | 'wrap_seconds', max: number) => (
    <Field name={`prot_${key}`} label={t(`prot.${key}`)} help={t(`help.prot.${key}`)}>
      <input type="number" min={0} max={max} value={p[key]} onChange={(e) => set({ [key]: Math.max(0, Math.min(max, Number(e.target.value) || 0)) })} />
    </Field>
  );
  const list = (key: 'words' | 'block_numbers' | 'allow_numbers') => (
    <Field name={`prot_${key}`} label={t(`prot.${key}`)} help={t(`help.prot.${key}`)}>
      <textarea rows={4} value={p[key].join('\n')} onChange={(e) => set({ [key]: e.target.value === '' ? [] : e.target.value.split('\n') })} />
    </Field>
  );
  const text = (key: 'topics' | 'spam_text' | 'hangup_text' | 'warning' | 'wrap_text', max: number) => (
    <Field name={`prot_${key}`} label={t(`prot.${key}`)} help={t(`help.prot.${key}`)}>
      <textarea rows={2} maxLength={max} value={p[key]} onChange={(e) => set({ [key]: e.target.value })} />
    </Field>
  );
  return (
    <>
      <Fields>
        <PresetField {...edit} />
        {text('topics', 1000)}
        {num('off_topic', 5)}
        {num('abuse', 5)}
        {num('trick', 5)}
        {num('repeat_calls', 100)}
        <Field name="prot_spam" label={t('prot.spam')} help={t('help.prot.spam')}>
          <Toggle checked={p.spam} onChange={(spam) => set({ spam })} />
        </Field>
        <Field name="prot_threat" label={t('prot.threat')} help={t('help.prot.threat')}>
          <Toggle checked={p.threat} onChange={(threat) => set({ threat })} />
        </Field>
        <Field name="prot_silent" label={t('prot.silent')} help={t('help.prot.silent')}>
          <select value={p.silent} onChange={(e) => set({ silent: e.target.value })}>
            <option value="else">{t('prot.silent.else')}</option>
            <option value="blocked">{t('prot.silent.blocked')}</option>
          </select>
        </Field>
        <Field name="prot_blocked" label={t('prot.blocked')} help={t('help.prot.blocked')}>
          <select value={p.blocked} onChange={(e) => set({ blocked: e.target.value })}>
            <option value="fallback">{t('prot.blocked.fallback')}</option>
            <option value="hangup">{t('prot.blocked.hangup')}</option>
          </select>
        </Field>
        {p.spam ? text('spam_text', 600) : null}
        {text('hangup_text', 600)}
        {list('words')}
        {text('warning', 300)}
        {list('block_numbers')}
        {list('allow_numbers')}
      </Fields>
      <h3>{t('prot.time')}</h3>
      <Fields>
        <Field name="agent_minutes" label={t('agent.minutes')} help={t('help.agent.minutes')}>
          <input type="number" min={1} max={60} value={Math.round(agent.max_seconds / 60)} onChange={(e) => onChange({ ...agent, max_seconds: Math.max(1, Math.min(60, Number(e.target.value) || 1)) * 60 })} />
        </Field>
        <Field name="agent_silence" label={t('agent.silence')} help={t('help.agent.silence')}>
          <input type="number" min={5} max={120} value={agent.silence_seconds} onChange={(e) => onChange({ ...agent, silence_seconds: Number(e.target.value) || 20 })} />
        </Field>
        {num('wrap_seconds', 300)}
        {text('wrap_text', 300)}
      </Fields>
    </>
  );
}
