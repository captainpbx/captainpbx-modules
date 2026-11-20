import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, ApiDocsLink, Badge, Button, Confirm, DestinationPicker, EmptyState, Field, Fields, Modal, Panel, Table, Toggle, type DestinationValue } from '@captaincore/ui';
import { call, fieldErrors, when, type App, type Delivery, type Flow, type FlowKind, type Options, type Stream } from './connectTypes';

/** Folded "How it works" list: one step per line of the text. */
export function HowItWorks({ text }: { text: string }) {
  const t = useT('captainconnect');
  const [open, setOpen] = useState(false);
  return (
    <div className="cx-how">
      <button type="button" className="cx-disclose" aria-expanded={open} onClick={() => setOpen(!open)}>
        {open ? '▾' : '▸'} {t('how.show')}
      </button>
      {open ? (
        <ol className="cx-steps">
          {text.split('\n').map((line) => (
            <li key={line}>{line}</li>
          ))}
        </ol>
      ) : null}
    </div>
  );
}

export function appStatus(a: App, t: (k: string) => string) {
  if (!a.enabled) return <Badge>{t('status.off')}</Badge>;
  if (a.failing_since) return <Badge tone="bad">{t('status.failing')}</Badge>;
  if (a.last_success_at) return <Badge tone="ok">{t('status.working')}</Badge>;
  return <Badge tone="warn">{t('status.waiting')}</Badge>;
}

// ---- Activity ----

export function ActivityPanel({ options, apps }: { options: Options; apps: App[] }) {
  const t = useT('captainconnect');
  const [appId, setAppId] = useState('');
  const [status, setStatus] = useState('');
  const [rows, setRows] = useState<Delivery[]>([]);
  const [open, setOpen] = useState<Delivery | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');

  async function load(): Promise<void> {
    try {
      const q = new URLSearchParams();
      if (appId) q.set('app_id', appId);
      if (status) q.set('status', status);
      const r = await call<{ deliveries: Delivery[] }>('GET', `/api/v1/connect/activity?${q.toString()}`);
      setRows(r.deliveries);
      setError('');
    } catch (e) {
      setError((e as Error).message);
    }
  }

  useEffect(() => {
    void load();
    const id = window.setInterval(() => void load(), 10000);
    return () => window.clearInterval(id);
  }, [appId, status]);

  async function retry(d: Delivery): Promise<void> {
    setBusy(d.id);
    try {
      await call('POST', `/api/v1/connect/deliveries/${d.id}/retry`);
      await load();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  return (
    <div>
      <p className="cx-muted">{t('activity.lede')}</p>
      <div className="cx-inline cx-gap">
        <Field name="activity-app" label={t('field.app')} help={t('help.activity_app')}>
          <select value={appId} onChange={(e) => setAppId(e.target.value)}>
            <option value="">{t('activity.all_apps')}</option>
            {apps.map((a) => (
              <option key={a.id} value={a.id}>
                {a.name}
              </option>
            ))}
          </select>
        </Field>
        <Field name="activity-status" label={t('field.status')} help={t('help.activity_status')}>
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t('activity.any_status')}</option>
            {['delivered', 'pending', 'failed', 'skipped'].map((s) => (
              <option key={s} value={s}>
                {t(`delivery.${s}`)}
              </option>
            ))}
          </select>
        </Field>
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState title={t('activity.empty_title')}>{t('activity.empty_body')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'when', header: t('col.when') },
            { key: 'event', header: t('col.event') },
            { key: 'app', header: t('col.app') },
            { key: 'result', header: t('col.result') },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((d) => ({
            key: d.id,
            when: when(d.event.occurred_at),
            event: <code>{d.event.type}</code>,
            app: d.app_name,
            result: (
              <span>
                <Badge tone={d.status === 'delivered' ? 'ok' : d.status === 'failed' ? 'bad' : d.status === 'pending' && d.attempts > 0 ? 'warn' : 'muted'}>{t(`delivery.${d.status}`)}</Badge>{' '}
                <span className="cx-muted">
                  {d.http_code ? `HTTP ${d.http_code}` : ''}
                  {d.latency_ms !== null ? ` · ${d.latency_ms} ms` : ''}
                  {d.attempts > 1 ? ` · ${t('activity.attempts', { n: d.attempts })}` : ''}
                  {d.status === 'pending' && d.attempts > 0 ? ` · ${t('activity.next_try', { at: when(d.next_at) })}` : ''}
                </span>
                {d.error ? <div className="cx-bad">{d.error}</div> : null}
              </span>
            ),
            actions: (
              <span className="cx-inline">
                <Button type="button" variant="ghost" viewOk onClick={() => setOpen(d)}>
                  {t('action.view')}
                </Button>
                {options.can.write && d.status !== 'pending' ? (
                  <Button type="button" variant="ghost" busy={busy === d.id} onClick={() => void retry(d)}>
                    {t('action.send_again')}
                  </Button>
                ) : null}
              </span>
            ),
          }))}
        />
      )}
      {open ? (
        <Modal title={open.event.type} hint={t('activity.payload_hint')} size="lg" onClose={() => setOpen(null)}>
          <pre className="cx-code">{JSON.stringify(open.event, null, 2)}</pre>
        </Modal>
      ) : null}
    </div>
  );
}

