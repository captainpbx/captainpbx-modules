import { useEffect, useState } from 'react';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, EmptyState, Field, Fields, Modal, Table } from '@captaincore/ui';
import { call, duration, OPEN, when, type Action, type IncidentDetail, type IncidentRow, type Options, type TimelineEntry } from './codeTypes';

export function CodeChip({ code }: { code: IncidentRow['code'] }) {
  return (
    <span className={`cc-codechip cc-code-${code.color ?? 'gray'}`}>
      <span className="cc-dot" aria-hidden="true" />
      {code.name ?? '?'}
    </span>
  );
}

export function StatusBadge({ status }: { status: string }) {
  const t = useT('captaincode');
  const tone = status === 'active' ? 'bad' : status === 'acknowledged' ? 'warn' : status === 'resolved' ? 'ok' : 'muted';
  return <Badge tone={tone}>{t(`status.${status}`)}</Badge>;
}

function ActionLine({ a, onRetry, canRetry }: { a: Action; onRetry: () => void; canRetry: boolean }) {
  const t = useT('captaincode');
  const bad = a.status === 'failed' || a.status === 'unanswered';
  return (
    <li className={`cc-action is-${a.status}`}>
      <span className="cc-action__icon" aria-hidden="true">
        {a.status === 'responded' || a.status === 'answered' || a.status === 'ended' ? '✓' : bad ? '✕' : '…'}
      </span>
      <span>
        <strong>{a.target.name ?? a.ref}</strong> <span className="cc-muted">{t(`action_kind.${a.kind}`)}</span>
        <br />
        <span>
          {t(`action_status.${a.status}`)}
          {a.answered_by ? ` · ${t('incident.answered_by', { who: a.answered_by })}` : ''}
          {a.attempts > 0 ? ` · ${t('incident.attempts', { n: a.attempts })}` : ''}
          {a.error && bad ? ` · ${a.error}` : ''}
        </span>
      </span>
      {bad && canRetry ? (
        <Button type="button" variant="secondary" onClick={onRetry}>
          {t('action.retry')}
        </Button>
      ) : null}
    </li>
  );
}

/** Plain-language timeline line (mirrors the server's PDF wording). */
export function describe(e: TimelineEntry, t: (k: string, v?: Record<string, string | number>) => string): string {
  const d = e.data as Record<string, string | number | boolean>;
  const target = String(d.target ?? d.ref ?? '');
  switch (e.type) {
    case 'activated':
      return t(`tl.activated_${String(d.method ?? 'phone')}`) + (d.late ? ` (${t('tl.late')})` : '');
    case 'location_received':
      return d.known ? t('tl.location', { number: String(d.number), name: String(d.name ?? '') }) : t('tl.location_unknown', { number: String(d.number) });
    case 'repeat_activation':
      return t('tl.repeat_activation', { ext: String(d.extension || '?') });
    case 'call_attempt':
      return t('tl.call_attempt', { target, result: String(d.result ?? ''), n: Number(d.try ?? 1) });
    case 'call_answered':
      return t('tl.call_answered', { target, by: String(d.by || '?') });
    case 'response':
      return t('tl.response', { who: String(d.who || '?'), kind: t(`response.${String(d.kind)}`), channel: t(`channel.${String(d.channel)}`) }) + (d.late ? ` (${t('tl.after_close')})` : '');
    case 'announcement_played':
      return t('tl.announcement_played', { n: Number(d.count ?? 1) });
    case 'note':
      return t('tl.note', { text: String(d.text ?? '') });
    case 'location_changed':
      return t('tl.location_changed', { to: String(d.to ?? ''), name: String(d.name ?? '') });
    case 'all_clear':
    case 'false_alarm':
      return t(`tl.${e.type}`) + (d.notes ? `: ${String(d.notes)}` : '');
    default:
      return t(`tl.${e.type}`, { target });
  }
}

