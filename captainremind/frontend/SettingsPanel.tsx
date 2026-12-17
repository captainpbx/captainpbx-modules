import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Panel, Table, Toggle, useToast } from '@captaincore/ui';
import { WindowFields } from './TypeForm';
import { call, fmtLocal, type Options, type Settings } from './remindTypes';

type Suppression = { number: string; reason: string; source: string; created_at: string };

export function SettingsPanel({ options, onSaved }: { options: Options; onSaved: (s: Settings) => void }) {
  const t = useT('captainremind');
  const toast = useToast();
  const [s, setS] = useState<Settings>(options.settings);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [optOuts, setOptOuts] = useState<Suppression[]>([]);
  const [number, setNumber] = useState('');
  const readOnly = !options.can.admin;

  const loadOptOuts = (): void => {
    call<{ items: Suppression[] }>('GET', '/api/v1/captainremind/suppressions')
      .then((r) => setOptOuts(r.items))
      .catch(() => setOptOuts([]));
  };

  useEffect(loadOptOuts, []);

  const set = (patch: Partial<Settings>): void => setS({ ...s, ...patch });

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    try {
      const res = await call<{ settings: Settings }>('PUT', '/api/v1/captainremind/settings', s as unknown as Record<string, unknown>);
      setS(res.settings);
      onSaved(res.settings);
      toast.success(t('settings.saved'));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function addOptOut(): Promise<void> {
    try {
      await call('POST', '/api/v1/captainremind/suppressions', { number });
      setNumber('');
      loadOptOuts();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  async function removeOptOut(n: string): Promise<void> {
    await call('DELETE', `/api/v1/captainremind/suppressions/${encodeURIComponent(n)}`);
    loadOptOuts();
  }

  const voices = options.voices;

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {readOnly ? <Alert tone="info">{t('settings.read_only')}</Alert> : null}
      <fieldset className="rm-lock" disabled={readOnly}>
      <Panel title={t('settings.business')}>
        <Fields>
          <Field name="business_name" label={t('field.business_name')} help={t('help.business_name')}>
            <input value={s.business_name} maxLength={128} onChange={(e) => set({ business_name: e.target.value })} />
          </Field>
          <Field name="callback_number" label={t('field.callback_number')} help={t('help.callback_number')}>
            <input value={s.callback_number} inputMode="tel" onChange={(e) => set({ callback_number: e.target.value })} />
          </Field>
          <Field name="caller_id" label={t('field.caller_id')} help={t('help.caller_id')}>
            <select value={s.caller_id} onChange={(e) => set({ caller_id: e.target.value })}>
              <option value="">{t('caller_id.route')}</option>
              {options.caller_ids.map((c) => (
                <option key={c.number} value={c.number}>
                  {c.label}
                </option>
              ))}
            </select>
          </Field>
          <Field name="timezone" label={t('field.timezone')} help={t('help.timezone')}>
            <select value={s.timezone} onChange={(e) => set({ timezone: e.target.value })}>
              {options.timezones.map((z) => (
                <option key={z} value={z}>
                  {z}
                </option>
              ))}
            </select>
          </Field>
          <Field name="default_voice" label={t('field.default_voice')} help={t('help.default_voice')}>
            <select value={s.default_voice} onChange={(e) => set({ default_voice: e.target.value })}>
              <option value="">{t('voice.automatic')}</option>
              {voices.map((v) => (
                <option key={v.id} value={v.id}>
                  {v.label}
                </option>
              ))}
            </select>
          </Field>
          <Field name="alert_email" label={t('field.alert_email')} help={t('help.alert_email')}>
            <input type="email" value={s.alert_email} onChange={(e) => set({ alert_email: e.target.value })} />
          </Field>
        </Fields>
      </Panel>

      <Panel title={t('settings.hours')}>
        <p className="rm-muted">{t('settings.hours_lede', s.hard_window)}</p>
        <WindowFields
          days={s.window_days}
          start={s.window_start}
          end={s.window_end}
          hard={s.hard_window}
          onChange={(w) => set({ window_days: w.days, window_start: w.start, window_end: w.end })}
        />
      </Panel>

      <Panel title={t('settings.safety')}>
        <Fields>
          <Field name="paused" label={t('field.pause_all')} help={t('help.pause_all')}>
            <Toggle checked={s.paused} onChange={(v) => set({ paused: v })} />
          </Field>
          <Field name="daily_cap" label={t('field.daily_cap')} help={t('help.daily_cap')}>
            <input type="number" min={1} max={5} value={s.daily_cap} onChange={(e) => set({ daily_cap: Number(e.target.value) })} />
          </Field>
          <Field name="require_consent" label={t('field.require_consent')} help={t('help.require_consent')}>
            <Toggle checked={s.require_consent} onChange={(v) => set({ require_consent: v })} />
          </Field>
          <Field name="allow_international" label={t('field.allow_international')} help={t('help.allow_international')}>
            <Toggle checked={s.allow_international} onChange={(v) => set({ allow_international: v })} />
          </Field>
          <Field name="home_country_code" label={t('field.home_country_code')} help={t('help.home_country_code')}>
            <input value={s.home_country_code} inputMode="numeric" maxLength={4} placeholder="44" onChange={(e) => set({ home_country_code: e.target.value.replace(/\D/g, '') })} />
          </Field>
          <Field name="retention_days" label={t('field.retention_days')} help={t('help.retention_days')}>
            <input type="number" min={7} max={730} value={s.retention_days} onChange={(e) => set({ retention_days: Number(e.target.value) })} />
          </Field>
        </Fields>
        <details className="rm-advanced">
          <summary>{t('section.advanced')}</summary>
          <Fields>
            <Field name="max_concurrent" label={t('field.max_concurrent')} help={t('help.max_concurrent')}>
              <input type="number" min={1} max={30} value={s.max_concurrent} onChange={(e) => set({ max_concurrent: Number(e.target.value) })} />
            </Field>
            <Field name="calls_per_minute" label={t('field.calls_per_minute')} help={t('help.calls_per_minute')}>
              <input type="number" min={1} max={120} value={s.calls_per_minute} onChange={(e) => set({ calls_per_minute: Number(e.target.value) })} />
            </Field>
          </Fields>
        </details>
        {readOnly ? null : (
          <div className="rm-inline rm-panel-gap">
            <Button variant="primary" type="button" busy={busy} onClick={() => void save()}>
              {t('action.save_settings')}
            </Button>
          </div>
        )}
      </Panel>
      </fieldset>

      <Panel title={t('settings.optouts')}>
        <p className="rm-muted">{t('settings.optouts_lede')}</p>
        <fieldset className="rm-lock" disabled={!options.can.worklist}>
        <Fields compact>
          <Field name="optout_number" label={t('field.optout_number')} help={t('help.optout_number')}>
            <input value={number} inputMode="tel" onChange={(e) => setNumber(e.target.value)} />
          </Field>
        </Fields>
        <Button type="button" variant="secondary" disabled={number.trim() === '' || !options.can.worklist} onClick={() => void addOptOut()}>
          {t('action.add_optout')}
        </Button>
        </fieldset>
        <Table
          className="rm-panel-gap"
          empty={optOuts.length === 0 ? t('settings.optouts_empty') : undefined}
          columns={[
            { key: 'number', header: t('col.number') },
            { key: 'reason', header: t('col.reason') },
            { key: 'when', header: t('col.when') },
            { key: 'actions', header: '' },
          ]}
          rows={optOuts.map((o) => ({
            key: o.number,
            number: o.number,
            reason: t(`optout_reason.${o.reason}`),
            when: fmtLocal(o.created_at, s.timezone),
            actions: (
              <Button type="button" variant="ghost" disabled={readOnly} onClick={() => void removeOptOut(o.number)}>
                {t('action.remove')}
              </Button>
            ),
          }))}
        />
      </Panel>
    </div>
  );
}