// ---- Call flows and live audio ----

const KINDS: FlowKind[] = ['flow', 'lookup', 'listen', 'talk'];

type FlowDraft = { id?: string; kind: FlowKind; name: string; app_id: string; url: string; timeout: number; next: DestinationValue; enabled: boolean };

export function FlowsPanel({ options, apps }: { options: Options; apps: App[] }) {
  const t = useT('captainconnect');
  const [flows, setFlows] = useState<Flow[]>([]);
  const [streams, setStreams] = useState<Stream[]>([]);
  const [editing, setEditing] = useState<FlowDraft | null>(null);
  const [deleting, setDeleting] = useState<Flow | null>(null);
  const [error, setError] = useState('');
  const can = options.can.write;

  async function load(): Promise<void> {
    try {
      const r = await call<{ flows: Flow[]; streams: Stream[] }>('GET', '/api/v1/connect/flows');
      setFlows(r.flows);
      setStreams(r.streams);
      setError('');
    } catch (e) {
      setError((e as Error).message);
    }
  }

  useEffect(() => {
    void load();
  }, []);

  function blank(kind: FlowKind): FlowDraft {
    return { kind, name: '', app_id: apps[0]?.id ?? '', url: '', timeout: 3, next: { type: 'hangup', id: null }, enabled: true };
  }

  async function remove(f: Flow): Promise<void> {
    try {
      await call('DELETE', `/api/v1/connect/flows/${f.id}`);
      setDeleting(null);
      await load();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  return (
    <div>
      <p className="cx-muted">{t('flows.lede')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {apps.length === 0 ? <Alert tone="info">{t('flows.need_app')}</Alert> : null}
      {can && apps.length > 0 ? (
        <div className="cx-cards cx-gap">
          {KINDS.map((k) => (
            <button key={k} type="button" className="cx-card" onClick={() => setEditing(blank(k))}>
              <strong>{t(`kind.${k}`)}</strong>
              <span>{t(`kind.${k}_body`)}</span>
            </button>
          ))}
        </div>
      ) : null}
      {flows.length === 0 ? (
        <EmptyState title={t('flows.empty_title')}>{t('flows.empty_body')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('col.name') },
            { key: 'kind', header: t('col.kind') },
            { key: 'app', header: t('col.app') },
            { key: 'next', header: t('col.next') },
            { key: 'status', header: t('col.status') },
            { key: 'actions', header: '' },
          ]}
          rows={flows.map((f) => ({
            key: f.id,
            name: f.name,
            kind: t(`kind.${f.kind}`),
            app: f.app_name,
            next: f.next_label,
            status: f.enabled ? <Badge tone="ok">{t('status.on')}</Badge> : <Badge>{t('status.off')}</Badge>,
            actions: (
              <span className="cx-inline">
                <Button
                  type="button"
                  variant="secondary"
                  viewOk
                  onClick={() => setEditing({ id: f.id, kind: f.kind, name: f.name, app_id: f.app_id, url: f.url, timeout: f.timeout, next: { type: f.next_type, id: f.next_id, arg: f.next_arg }, enabled: f.enabled })}
                >
                  {can ? t('action.edit') : t('action.view')}
                </Button>
                {can ? (
                  <Button type="button" variant="ghost" onClick={() => setDeleting(f)}>
                    {t('action.delete')}
                  </Button>
                ) : null}
              </span>
            ),
          }))}
        />
      )}
      <h3 className="cx-h3">{t('flows.streams_title')}</h3>
      {streams.length === 0 ? (
        <p className="cx-muted">{t('flows.streams_empty')}</p>
      ) : (
        <Table
          columns={[
            { key: 'when', header: t('col.when') },
            { key: 'mode', header: t('col.kind') },
            { key: 'call', header: t('col.call') },
            { key: 'status', header: t('col.status') },
          ]}
          rows={streams.map((s) => ({
            key: s.stream_id,
            when: when(s.created_at),
            mode: t(`kind.${s.mode}`),
            call: <code>{s.call_id || '—'}</code>,
            status: (
              <span>
                <Badge tone={s.status === 'failed' ? 'bad' : s.status === 'streaming' ? 'ok' : 'muted'}>{t(`stream.${s.status}`)}</Badge>{' '}
                <span className="cx-muted">{s.seconds ? `${s.seconds}s` : ''}</span>
                {s.error ? <div className="cx-bad">{s.error}</div> : null}
              </span>
            ),
          }))}
        />
      )}
      {editing ? <FlowEditor apps={apps} can={can} initial={editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); void load(); }} /> : null}
      {deleting ? (
        <Confirm title={t('flows.delete_title', { name: deleting.name })} body={t('flows.delete_body')} confirmLabel={t('action.delete')} danger onCancel={() => setDeleting(null)} onConfirm={() => void remove(deleting)} />
      ) : null}
    </div>
  );
}

