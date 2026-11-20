import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Page, Panel, Toggle, usePageLoading, useToast } from '@captaincore/ui';
import './webrtc.css';

export const routePath = '/webrtc';

type Settings = {
  enabled: boolean;
  keepalive_seconds: number;
  register_expires: number;
  startup_jitter_ms: number;
  reconnect_delay_ms: number;
  reconnect_max_ms: number;
  reconnect_attempts: number;
  parked_poll_ms: number;
  ice_gathering_timeout_ms: number;
  events_reconnect_delay_ms: number;
  events_reconnect_max_ms: number;
  desk_poll_ms: number;
  wallboard_poll_ms: number;
  qualify_frequency: number;
};

const empty: Settings = {
  enabled: true,
  keepalive_seconds: 25,
  register_expires: 300,
  startup_jitter_ms: 8000,
  reconnect_delay_ms: 2000,
  reconnect_max_ms: 30000,
  reconnect_attempts: 32,
  parked_poll_ms: 5000,
  ice_gathering_timeout_ms: 400,
  events_reconnect_delay_ms: 2000,
  events_reconnect_max_ms: 30000,
  desk_poll_ms: 20000,
  wallboard_poll_ms: 15000,
  qualify_frequency: 0,
};

function num(raw: unknown, fallback: number): number {
  const n = Number(raw);
  return Number.isFinite(n) ? n : fallback;
}