/** One incident: what happened, who was alerted, who answered, and the actions staff can take. */
export function IncidentPanel({ detail, options, onChanged, compact }: { detail: IncidentDetail; options: Options; onChanged: (d: IncidentDetail) => void; compact?: boolean }) {
  const t = useT('captaincode');
  const i = detail.incident;
  const open = OPEN.includes(i.status);
  const can = options.can.respond && open;
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [closing, setClosing] = useState<'' | 'resolve' | 'false-alarm'>('');
  const [notes, setNotes] = useState('');
  const [note, setNote] = useState('');
  const [loc, setLoc] = useState('');
  const [showTimeline, setShowTimeline] = useState(!compact);

  async function act(key: string, method: string, url: string, body?: Record<string, unknown>): Promise<void> {
    setBusy(key);
    setError('');
    try {
      onChanged(await call<IncidentDetail>(method, url, body));
      return;
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  const base = `/api/v1/captaincode/incidents/${i.id}`;
  const responding = detail.responses.filter((r) => r.kind === 'responding' && !r.late);
  const cannot = detail.responses.filter((r) => r.kind === 'cannot' && !r.late);

  return (
    <div className={`cc-incident${open ? ' is-open' : ''} cc-border-${i.code.color ?? 'gray'}`}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="cc-incident__head">
        <div>
          <CodeChip code={i.code} /> <StatusBadge status={i.status} /> {i.is_test ? <Badge>{t('incident.test')}</Badge> : null}
          <div className="cc-incident__where">{i.location_name || t('incident.no_location')}{i.department ? ` · ${i.department}` : ''}</div>
          <div className="cc-muted">
            {i.number} · {when(i.activated_at)} · {t('incident.called_by', { who: i.trigger_user || (i.trigger_extension ? `${t('incident.ext')} ${i.trigger_extension}` : t(`method.${i.trigger_method}`)) })}
            {i.repeat_activations > 0 ? ` · ${t('incident.repeats', { n: i.repeat_activations })}` : ''}
          </div>
        </div>
        <div className="cc-incident__time" aria-label={t('incident.elapsed')}>
          {duration(i.duration_seconds)}
        </div>
      </div>
      <div className="cc-responses">
        <span>
          <strong>{responding.length}</strong> {t('incident.responding')}
        </span>
        <span>
          <strong>{cannot.length}</strong> {t('incident.cannot')}
        </span>
        {responding.length ? <span className="cc-muted">{responding.map((r) => `${r.who} (${t(`channel.${r.channel}`)})`).join(', ')}</span> : null}
      </div>
      <ul className="cc-actions">
        {detail.actions.map((a) => (
          <ActionLine key={a.id} a={a} canRetry={can} onRetry={() => void act(`retry${a.id}`, 'POST', `${base}/actions/${a.id}/retry`)} />
        ))}
      </ul>
      {can ? (
        <div className="cc-inline cc-gap">
          <Button variant="primary" type="button" busy={busy === 'resp'} onClick={() => void act('resp', 'POST', `${base}/responses`, { kind: 'responding' })}>
            {t('action.responding')}
          </Button>
          <Button type="button" variant="secondary" busy={busy === 'ack'} onClick={() => void act('ack', 'POST', `${base}/acknowledge`)}>
            {t('action.acknowledge')}
          </Button>
          <Button type="button" variant="secondary" busy={busy === 'repeat'} onClick={() => void act('repeat', 'POST', `${base}/repeat`)}>
            {t('action.repeat')}
          </Button>
          <Button type="button" variant="danger" onClick={() => setClosing('resolve')}>
            {t('action.all_clear')}
          </Button>
          <Button type="button" variant="ghost" onClick={() => setClosing('false-alarm')}>
            {t('action.false_alarm')}
          </Button>
        </div>
      ) : null}
      {can ? (
        <div className="cc-quick">
          <div>
          <input value={note} maxLength={2000} placeholder={t('placeholder.note')} aria-label={t('field.note')} onChange={(e) => setNote(e.target.value)} />
          <Button type="button" variant="secondary" disabled={note.trim() === ''} busy={busy === 'note'} onClick={() => void act('note', 'POST', `${base}/notes`, { note }).then(() => setNote(''))}>
            {t('action.add_note')}
          </Button>
          </div>
          <div>
          <input value={loc} inputMode="numeric" maxLength={8} placeholder={t('placeholder.location')} aria-label={t('field.location')} onChange={(e) => setLoc(e.target.value.replace(/\D/g, ''))} />
          <Button type="button" variant="secondary" disabled={loc === ''} busy={busy === 'loc'} onClick={() => void act('loc', 'POST', `${base}/location`, { location: loc }).then(() => setLoc(''))}>
            {t('action.set_location')}
          </Button>
          </div>
        </div>
      ) : null}
      {i.resolution_notes ? <p>{t('incident.notes')}: {i.resolution_notes}</p> : null}
      <button type="button" className="cc-link" onClick={() => setShowTimeline((v) => !v)}>
        {showTimeline ? t('incident.hide_timeline') : t('incident.show_timeline', { n: detail.timeline.length })}
      </button>
      {showTimeline ? (
        <ol className="cc-timeline">
          {detail.timeline.map((e, n) => (
            <li key={n}>
              <time>{when(e.at)}</time> <span>{describe(e, t)}</span> {e.actor || e.extension ? <span className="cc-muted">· {[e.actor, e.extension].filter(Boolean).join(' ')}</span> : null}
            </li>
          ))}
        </ol>
      ) : null}
      {closing ? (
        <Modal
          title={closing === 'resolve' ? t('confirm.all_clear.title') : t('confirm.false_alarm.title')}
          hint={closing === 'resolve' ? t('confirm.all_clear.body') : t('confirm.false_alarm.body')}
          size="md"
          onClose={() => setClosing('')}
          footer={
            <>
              <Button type="button" variant="secondary" onClick={() => setClosing('')}>
                {t('action.cancel')}
              </Button>
              <Button
                type="button"
                variant={closing === 'resolve' ? 'danger' : 'primary'}
                busy={busy === 'close'}
                onClick={() => void act('close', 'POST', `${base}/${closing}`, { notes }).then(() => setClosing(''))}
              >
                {closing === 'resolve' ? t('action.all_clear') : t('action.false_alarm')}
              </Button>
            </>
          }
        >
          <Fields>
            <Field name="notes" label={t('field.resolution_notes')} help={t('help.resolution_notes')}>
              <textarea className="cc-textarea" value={notes} maxLength={4000} onChange={(e) => setNotes(e.target.value)} />
            </Field>
          </Fields>
        </Modal>
      ) : null}
    </div>
  );
}

/** Live board: every open incident, refreshed every 5 seconds from stored records. */
export function ActiveIncidents({ options }: { options: Options }) {
  const t = useT('captaincode');
  const [items, setItems] = useState<IncidentDetail[] | null>(null);
  const [error, setError] = useState('');

  async function load(): Promise<void> {
    try {
      const res = await call<{ incidents: IncidentDetail[] }>('GET', '/api/v1/captaincode/incidents/active');
      setItems(res.incidents);
      setError('');
    } catch (e) {
      setError((e as Error).message);
    }
  }

  useEffect(() => {
    void load();
    const h = window.setInterval(() => void load(), 5000);
    return () => window.clearInterval(h);
  }, []);

  if (items === null) {
    return error ? <Alert tone="danger">{error}</Alert> : <p className="cc-muted">{t('loading')}</p>;
  }
  return (
    <div>
      {error ? <Alert tone="warning">{t('active.stale', { error })}</Alert> : null}
      {items.length === 0 ? (
        <EmptyState title={t('active.none_title')}>{t('active.none_body')}</EmptyState>
      ) : (
        <div className="cc-board">
          {items.map((d) => (
            <IncidentPanel key={d.incident.id} detail={d} options={options} compact onChanged={(next) => setItems((list) => (list ?? []).map((x) => (x.incident.id === next.incident.id ? next : x)).filter((x) => OPEN.includes(x.incident.status)))} />
          ))}
        </div>
      )}
    </div>
  );
}

/** Incident detail in a dialog, with its own report downloads. */
export function IncidentDialog({ id, options, onClose }: { id: string; options: Options; onClose: () => void }) {
  const t = useT('captaincode');
  const [detail, setDetail] = useState<IncidentDetail | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    call<IncidentDetail>('GET', `/api/v1/captaincode/incidents/${id}`).then(setDetail, (e: Error) => setError(e.message));
  }, [id]);

  async function download(format: 'pdf' | 'csv'): Promise<void> {
    const res = await axFetch(`/api/v1/captaincode/incidents/${id}/export?format=${format}`);
    if (!res.ok) {
      setError(t('error.export'));
      return;
    }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `incident-${detail?.incident.number ?? id}.${format}`;
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <Modal
      title={detail ? t('incident.title', { number: detail.incident.number }) : t('loading')}
      size="xl"
      onClose={onClose}
      footer={
        <>
          <Button type="button" variant="secondary" viewOk onClick={() => window.print()}>
            {t('action.print')}
          </Button>
          <Button type="button" variant="secondary" viewOk disabled={!detail} onClick={() => void download('csv')}>
            {t('action.export_csv')}
          </Button>
          <Button type="button" variant="secondary" viewOk disabled={!detail} onClick={() => void download('pdf')}>
            {t('action.export_pdf')}
          </Button>
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('action.close')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {detail ? (
        <div className="cc-print">
          <IncidentPanel detail={detail} options={options} onChanged={setDetail} />
          {detail.responses.length ? (
            <>
              <h4 className="cc-section-title">{t('incident.responses')}</h4>
              <Table
                columns={[
                  { key: 'at', header: t('col.time') },
                  { key: 'who', header: t('col.who') },
                  { key: 'kind', header: t('col.answer') },
                  { key: 'channel', header: t('col.channel') },
                ]}
                rows={detail.responses.map((r) => ({
                  key: r.id,
                  at: when(r.at),
                  who: r.who,
                  kind: t(`response.${r.kind}`) + (r.late ? ` (${t('tl.after_close')})` : ''),
                  channel: t(`channel.${r.channel}`),
                }))}
              />
            </>
          ) : null}
        </div>
      ) : null}
    </Modal>
  );
}
