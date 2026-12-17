import { useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Modal, Stepper, Toggle } from '@captaincore/ui';
import { HowItWorks } from './Panels';
import { call, fieldErrors, type Ability, type App, type Credentials, type Options, type Purpose } from './connectTypes';

type Draft = {
  id?: string;
  name: string;
  purpose: Purpose;
  abilities: Ability[];
  webhook_url: string;
  event_types: string[];
  mask_numbers: boolean;
};

const PURPOSES: Purpose[] = ['crm', 'recording', 'assistant', 'reporting', 'custom'];

export function blankApp(): Draft {
  return { name: '', purpose: 'crm', abilities: ['events', 'lookup', 'calls'], webhook_url: '', event_types: [], mask_numbers: false };
}

export function draftOf(a: App): Draft {
  return { id: a.id, name: a.name, purpose: a.purpose, abilities: a.abilities, webhook_url: a.webhook_url, event_types: a.event_types, mask_numbers: a.mask_numbers };
}

/**
 * "Connect an app" in three plain steps: what it is for, what it may do, where events go.
 * Picking a purpose only pre-selects the abilities; everything stays changeable.
 */
export function AppWizard({ options, initial, onClose, onSaved }: {
  options: Options;
  initial: Draft;
  onClose: () => void;
  onSaved: (app: App, credentials: Credentials | null, abilitiesChanged: boolean) => void;
}) {
  const t = useT('captainconnect');
  const editing = initial.id !== undefined;
  const [step, setStep] = useState(0);
  const [d, setD] = useState<Draft>(initial);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [advanced, setAdvanced] = useState(initial.event_types.length > 0 || initial.mask_numbers);
  const [test, setTest] = useState<{ ok: boolean; text: string } | null>(null);
  const steps = [
    { id: 'purpose', title: t('wizard.step_purpose') },
    { id: 'abilities', title: t('wizard.step_abilities') },
    { id: 'events', title: t('wizard.step_events') },
  ];
  const can = options.can.write;

  function set<K extends keyof Draft>(k: K, v: Draft[K]): void {
    setD((x) => ({ ...x, [k]: v }));
  }

  function pickPurpose(p: Purpose): void {
    setD((x) => ({ ...x, purpose: p, abilities: editing ? x.abilities : options.purposes[p].length ? [...options.purposes[p]] : x.abilities }));
  }

  function toggleAbility(a: Ability, on: boolean): void {
    setD((x) => ({ ...x, abilities: on ? [...new Set([...x.abilities, a])] : x.abilities.filter((y) => y !== a) }));
  }

  function next(): void {
    if (step === 0 && d.name.trim() === '') {
      setErrors({ name: t('wizard.name_required') });
      return;
    }
    if (step === 1 && d.abilities.length === 0) {
      setErrors({ abilities: t('wizard.abilities_required') });
      return;
    }
    setErrors({});
    setStep(step + 1);
  }

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    setErrors({});
    try {
      const body = { name: d.name, purpose: d.purpose, abilities: d.abilities, webhook_url: d.webhook_url, event_types: d.event_types, mask_numbers: d.mask_numbers };
      if (editing) {
        const r = await call<{ app: App; abilities_changed?: boolean }>('PUT', `/api/v1/connect/apps/${d.id}`, body);
        onSaved(r.app, null, Boolean(r.abilities_changed));
      } else {
        const r = await call<{ app: App; credentials: Credentials }>('POST', '/api/v1/connect/apps', body);
        onSaved(r.app, r.credentials, false);
      }
    } catch (e) {
      const f = fieldErrors(e);
      setErrors(f);
      setError((e as Error).message);
      if (f.name) setStep(0);
      else if (f.abilities) setStep(1);
    } finally {
      setBusy(false);
    }
  }

  async function sendTest(): Promise<void> {
    if (!d.id) return;
    setTest(null);
    setBusy(true);
    try {
      const r = await call<{ result: { ok: boolean; http_code: number; latency_ms: number; error: string } }>('POST', `/api/v1/connect/apps/${d.id}/test`, { webhook_url: d.webhook_url });
      setTest(r.result.ok
        ? { ok: true, text: t('wizard.test_ok', { code: r.result.http_code, ms: r.result.latency_ms }) }
        : { ok: false, text: t('wizard.test_failed', { error: r.result.error || `HTTP ${r.result.http_code}` }) });
    } catch (e) {
      setTest({ ok: false, text: (e as Error).message });
    } finally {
      setBusy(false);
    }
  }

  const groups = [...new Set(options.events.map((e) => e.group))];

  return (
    <Modal
      title={editing ? t('wizard.edit_title', { name: initial.name }) : t('wizard.title')}
      hint={t('wizard.hint')}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Button type="button" variant="secondary" onClick={step === 0 ? onClose : () => setStep(step - 1)}>
            {step === 0 ? t('action.cancel') : t('action.back')}
          </Button>
          {step < 2 ? (
            <Button type="button" variant="primary" viewOk onClick={next}>
              {t('action.next')}
            </Button>
          ) : can ? (
            <Button type="button" variant="primary" busy={busy} onClick={() => void save()}>
              {editing ? t('action.save') : t('action.create_app')}
            </Button>
          ) : null}
        </>
      }
    >
      <Stepper steps={steps} current={step} />
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {step === 0 ? (
        <Fields>
          <Field name="name" label={t('field.name')} help={t('help.name')}>
            <input value={d.name} maxLength={128} placeholder={t('placeholder.name')} onChange={(e) => set('name', e.target.value)} />
          </Field>
          {errors.name ? <Alert tone="danger">{errors.name}</Alert> : null}
          <Field name="purpose" label={t('field.purpose')} help={t('help.purpose')}>
            <div className="cx-cards" role="radiogroup">
              {PURPOSES.map((p) => (
                <button
                  key={p}
                  type="button"
                  role="radio"
                  aria-checked={d.purpose === p}
                  className={`cx-card${d.purpose === p ? ' is-on' : ''}`}
                  onClick={() => pickPurpose(p)}
                >
                  <strong>{t(`purpose.${p}`)}</strong>
                  <span>{t(`purpose.${p}_body`)}</span>
                </button>
              ))}
            </div>
          </Field>
        </Fields>
      ) : null}
      {step === 1 ? (
        <Fields>
          <p className="cx-muted">{t('wizard.abilities_lede')}</p>
          {options.abilities.map((a) => (
            <Field key={a} name={`ability-${a}`} label={t(`ability.${a}`)} help={t(`help.ability_${a}`)}>
              <Toggle checked={d.abilities.includes(a)} onChange={(on) => toggleAbility(a, on)} choice onLabel={t('toggle.allow')} offLabel={t('toggle.deny')} />
            </Field>
          ))}
          {errors.abilities ? <Alert tone="danger">{errors.abilities}</Alert> : null}
          {editing ? <Alert tone="info">{t('wizard.abilities_new_key')}</Alert> : null}
        </Fields>
      ) : null}
      {step === 2 ? (
        <Fields>
          <Field name="webhook_url" label={t('field.webhook_url')} help={t('help.webhook_url')}>
            <input type="url" value={d.webhook_url} maxLength={500} placeholder="https://example.com/captainpbx/events" onChange={(e) => set('webhook_url', e.target.value)} />
          </Field>
          {errors.webhook_url ? <Alert tone="danger">{errors.webhook_url}</Alert> : null}
          <HowItWorks text={t('how.webhook')} />
          {editing && d.webhook_url ? (
            <div className="cx-inline">
              <Button type="button" variant="secondary" busy={busy} onClick={() => void sendTest()}>
                {t('action.send_test')}
              </Button>
              {test ? <span className={test.ok ? 'cx-ok' : 'cx-bad'}>{test.text}</span> : null}
            </div>
          ) : !editing ? (
            <p className="cx-muted">{t('wizard.test_after_create')}</p>
          ) : null}
          {!d.abilities.includes('events') ? <Alert tone="info">{t('wizard.no_events_ability')}</Alert> : null}
          <button type="button" className="cx-disclose" aria-expanded={advanced} onClick={() => setAdvanced(!advanced)}>
            {advanced ? '▾' : '▸'} {t('wizard.advanced')}
          </button>
          {advanced ? (
            <>
              <Field name="event_types" label={t('field.event_types')} help={t('help.event_types')}>
                <div className="cx-checks">
                  {groups.map((g) => (
                    <fieldset key={g}>
                      <legend>{g}</legend>
                      {options.events.filter((e) => e.group === g && e.type !== 'app.test').map((e) => (
                        <label key={e.type} title={e.description}>
                          <input
                            type="checkbox"
                            checked={d.event_types.includes(e.type)}
                            onChange={(x) => set('event_types', x.target.checked ? [...d.event_types, e.type] : d.event_types.filter((y) => y !== e.type))}
                          />{' '}
                          <code>{e.type}</code>
                        </label>
                      ))}
                    </fieldset>
                  ))}
                </div>
              </Field>
              <Field name="mask_numbers" label={t('field.mask_numbers')} help={t('help.mask_numbers')}>
                <Toggle checked={d.mask_numbers} onChange={(v) => set('mask_numbers', v)} />
              </Field>
            </>
          ) : null}
        </Fields>
      ) : null}
    </Modal>
  );
}