export function WebrtcPage() {
  const t = useT('webrtc');
  const toast = useToast();
  const [form, setForm] = useState<Settings>(empty);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loading, finishLoading] = usePageLoading();

  useEffect(() => {
    void (async () => {
      const res = await api('GET', '/api/v1/webrtc/settings');
      if (res.ok && res.data.settings && typeof res.data.settings === 'object') {
        const s = res.data.settings as Record<string, unknown>;
        setForm({
          enabled: s.enabled !== false,
          keepalive_seconds: num(s.keepalive_seconds, empty.keepalive_seconds),
          register_expires: num(s.register_expires, empty.register_expires),
          startup_jitter_ms: num(s.startup_jitter_ms, empty.startup_jitter_ms),
          reconnect_delay_ms: num(s.reconnect_delay_ms, empty.reconnect_delay_ms),
          reconnect_max_ms: num(s.reconnect_max_ms, empty.reconnect_max_ms),
          reconnect_attempts: num(s.reconnect_attempts, empty.reconnect_attempts),
          parked_poll_ms: num(s.parked_poll_ms, empty.parked_poll_ms),
          ice_gathering_timeout_ms: num(s.ice_gathering_timeout_ms, empty.ice_gathering_timeout_ms),
          events_reconnect_delay_ms: num(s.events_reconnect_delay_ms, empty.events_reconnect_delay_ms),
          events_reconnect_max_ms: num(s.events_reconnect_max_ms, empty.events_reconnect_max_ms),
          desk_poll_ms: num(s.desk_poll_ms, empty.desk_poll_ms),
          wallboard_poll_ms: num(s.wallboard_poll_ms, empty.wallboard_poll_ms),
          qualify_frequency: num(s.qualify_frequency, empty.qualify_frequency),
        });
        setError(null);
      } else {
        setError(t('error.load'));
      }
      finishLoading();
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load once on mount
  }, [finishLoading]);

  async function onSave(e: FormEvent): Promise<void> {
    e.preventDefault();
    setSaving(true);
    setError(null);
    const res = await api('PUT', '/api/v1/webrtc/settings', { ...form });
    setSaving(false);
    if (!res.ok) {
      setError(t('error.save'));
      return;
    }
    toast(t('saved'));
  }

  function setNum(key: keyof Settings, value: string): void {
    const n = Number(value);
    setForm((f) => ({ ...f, [key]: Number.isFinite(n) ? n : f[key] }));
  }

  if (loading) {
    return <Page title={t('page.title')} />;
  }

  return (
    <Page title={t('page.title')} lede={t('lede')}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Alert tone="info">{t('help.stun')}</Alert>
      <form className="webrtc-form" onSubmit={(e) => void onSave(e)}>
        <Panel title={t('panel.session')}>
          <Fields>
            <Field name="enabled" label={t('label.enabled')} help={t('help.enabled')}>
              <Toggle
                checked={form.enabled}
                onChange={(checked) => setForm((f) => ({ ...f, enabled: checked }))}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field name="keepalive_seconds" label={t('label.keepalive_seconds')} help={t('help.keepalive_seconds')}>
              <input type="number" min={5} max={120} value={form.keepalive_seconds} onChange={(e) => setNum('keepalive_seconds', e.target.value)} />
            </Field>
            <Field name="register_expires" label={t('label.register_expires')} help={t('help.register_expires')}>
              <input type="number" min={60} max={3600} value={form.register_expires} onChange={(e) => setNum('register_expires', e.target.value)} />
            </Field>
            <Field name="ice_gathering_timeout_ms" label={t('label.ice_gathering_timeout_ms')} help={t('help.ice_gathering_timeout_ms')}>
              <input type="number" min={100} max={5000} value={form.ice_gathering_timeout_ms} onChange={(e) => setNum('ice_gathering_timeout_ms', e.target.value)} />
            </Field>
            <Field name="qualify_frequency" label={t('label.qualify_frequency')} help={t('help.qualify_frequency')}>
              <input type="number" min={0} max={3600} value={form.qualify_frequency} onChange={(e) => setNum('qualify_frequency', e.target.value)} />
            </Field>
          </Fields>
        </Panel>
        <Panel title={t('panel.load')}>
          <Fields>
            <Field name="startup_jitter_ms" label={t('label.startup_jitter_ms')} help={t('help.startup_jitter_ms')}>
              <input type="number" min={0} max={60000} value={form.startup_jitter_ms} onChange={(e) => setNum('startup_jitter_ms', e.target.value)} />
            </Field>
            <Field name="reconnect_delay_ms" label={t('label.reconnect_delay_ms')} help={t('help.reconnect_delay_ms')}>
              <input type="number" min={250} max={60000} value={form.reconnect_delay_ms} onChange={(e) => setNum('reconnect_delay_ms', e.target.value)} />
            </Field>
            <Field name="reconnect_max_ms" label={t('label.reconnect_max_ms')} help={t('help.reconnect_max_ms')}>
              <input type="number" min={1000} max={120000} value={form.reconnect_max_ms} onChange={(e) => setNum('reconnect_max_ms', e.target.value)} />
            </Field>
            <Field name="reconnect_attempts" label={t('label.reconnect_attempts')} help={t('help.reconnect_attempts')}>
              <input type="number" min={1} max={100} value={form.reconnect_attempts} onChange={(e) => setNum('reconnect_attempts', e.target.value)} />
            </Field>
            <Field name="events_reconnect_delay_ms" label={t('label.events_reconnect_delay_ms')} help={t('help.events_reconnect_delay_ms')}>
              <input type="number" min={250} max={60000} value={form.events_reconnect_delay_ms} onChange={(e) => setNum('events_reconnect_delay_ms', e.target.value)} />
            </Field>
            <Field name="events_reconnect_max_ms" label={t('label.events_reconnect_max_ms')} help={t('help.events_reconnect_max_ms')}>
              <input type="number" min={1000} max={120000} value={form.events_reconnect_max_ms} onChange={(e) => setNum('events_reconnect_max_ms', e.target.value)} />
            </Field>
            <Field name="parked_poll_ms" label={t('label.parked_poll_ms')} help={t('help.parked_poll_ms')}>
              <input type="number" min={1000} max={60000} value={form.parked_poll_ms} onChange={(e) => setNum('parked_poll_ms', e.target.value)} />
            </Field>
            <Field name="desk_poll_ms" label={t('label.desk_poll_ms')} help={t('help.desk_poll_ms')}>
              <input type="number" min={2000} max={120000} value={form.desk_poll_ms} onChange={(e) => setNum('desk_poll_ms', e.target.value)} />
            </Field>
            <Field name="wallboard_poll_ms" label={t('label.wallboard_poll_ms')} help={t('help.wallboard_poll_ms')}>
              <input type="number" min={2000} max={120000} value={form.wallboard_poll_ms} onChange={(e) => setNum('wallboard_poll_ms', e.target.value)} />
            </Field>
          </Fields>
          <div className="ax-actions">
            <Button type="submit" variant="primary" disabled={saving}>
              {t('action.save')}
            </Button>
          </div>
        </Panel>
      </form>
    </Page>
  );
}
