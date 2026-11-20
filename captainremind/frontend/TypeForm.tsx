import { useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, Button, DestinationPicker, Field, Fields, Toggle } from '@captaincore/ui';
import { AudioSlot } from './AudioSlot';
import { TestCallRunner } from './TestPanel';
import {
  BUILTIN_VARIABLES,
  DAYS,
  call,
  joinOffset,
  splitOffset,
  type KeyAction,
  type Options,
  type ReminderKey,
  type ReminderType,
  type Rules,
  type Template,
  type Variable,
} from './remindTypes';

export type Draft = ReminderType;

const DEFAULT_RULES: Rules = {
  retries: 2,
  retry_minutes: 60,
  amd: 'leave',
  stop_when_confirmed: true,
  window_days: [1, 2, 3, 4, 5],
  window_start: '10:00',
  window_end: '16:00',
  ring_seconds: 40,
  recurrence: null,
  escalation: { on_unreachable: false, on_help: false, call_contact: false, email: false },
  alert_on: ['cancelled', 'change_requested', 'needs_help'],
};

/** A new reminder type from a template, ready for the wizard. */
export function draftFromTemplate(tpl: Template, opts: Options): Draft {
  const rules: Rules = {
    ...DEFAULT_RULES,
    ...(tpl.rules as Partial<Rules>),
    recurrence: tpl.recurrence ?? null,
    escalation: { ...DEFAULT_RULES.escalation, ...(tpl.escalation ?? {}) },
  };
  return {
    id: '',
    name: tpl.name,
    template_key: tpl.key,
    industry: tpl.industry,
    category: tpl.category,
    color: '',
    language: 'en',
    voice: opts.settings.default_voice || '',
    caller_id: '',
    variables: tpl.variables ?? [],
    script: {
      ...tpl.script,
      identity: { ...(tpl.script.identity ?? {}), mode: tpl.script.identity?.mode ?? 'none' },
    },
    keys: tpl.keys.map((k) => ({ ...k, dest: k.dest ?? null })),
    outcomes: tpl.outcomes,
    schedule: tpl.schedule,
    rules,
    paused: false,
  };
}

/** Body the API accepts for create, update, preview and test calls. */
export function draftPayload(d: Draft): Record<string, unknown> {
  return {
    ...(d.id ? { id: d.id } : {}),
    name: d.name,
    template_key: d.template_key || undefined,
    industry: d.industry,
    category: d.category,
    color: d.color || undefined,
    language: d.language,
    voice: d.voice,
    caller_id: d.caller_id,
    variables: d.variables,
    script: d.script,
    keys: d.keys,
    outcomes: d.outcomes,
    schedule: d.schedule,
    rules: d.rules,
    paused: d.paused,
  };
}

export function useScheduleText(): (offset: number, at: string | null) => string {
  const t = useT('captainremind');
  return (offset: number, at: string | null) => {
    const s = splitOffset(offset);
    const atText = at ? t('schedule.at_time', { time: at }) : '';
    if (s.when === 'at') {
      return at ? t('schedule.on_day', { time: at }) : t('schedule.at_due');
    }
    const amount = t(`schedule.unit.${s.unit}`, { n: s.amount });
    return `${t(`schedule.${s.when}`, { amount })}${atText}`;
  };
}

/** Plain-language description of a key, e.g. "1 → Confirmed". */
export function keySummary(k: ReminderKey): string {
  return `${k.key} → ${k.label}`;
}

function fieldError(errors: Record<string, string[]> | undefined, key: string): string | null {
  const list = errors?.[key];
  return list && list.length ? list.join(', ') : null;
}

type SectionProps = {
  draft: Draft;
  onChange: (next: Draft) => void;
  options: Options;
  errors?: Record<string, string[]>;
};

/**
 * What people hear: one message, then what plays after each key. Every part is read by Captain AI
 * from text, or plays a recording chosen in the same audio dialog. Preview and a real test call below.
 */