/** Shown once after creating an app or making a new key: the values are never shown again. */
export function CredentialsDialog({ app, credentials, baseUrl, onClose }: { app: App; credentials: Credentials; baseUrl: string; onClose: () => void }) {
  const t = useT('captainconnect');
  const [copied, setCopied] = useState('');

  function copy(label: string, value: string): void {
    void navigator.clipboard?.writeText(value).then(() => setCopied(label));
  }

  const rows: [string, string, string][] = [
    ['refresh_token', t('cred.refresh_token'), credentials.refresh_token],
    ['access_token', t('cred.access_token'), credentials.access_token],
  ];
  if (credentials.signing_secret) {
    rows.push(['signing_secret', t('cred.signing_secret'), credentials.signing_secret]);
  }

  return (
    <Modal
      title={t('cred.title', { name: app.name })}
      hint={t('cred.hint')}
      size="lg"
      onClose={onClose}
      footer={
        <Button type="button" variant="primary" viewOk onClick={onClose}>
          {t('cred.done')}
        </Button>
      }
    >
      <Alert tone="warning">{t('cred.once')}</Alert>
      {rows.map(([k, label, v]) => (
        <div key={k} className="cx-secret">
          <div className="cx-secret-head">
            <strong>{label}</strong>
            <Button type="button" variant="ghost" viewOk onClick={() => copy(k, v)}>
              {copied === k ? t('cred.copied') : t('cred.copy')}
            </Button>
          </div>
          <code>{v}</code>
          <p className="cx-muted">{t(`cred.${k}_help`)}</p>
        </div>
      ))}
      <h3 className="cx-h3">{t('cred.try_title')}</h3>
      <pre className="cx-code">{t('text.curl_s_api_v1_connect_me_h_authorization_bea', { baseUrl: String(baseUrl), n: String(credentials.access_token.slice(0, 12)) })}</pre>
      <p className="cx-muted">{t('cred.refresh_help', { url: `${baseUrl}/api/v1/auth/token/refresh` })}</p>
    </Modal>
  );
}
