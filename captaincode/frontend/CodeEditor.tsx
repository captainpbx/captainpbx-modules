import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, AudioSlot, Badge, Button, Confirm, Field, Fields, Modal, Stepper, Tabs, Toggle, seedPromptLibrary } from '@captaincore/ui';
import { PeoplePicker } from './PeoplePicker';
import { call, payload, type Code, type Draft, type Options, type Target } from './codeTypes';

type Props = {
  options: Options;
  initial: Draft;
  onClose: () => void;
  onSaved: (code: Code) => void;
  onDeleted?: () => void;
};

const SECTIONS = ['basics', 'calling', 'people', 'alerted', 'announcement', 'test'] as const;
type Section = (typeof SECTIONS)[number];
const KEYS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '#'];

/** New code: five short steps. Existing code: the same sections as tabs. */
export function CodeEditor({ options, initial, onClose, onSaved, onDeleted }: Props) {
  const t = useT('captaincode');
  const [draft, setDraft] = useState<Draft>({ ...initial, people: initial.people ?? initial.callers.map((c) => ({ ...c, role: 'caller' as const })) });
  const [section, setSection] = useState<Section>('basics');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const [confirmDelete, setConfirmDelete] = useState(false);
  const isNew = !draft.id;
  const readOnly = !options.can.write;
  const step = SECTIONS.indexOf(section);

  useEffect(() => {
    seedPromptLibrary(options.prompts);
  }, [options.prompts]);

  const set = (patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch }));

  async function save(next?: Section): Promise<void> {
    setBusy(true);
    setError('');
    setFields({});
    try {
      const res = isNew
        ? await call<{ code: Code }>('POST', '/api/v1/captaincode/codes', payload(draft))
        : await call<{ code: Code }>('PATCH', `/api/v1/captaincode/codes/${draft.id}`, payload(draft));
      setDraft({ ...res.code });
      onSaved(res.code);
      if (next) {
        setSection(next);
      }
    } catch (e) {
      setError((e as Error).message);
      setFields((e as Error & { fields?: Record<string, string[]> }).fields ?? {});
    } finally {
      setBusy(false);
    }
  }

  async function remove(): Promise<void> {
    setConfirmDelete(false);
    try {
      await call('DELETE', `/api/v1/captaincode/codes/${draft.id}`);
      onDeleted?.();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  const err = (k: string) => (fields[k]?.length ? <span className="cc-field-error">{fields[k].join(' ')}</span> : null);

  const footer = (
    <>
      {!isNew && !readOnly ? (
        <Button type="button" variant="danger" onClick={() => setConfirmDelete(true)}>
          {t('action.delete')}
        </Button>
      ) : null}
      <Button type="button" variant="secondary" onClick={onClose}>
        {t('action.close')}
      </Button>
      {isNew && step > 0 && step < 5 ? (
        <Button type="button" variant="secondary" onClick={() => setSection(SECTIONS[step - 1])}>
          {t('action.back')}
        </Button>
      ) : null}
      {readOnly ? null : isNew && step < 4 ? (
        <Button variant="primary" type="button" onClick={() => setSection(SECTIONS[step + 1])}>
          {t('action.next')}
        </Button>
      ) : isNew && step === 4 ? (
        <Button variant="primary" type="button" busy={busy} onClick={() => void save('test')}>
          {t('action.save_and_test')}
        </Button>
      ) : section !== 'test' ? (
        <Button variant="primary" type="button" busy={busy} onClick={() => void save()}>
          {t('action.save')}
        </Button>
      ) : null}
    </>
  );

  return (
    <Modal title={isNew ? t('editor.new_title') : t('editor.title', { name: draft.name })} hint={t('editor.hint')} size="xl" onClose={onClose} footer={footer}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {readOnly ? <Alert tone="info">{t('editor.read_only')}</Alert> : null}
      {isNew && section !== 'test' ? (
        <Stepper steps={SECTIONS.map((s) => ({ id: s, title: t(`section.${s}`) }))} current={step} />
      ) : (
        <Tabs
          className="cc-tabs"
          size="sm"
          tabs={SECTIONS.map((s) => ({ id: s, label: t(`section.${s}`) }))}
          current={section}
          onChange={(id) => setSection(id as Section)}
        />
      )}
      <fieldset className="cc-lock" disabled={readOnly}>
        {section === 'basics' ? <Basics draft={draft} set={set} options={options} err={err} /> : null}
        {section === 'calling' ? <Calling draft={draft} set={set} options={options} err={err} /> : null}
        {section === 'people' ? <People draft={draft} set={set} options={options} err={err} /> : null}
        {section === 'alerted' ? <Alerted draft={draft} set={set} options={options} err={err} /> : null}
        {section === 'announcement' ? <Announcement draft={draft} set={set} options={options} err={err} fresh={isNew} /> : null}
      </fieldset>
      {section === 'test' ? (
        draft.id ? (
          <TestPanel code={draft as Code} options={options} onChanged={(c) => { setDraft({ ...c }); onSaved(c); }} />
        ) : (
          <Alert tone="info">{t('test.save_first')}</Alert>
        )
      ) : null}
      {confirmDelete ? (
        <Confirm
          title={t('confirm.delete.title')}
          body={t('confirm.delete.body', { name: draft.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirmDelete(false)}
          onConfirm={() => void remove()}
        />
      ) : null}
    </Modal>
  );
}

type SectionProps = {
  draft: Draft;
  set: (p: Partial<Draft>) => void;
  options: Options;
  err: (k: string) => React.ReactNode;
};

function Basics({ draft, set, options, err }: SectionProps) {
  const t = useT('captaincode');
  return (
    <div>
      <Fields>
        <Field name="name" label={t('field.name')} help={t('help.name')}>
          <input value={draft.name} maxLength={128} placeholder={t('placeholder.name')} onChange={(e) => set({ name: e.target.value })} />
        </Field>
        {err('name')}
        <Field name="short_name" label={t('field.short_name')} help={t('help.short_name')}>
          <input value={draft.short_name} maxLength={32} placeholder={t('placeholder.code_blue')} onChange={(e) => set({ short_name: e.target.value.toUpperCase() })} />
        </Field>
        <Field name="dial_number" label={t('field.dial_number')} help={t('help.dial_number')}>
          <input value={draft.dial_number} inputMode="numeric" maxLength={8} placeholder="5555" onChange={(e) => set({ dial_number: e.target.value.replace(/\D/g, '') })} />
        </Field>
        {err('dial_number')}
        <Field name="priority" label={t('field.priority')} help={t('help.priority')}>
          <select value={draft.priority} onChange={(e) => set({ priority: e.target.value as Draft['priority'] })}>
            {['emergency', 'urgent', 'information'].map((p) => (
              <option key={p} value={p}>
                {t(`priority.${p}`)}
              </option>
            ))}
          </select>
        </Field>
      </Fields>
      {draft.priority !== 'information' ? <Alert tone="info">{t('note.priority')}</Alert> : null}
      <Fields>
        <Field name="color" label={t('field.color')} help={t('help.color')}>
          <div className="cc-colors" role="radiogroup" aria-label={t('field.color')}>
            {options.colors.map((c) => (
              <button
                key={c}
                type="button"
                role="radio"
                aria-checked={draft.color === c}
                className={`cc-swatch cc-code-${c}${draft.color === c ? ' is-on' : ''}`}
                title={t(`color.${c}`)}
                onClick={() => set({ color: c })}
              >
                <span className="cc-sr">{t(`color.${c}`)}</span>
              </button>
            ))}
          </div>
        </Field>
        <Field name="category" label={t('field.category')} help={t('help.category')}>
          <input value={draft.category} maxLength={64} list="cc-categories" onChange={(e) => set({ category: e.target.value })} />
        </Field>
        <Field name="description" label={t('field.description')} help={t('help.description')}>
          <textarea className="cc-textarea" value={draft.description} maxLength={2000} onChange={(e) => set({ description: e.target.value })} />
        </Field>
        <Field name="enabled" label={t('field.enabled')} help={t('help.enabled')}>
          <Toggle checked={draft.enabled} onChange={(v) => set({ enabled: v })} />
        </Field>
      </Fields>
      <datalist id="cc-categories">
        {['Medical', 'Security', 'Facility', 'External', 'Operational'].map((c) => (
          <option key={c} value={c} />
        ))}
      </datalist>
    </div>
  );
}

function Calling({ draft, set, err }: SectionProps) {
  const t = useT('captaincode');
  return (
    <div>
      <Fields>
        <Field name="ask_confirm" label={t('field.ask_confirm')} help={t('help.ask_confirm')}>
          <Toggle checked={draft.ask_confirm} onChange={(v) => set({ ask_confirm: v })} />
        </Field>
        {draft.ask_confirm ? (
          <>
            <Field name="confirm_key" label={t('field.confirm_key')} help={t('help.confirm_key')}>
              <select value={draft.confirm_key} onChange={(e) => set({ confirm_key: e.target.value })}>
                {KEYS.map((k) => (
                  <option key={k} value={k}>
                    {k}
                  </option>
                ))}
              </select>
            </Field>
            {err('confirm_key')}
            <Field name="cancel_key" label={t('field.cancel_key')} help={t('help.cancel_key')}>
              <select value={draft.cancel_key} onChange={(e) => set({ cancel_key: e.target.value })}>
                {KEYS.map((k) => (
                  <option key={k} value={k}>
                    {k}
                  </option>
                ))}
              </select>
            </Field>
            {err('cancel_key')}
          </>
        ) : null}
        <Field name="ask_location" label={t('field.ask_location')} help={t('help.ask_location')}>
          <select value={draft.ask_location} onChange={(e) => set({ ask_location: e.target.value as Draft['ask_location'] })}>
            {['off', 'optional', 'required'].map((m) => (
              <option key={m} value={m}>
                {t(`ask_location.${m}`)}
              </option>
            ))}
          </select>
        </Field>
        {draft.ask_location !== 'off' ? (
          <Field name="location_attempts" label={t('field.location_attempts')} help={t('help.location_attempts')}>
            <input type="number" min={1} max={3} value={draft.location_attempts} onChange={(e) => set({ location_attempts: Number(e.target.value) })} />
          </Field>
        ) : null}
        <Field name="duplicate_policy" label={t('field.duplicate_policy')} help={t('help.duplicate_policy')}>
          <select value={draft.duplicate_policy} onChange={(e) => set({ duplicate_policy: e.target.value as Draft['duplicate_policy'] })}>
            {['new', 'join_rebroadcast', 'join_notify'].map((m) => (
              <option key={m} value={m}>
                {t(`duplicate.${m}`)}
              </option>
            ))}
          </select>
        </Field>
      </Fields>
    </div>
  );
}

/** Who may call the code and who may manage its incidents (also what the web portal offers them). */
function People({ draft, set, options, err }: SectionProps) {
  const t = useT('captaincode');
  const people = draft.people ?? [];
  return (
    <div>
      <Alert tone="info">{t('people.lede')}</Alert>
      {err('people')}
      <section className="cc-people">
        <h4 className="cc-section-title">{t('people.caller_title')}</h4>
        <p className="cc-muted">{t('people.caller_help')}</p>
        <div className="cc-choice" role="radiogroup" aria-label={t('people.caller_title')}>
          {(['all', 'list'] as const).map((m) => (
            <label key={m} className={draft.allow_mode === m ? 'is-on' : undefined}>
              <input type="radio" name="allow_mode" checked={draft.allow_mode === m} onChange={() => set({ allow_mode: m })} />
              <span>
                <strong>{t(`allow.${m}`)}</strong>
                <span className="cc-muted">{t(`allow.${m}_help`)}</span>
              </span>
            </label>
          ))}
        </div>
        {draft.allow_mode === 'list' ? (
          <PeoplePicker role="caller" people={people} onChange={(next) => set({ people: next })} extensions={options.extensions} teams={options.teams} readOnly={!options.can.write} />
        ) : null}
      </section>
      <section className="cc-people">
        <h4 className="cc-section-title">{t('people.manager_title')}</h4>
        <p className="cc-muted">{t('people.manager_help')}</p>
        <PeoplePicker role="manager" people={people} onChange={(next) => set({ people: next })} extensions={options.extensions} teams={options.teams} readOnly={!options.can.write} />
      </section>
    </div>
  );
}

function Alerted({ draft, set, options, err }: SectionProps) {
  const t = useT('captaincode');
  const [phone, setPhone] = useState('');
  const [phoneLabel, setPhoneLabel] = useState('');
  const targets = draft.targets;
  const update = (i: number, p: Partial<Target>) => set({ targets: targets.map((x, j) => (j === i ? { ...x, ...p } : x)) });
  const add = (kind: Target['kind'], id: string) => {
    if (id === '' || targets.some((x) => x.kind === kind && x.target_id === id)) {
      return;
    }
    set({ targets: [...targets, { kind, target_id: id, phone_number: '', label: '', ring_time: 30, retries: 1, retry_gap: 30 }] });
  };
  const name = (x: Target) => {
    if (x.kind === 'phone') {
      return `${x.label || t('target.phone')} · ${x.phone_number}`;
    }
    const list = x.kind === 'page' ? options.page_groups : x.kind === 'ringgroup' ? options.ring_groups : options.extensions;
    const hit = list.find((p) => p.id === x.target_id);
    return hit ? `${hit.number} · ${hit.name}` : t('target.missing');
  };
  const pages = targets.map((x, i) => ({ x, i })).filter(({ x }) => x.kind === 'page');
  const callouts = targets.map((x, i) => ({ x, i })).filter(({ x }) => x.kind !== 'page');
  const skipBusy = pages.some(({ x }) => options.page_groups.find((p) => p.id === x.target_id)?.busy_mode === 'skip');

  return (
    <div>
      <Alert tone="info">{t('alerted.lede')}</Alert>
      {err('targets')}
      <h4 className="cc-section-title">{t('alerted.overhead')}</h4>
      <p className="cc-muted">{t('help.overhead')}</p>
      <div className="cc-list">
        {pages.map(({ x, i }) => (
          <span key={`p${x.target_id}`} className="cc-chip">
            {name(x)}
            <button type="button" aria-label={t('action.remove')} onClick={() => set({ targets: targets.filter((_, j) => j !== i) })}>
              ×
            </button>
          </span>
        ))}
        <select value="" onChange={(e) => add('page', e.target.value)} aria-label={t('alerted.add_page')}>
          <option value="">{options.page_groups.length ? t('alerted.add_page') : t('alerted.no_page_groups')}</option>
          {options.page_groups.filter((p) => p.enabled !== false).map((p) => (
            <option key={p.id} value={p.id}>
              {p.number} · {p.name}
            </option>
          ))}
        </select>
      </div>
      {skipBusy && draft.priority !== 'information' ? <Alert tone="warning">{t('alerted.skip_busy')}</Alert> : null}

      <h4 className="cc-section-title">{t('alerted.callouts')}</h4>
      <p className="cc-muted">{t('help.callouts')}</p>
      {callouts.length ? (
        <table className="cc-targets">
          <thead>
            <tr>
              <th>{t('col.target')}</th>
              <th>{t('col.ring_time')}</th>
              <th>{t('col.retries')}</th>
              <th>{t('col.retry_gap')}</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {callouts.map(({ x, i }) => (
              <tr key={`${x.kind}${x.target_id ?? x.phone_number}`}>
                <td>
                  <Badge>{t(`target.${x.kind}`)}</Badge> {name(x)}
                </td>
                <td>
                  <input type="number" min={10} max={120} value={x.ring_time} aria-label={t('col.ring_time')} title={t('help.ring_time')} onChange={(e) => update(i, { ring_time: Number(e.target.value) })} />
                </td>
                <td>
                  <input type="number" min={0} max={3} value={x.retries} aria-label={t('col.retries')} title={t('help.retries')} onChange={(e) => update(i, { retries: Number(e.target.value) })} />
                </td>
                <td>
                  <input type="number" min={5} max={300} value={x.retry_gap} aria-label={t('col.retry_gap')} title={t('help.retry_gap')} onChange={(e) => update(i, { retry_gap: Number(e.target.value) })} />
                </td>
                <td>
                  <Button type="button" variant="ghost" onClick={() => set({ targets: targets.filter((_, j) => j !== i) })}>
                    {t('action.remove')}
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <p className="cc-muted">{t('alerted.no_callouts')}</p>
      )}
      <div className="cc-inline cc-gap">
        <select value="" onChange={(e) => add('ringgroup', e.target.value)} aria-label={t('alerted.add_ringgroup')}>
          <option value="">{t('alerted.add_ringgroup')}</option>
          {options.ring_groups.filter((p) => p.enabled !== false).map((p) => (
            <option key={p.id} value={p.id}>
              {p.number} · {p.name}
            </option>
          ))}
        </select>
        <select value="" onChange={(e) => add('extension', e.target.value)} aria-label={t('alerted.add_extension')}>
          <option value="">{t('alerted.add_extension')}</option>
          {options.extensions.map((p) => (
            <option key={p.id} value={p.id}>
              {p.number} · {p.name}
            </option>
          ))}
        </select>
      </div>
      <Fields compact>
        <Field name="phone_number" label={t('field.phone_number')} help={t('help.phone_number')}>
          <input value={phone} inputMode="tel" placeholder="907700900123" onChange={(e) => setPhone(e.target.value)} />
        </Field>
        <Field name="phone_label" label={t('field.phone_label')} help={t('help.phone_label')}>
          <input value={phoneLabel} maxLength={128} placeholder={t('placeholder.phone_label')} onChange={(e) => setPhoneLabel(e.target.value)} />
        </Field>
      </Fields>
      <Button
        type="button"
        variant="secondary"
        disabled={phone.replace(/\D/g, '').length < 3}
        onClick={() => {
          set({ targets: [...targets, { kind: 'phone', target_id: null, phone_number: phone.trim(), label: phoneLabel.trim(), ring_time: 30, retries: 1, retry_gap: 30 }] });
          setPhone('');
          setPhoneLabel('');
        }}
      >
        {t('action.add_phone')}
      </Button>
    </div>
  );
}

function Announcement({ draft, set, options, err, fresh }: SectionProps & { fresh: boolean }) {
  const t = useT('captaincode');
  const chips = ['code_name', 'location', 'department', 'organization_name'] as const;
  return (
    <div>
      <AudioSlot
        name="message"
        label={t('field.message')}
        help={t('help.message')}
        text={draft.message_text}
        onText={(text) => set({ message_text: text })}
        promptId={draft.message_prompt_id}
        onPrompt={(id) => set({ message_prompt_id: id })}
        aiAvailable={options.voice_available}
        canRecord={options.can.record}
        defaultName={`${draft.name || 'Emergency code'} announcement`}
        chips={chips}
        multiline
        required
        fresh={fresh}
        speakUrl="/api/v1/captaincode/speak"
      />
      {err('message_text')}
      <Fields>
        <Field name="repeat_count" label={t('field.repeat_count')} help={t('help.repeat_count')}>
          <input type="number" min={1} max={10} value={draft.repeat_count} onChange={(e) => set({ repeat_count: Number(e.target.value) })} />
        </Field>
        {err('repeat_count')}
        <Field name="repeat_interval" label={t('field.repeat_interval')} help={t('help.repeat_interval')}>
          <input type="number" min={0} max={120} value={draft.repeat_interval} onChange={(e) => set({ repeat_interval: Number(e.target.value) })} />
        </Field>
        <Field name="tone" label={t('field.tone')} help={t('help.tone')}>
          <Toggle checked={draft.tone} onChange={(v) => set({ tone: v })} />
        </Field>
        <Field name="allclear_enabled" label={t('field.allclear_enabled')} help={t('help.allclear_enabled')}>
          <Toggle checked={draft.allclear_enabled} onChange={(v) => set({ allclear_enabled: v })} />
        </Field>
      </Fields>
      {draft.allclear_enabled ? (
        <AudioSlot
          name="allclear"
          label={t('field.allclear')}
          help={t('help.allclear')}
          text={draft.allclear_text}
          onText={(text) => set({ allclear_text: text })}
          promptId={draft.allclear_prompt_id}
          onPrompt={(id) => set({ allclear_prompt_id: id })}
          aiAvailable={options.voice_available}
          canRecord={options.can.record}
          defaultName={`${draft.name || 'Emergency code'} all clear`}
          chips={chips}
          multiline
            fresh={fresh}
          speakUrl="/api/v1/captaincode/speak"
        />
      ) : null}
    </div>
  );
}

type Check = { key: string; ok: boolean; level: 'block' | 'warn'; detail: string };

function TestPanel({ code, options, onChanged }: { code: Code; options: Options; onChanged: (c: Code) => void }) {
  const t = useT('captaincode');
  const [ready, setReady] = useState<{ ready: boolean; checks: Check[] } | null>(null);
  const [location, setLocation] = useState('');
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [sent, setSent] = useState('');
  const [confirmLive, setConfirmLive] = useState(false);

  async function load(): Promise<void> {
    try {
      setReady(await call<{ ready: boolean; checks: Check[] }>('GET', `/api/v1/captaincode/codes/${code.id}/readiness`));
    } catch (e) {
      setError((e as Error).message);
    }
  }

  useEffect(() => {
    void load();
  }, [code.id, code.updated_at]);

  async function testCall(): Promise<void> {
    setBusy('test');
    setError('');
    setSent('');
    try {
      const res = await call<{ incident: { number: string } }>('POST', `/api/v1/captaincode/codes/${code.id}/test-call`, { location });
      setSent(t('test.sent', { number: res.incident.number, ext: options.settings.test_extension }));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  async function live(on: boolean): Promise<void> {
    setConfirmLive(false);
    setBusy('live');
    setError('');
    try {
      const res = await call<{ code: Code }>('POST', `/api/v1/captaincode/codes/${code.id}/live`, { live: on });
      onChanged(res.code);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Alert tone={code.live ? 'success' : 'warning'}>{code.live ? t('test.is_live', { number: code.dial_number }) : t('test.is_testing', { number: code.dial_number })}</Alert>
      <h4 className="cc-section-title">{t('test.checklist')}</h4>
      {ready === null ? (
        <p className="cc-muted">{t('loading')}</p>
      ) : (
        <ul className="cc-checks">
          {ready.checks.map((c) => (
            <li key={c.key} className={c.ok ? 'is-ok' : c.level === 'block' ? 'is-bad' : 'is-warn'}>
              <strong>{c.ok ? '✓' : c.level === 'block' ? '✕' : '!'}</strong> {t(`check.${c.key}`)} <span className="cc-muted">{c.detail}</span>
            </li>
          ))}
        </ul>
      )}
      <h4 className="cc-section-title">{t('test.call_title')}</h4>
      <p className="cc-muted">{options.settings.test_extension ? t('test.call_help', { ext: options.settings.test_extension }) : t('test.no_test_phone')}</p>
      <div className="cc-inline">
        {code.ask_location !== 'off' ? (
          <input value={location} inputMode="numeric" maxLength={8} placeholder={t('placeholder.location')} aria-label={t('field.location')} onChange={(e) => setLocation(e.target.value.replace(/\D/g, ''))} />
        ) : null}
        <Button type="button" variant="secondary" busy={busy === 'test'} disabled={!options.can.write || !options.settings.test_extension} onClick={() => void testCall()}>
          {t('action.test_call')}
        </Button>
      </div>
      {sent ? <Alert tone="success">{sent}</Alert> : null}
      <div className="cc-inline cc-gap">
        {code.live ? (
          <Button type="button" variant="secondary" busy={busy === 'live'} disabled={!options.can.write} onClick={() => void live(false)}>
            {t('action.back_to_testing')}
          </Button>
        ) : (
          <Button variant="primary" type="button" busy={busy === 'live'} disabled={!options.can.write || !ready?.ready} onClick={() => setConfirmLive(true)}>
            {t('action.go_live')}
          </Button>
        )}
      </div>
      {confirmLive ? (
        <Confirm
          title={t('confirm.live.title')}
          body={t('confirm.live.body', { number: code.dial_number })}
          confirmLabel={t('action.go_live')}
          onCancel={() => setConfirmLive(false)}
          onConfirm={() => void live(true)}
        />
      ) : null}
    </div>
  );
}