function FlowEditor({ apps, can, initial, onClose, onSaved }: { apps: App[]; can: boolean; initial: FlowDraft; onClose: () => void; onSaved: () => void }) {
  const t = useT('captainconnect');
  const [d, setD] = useState<FlowDraft>(initial);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [advanced, setAdvanced] = useState(false);
  const audio = d.kind === 'listen' || d.kind === 'talk';

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    try {
      const body = { kind: d.kind, name: d.name, app_id: d.app_id, url: d.url, timeout: d.timeout, next_type: d.next.type, next_id: d.next.id, next_arg: d.next.arg ?? null, enabled: d.enabled };
      await call(d.id ? 'PUT' : 'POST', d.id ? `/api/v1/connect/flows/${d.id}` : '/api/v1/connect/flows', body);
      onSaved();
    } catch (e) {
      setErrors(fieldErrors(e));
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={d.id ? t('flow.edit_title', { name: initial.name }) : t(`kind.${d.kind}`)}
      hint={t(`kind.${d.kind}_hint`)}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('action.cancel')}
          </Button>
          {can ? (
            <Button type="button" variant="primary" busy={busy} onClick={() => void save()}>
              {t('action.save')}
            </Button>
          ) : null}
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <HowItWorks text={t(`how.${d.kind}`)} />
      <Fields>
        <Field name="flow-name" label={t('field.name')} help={t('help.flow_name')}>
          <input value={d.name} maxLength={128} placeholder={t(`placeholder.${d.kind}`)} onChange={(e) => setD({ ...d, name: e.target.value })} />
        </Field>
        {errors.name ? <Alert tone="danger">{errors.name}</Alert> : null}
        <Field name="flow-app" label={t('field.app')} help={t('help.flow_app')}>
          <select value={d.app_id} onChange={(e) => setD({ ...d, app_id: e.target.value })}>
            {apps.map((a) => (
              <option key={a.id} value={a.id}>
                {a.name}
              </option>
            ))}
          </select>
        </Field>
        <Field name="flow-url" label={audio ? t('field.ws_url') : t('field.app_url')} help={t(`help.url_${d.kind}`)}>
          <input type="url" value={d.url} maxLength={500} placeholder={audio ? 'wss://example.com/captainpbx/audio' : 'https://example.com/captainpbx/call'} onChange={(e) => setD({ ...d, url: e.target.value })} />
        </Field>
        {errors.url ? <Alert tone="danger">{errors.url}</Alert> : null}
        <DestinationPicker
          value={d.next}
          onChange={(v) => setD({ ...d, next: v })}
          disabled={!can}
          categoryLabel={d.kind === 'listen' ? t('field.next_listen') : d.kind === 'talk' ? t('field.next_talk') : t('field.next_flow')}
          categoryHelp={t(`help.next_${d.kind}`)}
        />
        {errors.next_type ? <Alert tone="danger">{errors.next_type}</Alert> : null}
        <Field name="flow-enabled" label={t('field.enabled')} help={t('help.flow_enabled')}>
          <Toggle checked={d.enabled} onChange={(v) => setD({ ...d, enabled: v })} />
        </Field>
        {!audio ? (
          <>
            <button type="button" className="cx-disclose" aria-expanded={advanced} onClick={() => setAdvanced(!advanced)}>
              {advanced ? '▾' : '▸'} {t('wizard.advanced')}
            </button>
            {advanced ? (
              <Field name="flow-timeout" label={t('field.timeout')} help={t('help.timeout')}>
                <select value={d.timeout} onChange={(e) => setD({ ...d, timeout: Number(e.target.value) })}>
                  {[1, 2, 3, 4, 5, 8, 10].map((s) => (
                    <option key={s} value={s}>
                      {t('flow.seconds', { n: s })}
                    </option>
                  ))}
                </select>
              </Field>
            ) : null}
          </>
        ) : null}
      </Fields>
      <h3 className="cx-h3">{t('flow.reply_title')}</h3>
      <pre className="cx-code">{t(`flow.reply_${d.kind}`)}</pre>
    </Modal>
  );
}