export function MessageSection({ draft, onChange, options, errors, compact = false }: SectionProps & { compact?: boolean }) {
  const t = useT('captainremind');
  const [preview, setPreview] = useState<{ clips: { part: string; kind?: string; text: string; url: string | null }[] } | null>(null);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const ai = options.voice_available;
  const rec = options.can.record;
  const base = draft.name || t('record.default_type');
  const vars = [...BUILTIN_VARIABLES, ...draft.variables.map((v) => v.key)];
  const voices = options.voices.filter((v) => v.language === draft.language.slice(0, 2));
  const script = draft.script;
  const setScript = (patch: Partial<Draft['script']>): void => onChange({ ...draft, script: { ...script, ...patch } });
  const usesAi = !script.message_prompt_id || draft.keys.some((k) => k.action !== 'repeat' && !k.reply_prompt_id && k.reply.trim() !== '');

  async function runPreview(): Promise<void> {
    setBusy('preview');
    setError('');
    try {
      setPreview(await call('POST', '/api/v1/captainremind/types/preview', { type: draftPayload(draft) }));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  return (
    <div>
      <AudioSlot
        name="message"
        label={t('audio.message')}
        help={script.message_prompt_id ? t('help.audio_message_recorded') : t('help.message')}
        text={script.message}
        onText={(text) => setScript({ message: text })}
        promptId={script.message_prompt_id}
        onPrompt={(id) => setScript({ message_prompt_id: id })}
        aiAvailable={ai}
        canRecord={rec}
        defaultName={`${base} - message`}
        chips={vars}
        multiline
        required
        voice={draft.voice}
        language={draft.language}
        fresh={!draft.id}
        recordingExtra={
          <label className="rm-inline">
            <Toggle checked={!!script.say_due_after} onChange={(v) => setScript({ say_due_after: v })} />
            {t('audio.say_due_after')}
          </label>
        }
      />
      {fieldError(errors, 'script.message') ? <Alert tone="danger">{fieldError(errors, 'script.message')}</Alert> : null}
      {!script.message_prompt_id ? <p className="rm-muted">{t('audio.menu_note', { keys: draft.keys.map((k) => k.key).join(', ') })}</p> : null}

      <h4 className="rm-section-title">{t('audio.after_keys')}</h4>
      <KeysSection draft={draft} onChange={onChange} options={options} />

      {usesAi ? (
        <Fields>
          <Field name="voice" label={t('field.voice')} help={t('help.voice')}>
            <select value={draft.voice} onChange={(e) => onChange({ ...draft, voice: e.target.value })} disabled={!ai}>
              <option value="">{t('voice.automatic')}</option>
              {voices.map((v) => (
                <option key={v.id} value={v.id}>
                  {v.label}
                </option>
              ))}
            </select>
          </Field>
          {!compact ? (
            <Field name="language" label={t('field.language')} help={t('help.language')}>
              <select value={draft.language} onChange={(e) => onChange({ ...draft, language: e.target.value, voice: '' })}>
                {['en', 'es', 'fr', 'de', 'it', 'pt', 'nl'].map((l) => (
                  <option key={l} value={l}>
                    {t(`lang.${l}`)}
                  </option>
                ))}
              </select>
            </Field>
          ) : null}
        </Fields>
      ) : null}

      <div className="rm-inline rm-panel-gap">
        <Button type="button" variant="secondary" busy={busy === 'preview'} onClick={() => void runPreview()}>
          {t('action.play_preview')}
        </Button>
        <span className="rm-muted">{t('help.preview')}</span>
      </div>
      {preview ? (
        <div className="rm-clips">
          {preview.clips.map((c, i) => (
            <div key={`${c.part}-${i}`} className="rm-clip">
              <span className="rm-clip__label">{t(`clip.${c.part.startsWith('reply_') ? 'reply' : c.part}`, { key: c.part.replace('reply_', '') })}</span>
              {c.kind === 'system' ? <span>{t('clip.system', { text: c.text })}</span> : c.text ? <span>{c.text}</span> : null}
              {c.url ? <AudioPlayer fetchUrl={c.url} /> : c.kind === 'system' ? null : <span className="rm-muted">{t('voice.text_only')}</span>}
            </div>
          ))}
        </div>
      ) : null}
      <h4 className="rm-section-title">{t('test.title')}</h4>
      <TestCallRunner body={{ type: draftPayload(draft) }} canCall={options.can.admin} />
      {error ? <Alert tone="danger">{error}</Alert> : null}
    </div>
  );
}

/** Calling days and hours, shared by settings and types. */
export function WindowFields({
  days,
  start,
  end,
  onChange,
  hard,
}: {
  days: number[];
  start: string;
  end: string;
  onChange: (next: { days: number[]; start: string; end: string }) => void;
  hard: { earliest: string; latest: string };
}) {
  const t = useT('captainremind');
  return (
    <Fields>
      <Field name="window_days" label={t('field.window_days')} help={t('help.window_days')}>
        <div className="rm-days">
          {DAYS.map((d) => {
            const on = days.includes(d);
            return (
              <label key={d} className={on ? 'is-on' : ''}>
                <input
                  type="checkbox"
                  checked={on}
                  onChange={() => onChange({ days: on ? days.filter((x) => x !== d) : [...days, d].sort(), start, end })}
                />
                {t(`day.${d}`)}
              </label>
            );
          })}
        </div>
      </Field>
      <Field name="window_start" label={t('field.window_start')} help={t('help.window_start', hard)}>
        <input type="time" value={start} min={hard.earliest} max={hard.latest} onChange={(e) => onChange({ days, start: e.target.value, end })} />
      </Field>
      <Field name="window_end" label={t('field.window_end')} help={t('help.window_end', hard)}>
        <input type="time" value={end} min={hard.earliest} max={hard.latest} onChange={(e) => onChange({ days, start, end: e.target.value })} />
      </Field>
    </Fields>
  );
}

/** When the calls happen, relative to the due time. */
export function ScheduleSection({ draft, onChange }: SectionProps) {
  const t = useT('captainremind');
  const text = useScheduleText();
  const steps = draft.schedule;
  const set = (i: number, patch: Partial<{ offset_minutes: number; at: string | null }>): void => {
    onChange({ ...draft, schedule: steps.map((s, idx) => (idx === i ? { ...s, ...patch } : s)) });
  };
  return (
    <div>
      <p className="rm-muted">{t('help.schedule')}</p>
      <div className="rm-rows">
        {steps.map((s, i) => {
          const parts = splitOffset(s.offset_minutes);
          return (
            <div key={i} className="rm-row">
              <div className="rm-row__head">
                <strong>{t('schedule.call_n', { n: i + 1 })}: {text(s.offset_minutes, s.at)}</strong>
                <Button type="button" variant="ghost" disabled={steps.length <= 1} onClick={() => onChange({ ...draft, schedule: steps.filter((_, idx) => idx !== i) })}>
                  {t('action.remove')}
                </Button>
              </div>
              <div className="rm-step rm-row__wide">
                {parts.when !== 'at' ? (
                  <input
                    type="number"
                    min={1}
                    max={30}
                    value={parts.amount}
                    aria-label={t('field.amount')}
                    onChange={(e) => set(i, { offset_minutes: joinOffset(Number(e.target.value), parts.unit, parts.when) })}
                  />
                ) : null}
                {parts.when !== 'at' ? (
                  <select aria-label={t('field.unit')} value={parts.unit} onChange={(e) => set(i, { offset_minutes: joinOffset(parts.amount, e.target.value, parts.when) })}>
                    {['minutes', 'hours', 'days'].map((u) => (
                      <option key={u} value={u}>
                        {t(`unit.${u}`)}
                      </option>
                    ))}
                  </select>
                ) : null}
                <select
                  aria-label={t('field.when')}
                  value={parts.when}
                  onChange={(e) => set(i, { offset_minutes: joinOffset(parts.amount || 1, parts.unit, e.target.value) })}
                >
                  <option value="before">{t('when.before')}</option>
                  <option value="at">{t('when.at')}</option>
                  <option value="after">{t('when.after')}</option>
                </select>
                <label className="rm-inline">
                  <input type="checkbox" checked={s.at !== null} onChange={(e) => set(i, { at: e.target.checked ? '10:00' : null })} />
                  {t('field.at_fixed_time')}
                </label>
                {s.at !== null ? <input type="time" value={s.at} aria-label={t('field.at_time')} onChange={(e) => set(i, { at: e.target.value })} /> : null}
              </div>
            </div>
          );
        })}
      </div>
      <Button type="button" variant="secondary" disabled={steps.length >= 5} onClick={() => onChange({ ...draft, schedule: [...steps, { offset_minutes: -120, at: null }] })}>
        {t('action.add_call')}
      </Button>
    </div>
  );
}

const DIGITS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'] as const;

/** "To confirm, press 1." → "To confirm, press 4." when the key changes. */
function swapDigit(text: string | undefined, from: string, to: string): string {
  return (text ?? '').replace(new RegExp(`(press\\s+)${from}(\\b)`, 'gi'), `$1${to}$2`);
}

/**
 * The keys people can press: add, remove or renumber them, say what each one means and does, and set
 * the audio played after it. Templates fill this in; everything can be changed.
 */
export function KeysSection({ draft, onChange, options }: SectionProps) {
  const t = useT('captainremind');
  const keys = draft.keys;
  const base = draft.name || t('record.default_type');
  const used = new Set(keys.map((k) => k.key));
  const free = DIGITS.find((d) => !used.has(d));
  const setAt = (i: number, patch: Partial<ReminderKey>): void => onChange({ ...draft, keys: keys.map((k, idx) => (idx === i ? { ...k, ...patch } : k)) });
  const renumber = (i: number, to: string): void => {
    const k = keys[i];
    if (!k) return;
    setAt(i, { key: to, prompt: swapDigit(k.prompt, k.key, to), confirm_prompt: swapDigit(k.confirm_prompt, k.key, to) });
  };
  const add = (): void => {
    if (!free) return;
    onChange({
      ...draft,
      keys: [...keys, { key: free, label: '', prompt: t('keys.new_prompt', { key: free }), action: 'result', response: '', reply: '', attention: null, positive: false, dest: null }],
    });
  };

  return (
    <div>
      <p className="rm-muted">{t('help.keys')}</p>
      <div className="rm-rows">
        {keys.map((k, i) => (
          <div key={i} className="rm-row rm-key">
            <div className="rm-row__head">
              <strong>{k.label ? t('keys.press_means', { key: k.key, label: k.label }) : t('keys.press', { key: k.key })}</strong>
              <Button type="button" variant="ghost" disabled={keys.length <= 1} onClick={() => onChange({ ...draft, keys: keys.filter((_, idx) => idx !== i) })}>
                {t('action.remove')}
              </Button>
            </div>
            <Field name={`key_${i}_digit`} label={t('field.key')} help={t('help.key')}>
              <select value={k.key} onChange={(e) => renumber(i, e.target.value)}>
                {DIGITS.map((d) => (
                  <option key={d} value={d} disabled={d !== k.key && used.has(d)}>
                    {d}
                  </option>
                ))}
              </select>
            </Field>
            <Field name={`key_${i}_label`} label={t('field.key_label')} help={t('help.key_label')}>
              <input value={k.label} maxLength={48} placeholder={t('keys.label_placeholder')} onChange={(e) => setAt(i, { label: e.target.value })} />
            </Field>
            <Field name={`key_${i}_action`} label={t('field.key_action')} help={t('help.key_action')}>
              <select value={k.action} onChange={(e) => setAt(i, { action: e.target.value as KeyAction })}>
                {(['result', 'worklist', 'transfer', 'repeat'] as KeyAction[]).map((a) => (
                  <option key={a} value={a}>
                    {t(`action_kind.${a}`)}
                  </option>
                ))}
              </select>
            </Field>
            <div className="rm-row__wide">
              <Field name={`key_${i}_prompt`} label={t('field.key_prompt')} help={t('help.key_prompt')}>
                <input value={k.prompt} maxLength={200} onChange={(e) => setAt(i, { prompt: e.target.value })} />
              </Field>
            </div>
            {k.action === 'transfer' ? (
              <div className="rm-row__wide">
                <DestinationPicker
                  value={k.dest ?? { type: 'hangup', id: null }}
                  onChange={(v) => setAt(i, { dest: v })}
                  categoryLabel={t('field.transfer_to')}
                  categoryHelp={t('help.transfer_to')}
                />
              </div>
            ) : null}
            {k.action !== 'repeat' ? (
              <div className="rm-row__wide">
                <AudioSlot
                  name={`reply_${i}`}
                  label={t('audio.after_key_short')}
                  help={t(`help.after_key.${k.action}`)}
                  text={k.reply}
                  onText={(text) => setAt(i, { reply: text })}
                  promptId={k.reply_prompt_id}
                  onPrompt={(id) => setAt(i, { reply_prompt_id: id })}
                  aiAvailable={options.voice_available}
                  canRecord={options.can.record}
                  defaultName={`${base} - after ${k.key}`}
                  placeholder={t('audio.reply_placeholder')}
                  voice={draft.voice}
                  language={draft.language}
                  fresh={!draft.id}
                />
              </div>
            ) : null}
            {k.action === 'result' ? (
              <div className="rm-row__wide">
                <label className="rm-inline">
                  <Toggle checked={!!k.confirm_twice} onChange={(v) => setAt(i, { confirm_twice: v, confirm_prompt: k.confirm_prompt || t('keys.confirm_default', { key: k.key }) })} />
                  {t('field.key_confirm_twice')}
                </label>
                {k.confirm_twice ? (
                  <AudioSlot
                    name={`confirm_${i}`}
                    label={t('audio.confirm_key', { key: k.key })}
                    help={t('help.key_confirm_prompt')}
                    text={k.confirm_prompt ?? ''}
                    onText={(text) => setAt(i, { confirm_prompt: text })}
                    promptId={k.confirm_prompt_id}
                    onPrompt={(id) => setAt(i, { confirm_prompt_id: id })}
                    aiAvailable={options.voice_available}
                    canRecord={options.can.record}
                    defaultName={`${base} - press ${k.key} again`}
                    required
                    voice={draft.voice}
                    language={draft.language}
                    fresh={!draft.id}
                  />
                ) : null}
              </div>
            ) : null}
            {k.action !== 'repeat' ? (
              <details className="rm-row__wide rm-advanced">
                <summary>{t('section.more')}</summary>
                <Fields>
                  <Field name={`key_${i}_attention`} label={t('field.key_attention')} help={t('help.key_attention')}>
                    <select value={k.attention ?? ''} onChange={(e) => setAt(i, { attention: e.target.value || null })}>
                      <option value="">{t('attention.none')}</option>
                      {['cancelled', 'change_requested', 'needs_help', 'opted_out'].map((a) => (
                        <option key={a} value={a}>
                          {t(`attention.${a}`)}
                        </option>
                      ))}
                    </select>
                  </Field>
                  <Field name={`key_${i}_positive`} label={t('field.key_positive')} help={t('help.key_positive')}>
                    <Toggle checked={!!k.positive} onChange={(v) => setAt(i, { positive: v })} />
                  </Field>
                  <Field name={`key_${i}_response`} label={t('field.key_response')} help={t('help.key_response')}>
                    <input value={k.response} maxLength={32} onChange={(e) => setAt(i, { response: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') })} />
                  </Field>
                </Fields>
              </details>
            ) : null}
          </div>
        ))}
      </div>
      <Button type="button" variant="secondary" disabled={!free} onClick={add}>
        {t('action.add_key')}
      </Button>
    </div>
  );
}

/** Final outcomes staff record after the due date. */
export function OutcomesSection({ draft, onChange, errors }: SectionProps) {
  const t = useT('captainremind');
  const list = draft.outcomes;
  return (
    <div>
      <p className="rm-muted">{t('help.outcomes')}</p>
      <div className="rm-rows">
        {list.map((o, i) => (
          <div key={i} className="rm-step">
            <input
              value={o.label}
              maxLength={48}
              aria-label={t('field.outcome_label')}
              onChange={(e) => onChange({ ...draft, outcomes: list.map((x, idx) => (idx === i ? { ...x, label: e.target.value } : x)) })}
            />
            <label className="rm-inline">
              <input
                type="radio"
                name="outcome-success"
                checked={o.success}
                onChange={() => onChange({ ...draft, outcomes: list.map((x, idx) => ({ ...x, success: idx === i })) })}
              />
              {t('field.outcome_success')}
            </label>
            <Button type="button" variant="ghost" disabled={list.length <= 1} onClick={() => onChange({ ...draft, outcomes: list.filter((_, idx) => idx !== i) })}>
              {t('action.remove')}
            </Button>
          </div>
        ))}
      </div>
      {fieldError(errors, 'outcomes') ? <Alert tone="danger">{fieldError(errors, 'outcomes')}</Alert> : null}
      <Button type="button" variant="secondary" disabled={list.length >= 8} onClick={() => onChange({ ...draft, outcomes: [...list, { key: '', label: '', success: false }] })}>
        {t('action.add_outcome')}
      </Button>
    </div>
  );
}

/** Extra details a reminder of this type carries (amount, pet name, …). */
export function VariablesSection({ draft, onChange }: SectionProps) {
  const t = useT('captainremind');
  const list = draft.variables;
  const set = (i: number, patch: Partial<Variable>): void => onChange({ ...draft, variables: list.map((v, idx) => (idx === i ? { ...v, ...patch } : v)) });
  return (
    <div>
      <p className="rm-muted">{t('help.variables')}</p>
      <div className="rm-rows">
        {list.map((v, i) => (
          <div key={i} className="rm-row">
            <Field name={`var_${i}_label`} label={t('field.var_label')} help={t('help.var_label')}>
              <input value={v.label} maxLength={64} onChange={(e) => set(i, { label: e.target.value })} />
            </Field>
            <Field name={`var_${i}_key`} label={t('field.var_key')} help={t('help.var_key')}>
              <input value={v.key} maxLength={32} onChange={(e) => set(i, { key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') })} />
            </Field>
            <Field name={`var_${i}_type`} label={t('field.var_type')} help={t('help.var_type')}>
              <select value={v.type} onChange={(e) => set(i, { type: e.target.value })}>
                {['text', 'number', 'money', 'date', 'time', 'phone'].map((x) => (
                  <option key={x} value={x}>
                    {t(`var_type.${x}`)}
                  </option>
                ))}
              </select>
            </Field>
            <Field name={`var_${i}_example`} label={t('field.var_example')} help={t('help.var_example')}>
              <input value={v.example ?? ''} maxLength={64} onChange={(e) => set(i, { example: e.target.value })} />
            </Field>
            <Field name={`var_${i}_required`} label={t('field.var_required')} help={t('help.var_required')}>
              <Toggle checked={v.required} onChange={(x) => set(i, { required: x })} />
            </Field>
            <div className="rm-row__head">
              <span />
              <Button type="button" variant="ghost" onClick={() => onChange({ ...draft, variables: list.filter((_, idx) => idx !== i) })}>
                {t('action.remove')}
              </Button>
            </div>
          </div>
        ))}
      </div>
      <Button
        type="button"
        variant="secondary"
        disabled={list.length >= 10}
        onClick={() => onChange({ ...draft, variables: [...list, { key: `detail_${list.length + 1}`, label: '', type: 'text', required: false }] })}
      >
        {t('action.add_variable')}
      </Button>
    </div>
  );
}

/** Retries, answering machines, identity check, recurrence, escalation and alerts. */
export function RulesSection({ draft, onChange, options }: SectionProps) {
  const t = useT('captainremind');
  const r = draft.rules;
  const setRules = (patch: Partial<Rules>): void => onChange({ ...draft, rules: { ...r, ...patch } });
  const id = draft.script.identity;
  const setId = (patch: Partial<typeof id>): void => onChange({ ...draft, script: { ...draft.script, identity: { ...id, ...patch } } });
  return (
    <div>
      <WindowFields
        days={r.window_days}
        start={r.window_start}
        end={r.window_end}
        hard={options.settings.hard_window}
        onChange={(w) => setRules({ window_days: w.days, window_start: w.start, window_end: w.end })}
      />
      <Fields>
        <Field name="retries" label={t('field.retries')} help={t('help.retries')}>
          <input type="number" min={0} max={5} value={r.retries} onChange={(e) => setRules({ retries: Number(e.target.value) })} />
        </Field>
        <Field name="retry_minutes" label={t('field.retry_minutes')} help={t('help.retry_minutes')}>
          <input type="number" min={5} max={1440} value={r.retry_minutes} onChange={(e) => setRules({ retry_minutes: Number(e.target.value) })} />
        </Field>
        <Field name="stop_when_confirmed" label={t('field.stop_when_confirmed')} help={t('help.stop_when_confirmed')}>
          <Toggle checked={r.stop_when_confirmed} onChange={(v) => setRules({ stop_when_confirmed: v })} />
        </Field>
        <Field name="recurrence" label={t('field.recurrence')} help={t('help.recurrence')}>
          <select
            value={r.recurrence?.freq ?? ''}
            onChange={(e) => setRules({ recurrence: e.target.value ? { freq: e.target.value, interval: 1 } : null })}
          >
            <option value="">{t('recurrence.none')}</option>
            {['daily', 'weekdays', 'weekly', 'monthly'].map((f) => (
              <option key={f} value={f}>
                {t(`recurrence.${f}`)}
              </option>
            ))}
          </select>
        </Field>
      </Fields>
      <details className="rm-advanced">
        <summary>{t('section.advanced')}</summary>
        <Fields>
          <Field name="amd" label={t('field.amd')} help={t('help.amd')}>
            <select value={r.amd} onChange={(e) => setRules({ amd: e.target.value as Rules['amd'] })}>
              {['leave', 'hangup', 'ignore'].map((m) => (
                <option key={m} value={m}>
                  {t(`amd.${m}`)}
                </option>
              ))}
            </select>
          </Field>
          <Field name="ring_seconds" label={t('field.ring_seconds')} help={t('help.ring_seconds')}>
            <input type="number" min={15} max={90} value={r.ring_seconds} onChange={(e) => setRules({ ring_seconds: Number(e.target.value) })} />
          </Field>
          <Field name="caller_id" label={t('field.type_caller_id')} help={t('help.type_caller_id')}>
            <select value={draft.caller_id} onChange={(e) => onChange({ ...draft, caller_id: e.target.value })}>
              <option value="">{t('caller_id.default')}</option>
              {options.caller_ids.map((c) => (
                <option key={c.number} value={c.number}>
                  {c.label}
                </option>
              ))}
            </select>
          </Field>
        </Fields>
        {r.amd === 'leave' ? (
          <AudioSlot
            name="machine"
            label={t('field.machine')}
            help={t('help.machine')}
            text={draft.script.machine}
            onText={(text) => onChange({ ...draft, script: { ...draft.script, machine: text } })}
            promptId={draft.script.machine_prompt_id}
            onPrompt={(id) => onChange({ ...draft, script: { ...draft.script, machine_prompt_id: id } })}
            aiAvailable={options.voice_available}
            canRecord={options.can.record}
            defaultName={`${draft.name} - voicemail`}
            multiline
            maxLength={400}
            voice={draft.voice}
            language={draft.language}
            fresh={!draft.id}
          />
        ) : null}
        <AudioSlot
          name="no_input"
          label={t('field.no_input')}
          help={t('help.no_input')}
          text={draft.script.no_input}
          onText={(text) => onChange({ ...draft, script: { ...draft.script, no_input: text } })}
          promptId={draft.script.no_input_prompt_id}
          onPrompt={(id) => onChange({ ...draft, script: { ...draft.script, no_input_prompt_id: id } })}
          aiAvailable={options.voice_available}
          canRecord={options.can.record}
          defaultName={`${draft.name} - no key pressed`}
          voice={draft.voice}
          language={draft.language}
          fresh={!draft.id}
        />
        <Fields>
          <Field name="identity_mode" label={t('field.identity')} help={t('help.identity')}>
            <select value={id.mode} onChange={(e) => setId({ mode: e.target.value as typeof id.mode })}>
              {['none', 'press1', 'digits'].map((m) => (
                <option key={m} value={m}>
                  {t(`identity.${m}`)}
                </option>
              ))}
            </select>
          </Field>
          {id.mode === 'digits' ? (
            <Field name="identity_variable" label={t('field.identity_variable')} help={t('help.identity_variable')}>
              <select value={id.variable ?? ''} onChange={(e) => setId({ variable: e.target.value })}>
                <option value="">—</option>
                {draft.variables.map((v) => (
                  <option key={v.key} value={v.key}>
                    {v.label}
                  </option>
                ))}
              </select>
            </Field>
          ) : null}
        </Fields>
        {id.mode !== 'none' ? (
          <>
            <AudioSlot
              name="identity_prompt"
              label={t('field.identity_prompt')}
              help={t('help.identity_prompt')}
              text={id.prompt ?? ''}
              onText={(text) => setId({ prompt: text })}
              promptId={id.prompt_id}
              onPrompt={(pid) => setId({ prompt_id: pid })}
              aiAvailable={options.voice_available}
              canRecord={options.can.record}
              defaultName={`${draft.name} - identity question`}
              required
              voice={draft.voice}
              language={draft.language}
              fresh={!draft.id}
            />
            <AudioSlot
              name="identity_fail"
              label={t('field.identity_fail')}
              help={t('help.identity_fail')}
              text={id.fail ?? ''}
              onText={(text) => setId({ fail: text })}
              promptId={id.fail_prompt_id}
              onPrompt={(pid) => setId({ fail_prompt_id: pid })}
              aiAvailable={options.voice_available}
              canRecord={options.can.record}
              defaultName={`${draft.name} - identity failed`}
              voice={draft.voice}
              language={draft.language}
              fresh={!draft.id}
            />
          </>
        ) : null}
        <h4 className="rm-section-title">{t('section.escalation')}</h4>
        <Fields>
          <Field name="esc_unreachable" label={t('field.esc_unreachable')} help={t('help.esc_unreachable')}>
            <Toggle checked={r.escalation.on_unreachable} onChange={(v) => setRules({ escalation: { ...r.escalation, on_unreachable: v } })} />
          </Field>
          <Field name="esc_help" label={t('field.esc_help')} help={t('help.esc_help')}>
            <Toggle checked={r.escalation.on_help} onChange={(v) => setRules({ escalation: { ...r.escalation, on_help: v } })} />
          </Field>
          <Field name="esc_call" label={t('field.esc_call')} help={t('help.esc_call')}>
            <Toggle checked={r.escalation.call_contact} onChange={(v) => setRules({ escalation: { ...r.escalation, call_contact: v } })} />
          </Field>
          <Field name="esc_email" label={t('field.esc_email')} help={t('help.esc_email')}>
            <Toggle checked={r.escalation.email} onChange={(v) => setRules({ escalation: { ...r.escalation, email: v } })} />
          </Field>
        </Fields>
        <Fields>
          <Field name="alert_on" label={t('field.alert_on')} help={t('help.alert_on')}>
            <div className="rm-days">
              {['cancelled', 'change_requested', 'needs_help', 'opted_out'].map((a) => {
                const on = r.alert_on.includes(a);
                return (
                  <label key={a} className={on ? 'is-on' : ''}>
                    <input type="checkbox" checked={on} onChange={() => setRules({ alert_on: on ? r.alert_on.filter((x) => x !== a) : [...r.alert_on, a] })} />
                    {t(`attention.${a}`)}
                  </label>
                );
              })}
            </div>
          </Field>
        </Fields>
      </details>
    </div>
  );
}
