import { useEffect, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { IconBeacon } from '@captaincore/icons';
import { Alert, Button, Field, Fields, Modal } from '@captaincore/ui';
import { duration, type IncidentRow } from './codeTypes';
import './captaincode.css';

type CallableCode = { id: string; name: string; short_name: string; color: string; priority: string; dial_number: string; ask_location: string };
type PortalIncident = IncidentRow & {
  my: { alerted: boolean; manager: boolean; answer: { kind: string; channel: string; at: string } | null; alarm: boolean };
  counts: { responding: number; cannot: number };
};
type State = { can_call: CallableCode[]; incidents: PortalIncident[] };

const SOUND_KEY = 'captaincode.portal.sound';

function readSound(): boolean {
  try {
    return window.localStorage.getItem(SOUND_KEY) === 'on';
  } catch {
    return false;
  }
}

/**
 * User portal: the live emergency panel. It always shows the current state from the server, never a
 * queue of old alerts. The portal socket only says "something changed"; the panel then re-reads. It
 * also re-reads after every reconnect and every 30 seconds in case the socket is down. An incident
 * alarms (sound, browser notification) only while it still needs this person: alerted and not yet
 * answered, or managing and nobody has acknowledged. Closed incidents disappear.
 */
export function PortalBanner() {
  const t = useT('captaincode');
  const [state, setState] = useState<State>({ can_call: [], incidents: [] });
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [closing, setClosing] = useState<{ id: string; status: 'resolve' | 'false-alarm' } | null>(null);
  const [notes, setNotes] = useState('');
  const [calling, setCalling] = useState(false);
  const [sound, setSound] = useState(readSound);
  const audio = useRef<AudioContext | null>(null);
  const shown = useRef(new Map<string, Notification>());

  async function load(): Promise<void> {
    const res = await api('GET', '/api/v1/captaincode/portal/state');
    if (res.ok) {
      setState(res.data as unknown as State);
    }
  }

  useEffect(() => {
    void load();
    const onSignal = (e: Event) => {
      const d = (e as CustomEvent).detail as { signal?: string } | undefined;
      if (d?.signal === 'captaincode.changed') {
        void load();
      }
    };
    const onConnected = () => void load();
    window.addEventListener('captain:signal', onSignal);
    window.addEventListener('captain:portal:connected', onConnected);
    const h = window.setInterval(() => void load(), 30000);
    return () => {
      window.removeEventListener('captain:signal', onSignal);
      window.removeEventListener('captain:portal:connected', onConnected);
      window.clearInterval(h);
    };
  }, []);

  const alarming = state.incidents.filter((i) => i.my.alarm);

  // Alarm sound: short beeps every 2 seconds while anything still needs this person.
  useEffect(() => {
    if (!sound || alarming.length === 0) {
      return;
    }
    const beep = () => {
      try {
        audio.current ??= new AudioContext();
        const ctx = audio.current;
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = 880;
        gain.gain.value = 0.15;
        osc.connect(gain).connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.35);
      } catch {
        /* sound not available */
      }
    };
    beep();
    const h = window.setInterval(beep, 2000);
    return () => window.clearInterval(h);
  }, [sound, alarming.length]);

  // Browser notifications: one per alarming incident, closed as soon as it no longer needs this person.
  useEffect(() => {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
      return;
    }
    const want = new Set(alarming.map((i) => i.id));
    for (const [id, n] of shown.current) {
      if (!want.has(id)) {
        n.close();
        shown.current.delete(id);
      }
    }
    for (const i of alarming) {
      if (!shown.current.has(i.id) && document.visibilityState !== 'visible') {
        const n = new Notification(`${i.code.name ?? ''} · ${i.location_name || t('incident.no_location')}`, { body: t('portal.notify_body'), tag: `captaincode-${i.id}`, requireInteraction: true });
        n.onclick = () => window.focus();
        shown.current.set(i.id, n);
      }
    }
  }, [alarming.map((i) => i.id).join(',')]);

  async function act(key: string, url: string, body: Record<string, unknown> = {}): Promise<boolean> {
    setBusy(key);
    setError('');
    const res = await api('POST', url, body);
    setBusy('');
    if (!res.ok) {
      setError(formatApiError(res.data, t('portal.failed')));
      return false;
    }
    setState(res.data as unknown as State);
    return true;
  }

  function enableSound(on: boolean): void {
    setSound(on);
    try {
      window.localStorage.setItem(SOUND_KEY, on ? 'on' : 'off');
    } catch {
      /* per-browser setting only */
    }
    if (on) {
      try {
        audio.current ??= new AudioContext();
        void audio.current.resume();
      } catch {
        /* ignore */
      }
      if (typeof Notification !== 'undefined' && Notification.permission === 'default') {
        void Notification.requestPermission();
      }
    }
  }

  if (state.incidents.length === 0 && state.can_call.length === 0) {
    return null;
  }
  const base = '/api/v1/captaincode/portal/incidents';

  return (
    <div className="cc-portal">
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="cc-inline cc-portal__bar">
        {state.can_call.length ? (
          <Button type="button" variant="danger" className="cc-emergency" onClick={() => setCalling(true)}>
            <IconBeacon />
            {t('portal.emergency')}
          </Button>
        ) : null}
        {state.incidents.length ? (
          <Button type="button" variant="ghost" onClick={() => enableSound(!sound)}>
            {sound ? t('portal.sound_off') : t('portal.sound_on')}
          </Button>
        ) : null}
      </div>
      {state.incidents.map((i) => (
        <div key={i.id} className={`cc-portal__item cc-border-${i.code.color ?? 'red'}${i.my.alarm ? ' is-alarm' : ' is-quiet'}`} role={i.my.alarm ? 'alert' : undefined}>
          <div>
            <strong>{i.code.name}</strong> · {i.location_name || t('incident.no_location')}
            {i.department ? ` · ${i.department}` : ''}
            <div className="cc-muted">
              {i.number} · {duration(i.duration_seconds)} · {t('portal.counts', { r: i.counts.responding, c: i.counts.cannot })}
              {i.status === 'acknowledged' ? ` · ${t('status.acknowledged')}` : ''}
            </div>
            {i.my.answer ? <div>{t(`portal.answered_${i.my.answer.kind}`)} {i.my.answer.channel !== 'user_portal' ? t('portal.by_phone') : ''}</div> : null}
          </div>
          <span className="cc-inline">
            {i.my.alerted && !i.my.answer ? (
              <>
                <Button variant="primary" type="button" busy={busy === i.id + 'r'} onClick={() => void act(i.id + 'r', `${base}/${i.id}/responses`, { kind: 'responding' })}>
                  {t('action.responding')}
                </Button>
                <Button type="button" variant="secondary" busy={busy === i.id + 'c'} onClick={() => void act(i.id + 'c', `${base}/${i.id}/responses`, { kind: 'cannot' })}>
                  {t('action.cannot')}
                </Button>
              </>
            ) : null}
            {i.my.manager ? (
              <>
                <Button type="button" variant="danger" onClick={() => setClosing({ id: i.id, status: 'resolve' })}>
                  {t('action.all_clear')}
                </Button>
                <Button type="button" variant="ghost" onClick={() => setClosing({ id: i.id, status: 'false-alarm' })}>
                  {t('action.false_alarm')}
                </Button>
                <Button type="button" variant="ghost" busy={busy === i.id + 'p'} onClick={() => void act(i.id + 'p', `${base}/${i.id}/repeat`)}>
                  {t('action.repeat')}
                </Button>
              </>
            ) : null}
          </span>
        </div>
      ))}
      {closing ? (
        <Modal
          title={closing.status === 'resolve' ? t('confirm.all_clear.title') : t('confirm.false_alarm.title')}
          hint={closing.status === 'resolve' ? t('confirm.all_clear.body') : t('confirm.false_alarm.body')}
          size="md"
          onClose={() => setClosing(null)}
          footer={
            <>
              <Button type="button" variant="secondary" onClick={() => setClosing(null)}>
                {t('action.cancel')}
              </Button>
              <Button
                type="button"
                variant="danger"
                busy={busy === 'close'}
                onClick={() =>
                  void act('close', `${base}/${closing.id}/${closing.status}`, { notes }).then((ok) => {
                    if (ok) {
                      setClosing(null);
                      setNotes('');
                    }
                  })
                }
              >
                {closing.status === 'resolve' ? t('action.all_clear') : t('action.false_alarm')}
              </Button>
            </>
          }
        >
          <Fields>
            <Field name="portal_notes" label={t('field.resolution_notes')} help={t('help.resolution_notes')}>
              <textarea className="cc-textarea" value={notes} maxLength={4000} onChange={(e) => setNotes(e.target.value)} />
            </Field>
          </Fields>
        </Modal>
      ) : null}
      {calling ? <CallDialog codes={state.can_call} onClose={() => setCalling(false)} onDone={(s) => { setState(s); setCalling(false); }} /> : null}
    </div>
  );
}