// ---- Settings ----

export function SettingsPanel({ options, onSaved }: { options: Options; onSaved: () => void }) {
  const t = useT('captainconnect');
  const [url, setUrl] = useState(options.settings.screen_pop_url);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    setSaved(false);
    try {
      await call('PUT', '/api/v1/connect/settings', { screen_pop_url: url });
      setSaved(true);
      onSaved();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Panel title={t('settings.screen_pop_title')}>
      <p className="cx-muted">{t('settings.screen_pop_lede')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {saved ? <Alert tone="success">{t('settings.saved')}</Alert> : null}
      <Fields>
        <Field name="screen_pop_url" label={t('field.screen_pop_url')} help={t('help.screen_pop_url')}>
          <input type="url" value={url} maxLength={500} placeholder="https://crm.example.com/search?phone={from}" onChange={(e) => setUrl(e.target.value)} />
        </Field>
      </Fields>
      <div className="cx-inline cx-gap">
        {['{from}', '{extension}', '{call_id}'].map((p) => (
          <Button key={p} type="button" variant="ghost" onClick={() => setUrl(url + p)}>
            {t('settings.insert', { p })}
          </Button>
        ))}
      </div>
      {options.can.write ? (
        <Button type="button" variant="primary" busy={busy} onClick={() => void save()}>
          {t('action.save')}
        </Button>
      ) : null}
    </Panel>
  );
}

// ---- API reference ----

const AUDIO_TO_APP = `{"event":"connected","protocol":"Call","version":"1.0.0"}
{"event":"start","sequenceNumber":"1","streamSid":"ms_5f2…","start":{"streamSid":"ms_5f2…","callSid":"1763600000.101",
  "tracks":["inbound"],"mediaFormat":{"encoding":"audio/x-mulaw","sampleRate":8000,"channels":1},
  "customParameters":{"call_id":"1763600000.101","from":"07700900123","to":"02079460000","mode":"talk","name":"Voice assistant"}}}
{"event":"media","sequenceNumber":"2","streamSid":"ms_5f2…","media":{"track":"inbound","chunk":"1","timestamp":"20","payload":"<base64 μ-law, 160 bytes = 20 ms>"}}
{"event":"dtmf","sequenceNumber":"3","streamSid":"ms_5f2…","dtmf":{"track":"inbound_track","digit":"5"}}
{"event":"mark","sequenceNumber":"4","streamSid":"ms_5f2…","mark":{"name":"greeting-done"}}
{"event":"stop","sequenceNumber":"5","streamSid":"ms_5f2…","stop":{"callSid":"1763600000.101"}}`;

const AUDIO_FROM_APP = `{"event":"media","media":{"payload":"<base64 μ-law 8 kHz, any length>"}}
{"event":"mark","mark":{"name":"greeting-done"}}   ← sent back to you when the audio before it has played
{"event":"clear"}                                   ← drop audio not played yet (caller interrupted)
close the WebSocket                                 ← end the conversation; the call goes to the next destination`;

export function ReferencePanel({ options }: { options: Options }) {
  const t = useT('captainconnect');
  const [open, setOpen] = useState('');
  const b = options.base_url;
  const groups = [...new Set(options.events.map((e) => e.group))];

  return (
    <div>
      <Panel title={t('ref.start_title')}>
        <ol className="cx-steps">
          <li>{t('ref.step1')}</li>
          <li>{t('ref.step2')}</li>
          <li>{t('ref.step3')}</li>
        </ol>
        <p>
          <ApiDocsLink moduleId="captainconnect">{t('ref.open_docs')}</ApiDocsLink>
        </p>
        <p className="cx-muted">{t('ref.docs_lede')}</p>
      </Panel>
      <Panel title={t('ref.system_title')}>
        <p>{t('ref.system_body')}</p>
        <p>
          <a href="/settings/api">{t('ref.system_link')}</a>
        </p>
      </Panel>
      <Panel title={t('ref.examples_title')}>
        <h4>{t('ref.ex_call')}</h4>
        <pre className="cx-code">{`curl -s -X POST ${b}/api/v1/connect/calls \\\n  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \\\n  -d '{"from":"1001","to":"07700900123"}'`}</pre>
        <h4>{t('ref.ex_events')}</h4>
        <pre className="cx-code">{`curl -s "${b}/api/v1/connect/events?after=$LAST_EVENT_ID" \\\n  -H "Authorization: Bearer $TOKEN"`}</pre>
        <h4>{t('ref.ex_stream')}</h4>
        <pre className="cx-code">{`curl -s -X POST ${b}/api/v1/connect/events/stream -H "Authorization: Bearer $TOKEN"\n# → {"url":"wss://…?ticket=…"}  then open that WebSocket within 60 seconds`}</pre>
        <h4>{t('ref.ex_verify')}</h4>
        <pre className="cx-code">{t('ref.verify_body')}</pre>
      </Panel>
      <Panel title={t('ref.audio_title')}>
        <p>{t('ref.audio_lede')}</p>
        <pre className="cx-code">{t('ref.audio_path')}</pre>
        <p>{t('ref.audio_ways')}</p>
        <h4>{t('ref.audio_to_app')}</h4>
        <pre className="cx-code">{AUDIO_TO_APP}</pre>
        <h4>{t('ref.audio_from_app')}</h4>
        <pre className="cx-code">{AUDIO_FROM_APP}</pre>
        <p className="cx-muted">{t('ref.audio_tips')}</p>
      </Panel>
      <Panel title={t('ref.events_title')}>
        <p className="cx-muted">{t('ref.events_lede')}</p>
        {groups.map((g) => (
          <div key={g}>
            <h4>{g}</h4>
            {options.events.filter((e) => e.group === g).map((e) => (
              <div key={e.type} className="cx-event">
                <button type="button" className="cx-disclose" aria-expanded={open === e.type} onClick={() => setOpen(open === e.type ? '' : e.type)}>
                  {open === e.type ? '▾' : '▸'} <code>{e.type}</code> <span className="cx-muted">{e.description}</span>
                </button>
                {open === e.type ? <pre className="cx-code">{JSON.stringify({ id: 'evt_01j…', type: e.type, version: 1, sequence: 1, occurred_at: '2026-11-20T10:00:00Z', data: e.example }, null, 2)}</pre> : null}
              </div>
            ))}
          </div>
        ))}
      </Panel>
    </div>
  );
}