/** Call a code from the portal: choose, add the location, then press and hold to send. */
function CallDialog({ codes, onClose, onDone }: { codes: CallableCode[]; onClose: () => void; onDone: (s: State) => void }) {
  const t = useT('captaincode');
  const [codeId, setCodeId] = useState(codes[0]?.id ?? '');
  const [location, setLocation] = useState('');
  const [progress, setProgress] = useState(0);
  const [error, setError] = useState('');
  const timer = useRef<number | null>(null);
  const code = codes.find((c) => c.id === codeId);
  const ready = !!code && !(code.ask_location === 'required' && location === '');

  async function send(): Promise<void> {
    const res = await api('POST', '/api/v1/captaincode/portal/incidents', { code_id: codeId, location });
    if (!res.ok) {
      setError(formatApiError(res.data, t('portal.failed')));
      setProgress(0);
      return;
    }
    onDone(res.data as unknown as State);
  }

  function start(): void {
    if (!ready || timer.current !== null) {
      return;
    }
    const began = Date.now();
    timer.current = window.setInterval(() => {
      const p = Math.min(1, (Date.now() - began) / 2000);
      setProgress(p);
      if (p >= 1) {
        stop();
        void send();
      }
    }, 50);
  }

  function stop(): void {
    if (timer.current !== null) {
      window.clearInterval(timer.current);
      timer.current = null;
    }
  }

  useEffect(() => stop, []);

  return (
    <Modal title={t('portal.call_title')} hint={t('portal.call_hint')} size="md" onClose={onClose}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Fields>
        <Field name="portal_code" label={t('field.code')} help={t('help.activate_code')}>
          <select value={codeId} onChange={(e) => setCodeId(e.target.value)}>
            {codes.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </Field>
        <Field name="portal_location" label={t('field.location')} help={t('help.activate_location')}>
          <input value={location} inputMode="numeric" maxLength={8} placeholder={t('placeholder.location')} onChange={(e) => setLocation(e.target.value.replace(/\D/g, ''))} />
        </Field>
      </Fields>
      <button
        type="button"
        className="cc-hold"
        disabled={!ready}
        onPointerDown={start}
        onPointerUp={() => { stop(); if (progress < 1) setProgress(0); }}
        onPointerLeave={() => { stop(); if (progress < 1) setProgress(0); }}
        onKeyDown={(e) => { if (e.key === ' ' || e.key === 'Enter') start(); }}
        onKeyUp={() => { stop(); if (progress < 1) setProgress(0); }}
      >
        <span className="cc-hold__fill" style={{ width: `${progress * 100}%` }} />
        <span className="cc-hold__label">{code ? t('portal.hold', { name: code.name }) : t('activate.pick')}</span>
      </button>
    </Modal>
  );
}
