import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Confirm, Field, Fields, Modal, Spinner } from '@captaincore/ui';
import { call, fmtLocal, resultLabel, type Reminder } from './remindTypes';

/** One chip that says where a reminder stands. */
export function StatusChip({ r }: { r: Reminder }) {
  const t = useT('captainremind');
  if (r.outcome) {
    return <span className={`rm-chip ${r.outcome_success ? 'rm-chip--ok' : 'rm-chip--warn'}`}>{r.outcome_label || r.outcome}</span>;
  }
  if (r.attention) {
    return <span className="rm-chip rm-chip--bad">{t(`attention.${r.attention}`)}</span>;
  }
  if (r.response) {
    const known = ['no_response', 'message_left', 'unreachable', 'wrong_person', 'opted_out'].includes(r.response);
    const tone = r.response_positive ? 'rm-chip--ok' : r.response === 'unreachable' ? 'rm-chip--warn' : 'rm-chip--accent';
    return <span className={`rm-chip ${tone}`}>{known ? resultLabel(t, r.response) : r.response_label}</span>;
  }
  return <span className={`rm-chip ${r.status === 'outcome_needed' ? 'rm-chip--warn' : ''}`}>{t(`status.${r.status}`)}</span>;
}

export function TypeLabel({ r }: { r: Reminder }) {
  return (
    <span className="rm-inline">
      <span className="rm-dot" aria-hidden="true" />
      {r.type_name}
    </span>
  );
}

/** Buttons for the final outcome; one click records it. */
export function OutcomeButtons({ r, onDone, disabled }: { r: Reminder; onDone: (r: Reminder) => void; disabled?: boolean }) {
  const t = useT('captainremind');
  const [busy, setBusy] = useState('');
  async function pick(key: string): Promise<void> {
    setBusy(key);
    try {
      const res = await call<{ reminder: Reminder }>('POST', `/api/v1/captainremind/reminders/${r.id}/outcome`, { outcome: key });
      onDone(res.reminder);
    } finally {
      setBusy('');
    }
  }
  return (
    <div className="rm-outcome-pick" role="group" aria-label={t('field.outcome')}>
      {r.outcomes.map((o) => (
        <Button key={o.key} type="button" variant={r.outcome === o.key ? 'primary' : 'pill'} busy={busy === o.key} disabled={disabled} onClick={() => void pick(o.key)}>
          {o.label}
        </Button>
      ))}
    </div>
  );
}

type Props = {
  id: string;
  timezone: string;
  canWrite: boolean;
  canWork: boolean;
  onClose: () => void;
  onEdit: (r: Reminder) => void;
  onChanged: () => void;
};

export function ReminderDetail({ id, timezone, canWrite, canWork, onClose, onEdit, onChanged }: Props) {
  const t = useT('captainremind');
  const [r, setR] = useState<Reminder | null>(null);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');
  const [confirm, setConfirm] = useState(false);

  useEffect(() => {
    let live = true;
    call<{ reminder: Reminder }>('GET', `/api/v1/captainremind/reminders/${id}`)
      .then((res) => live && setR(res.reminder))
      .catch((e: Error) => live && setError(e.message));
    return () => {
      live = false;
    };
  }, [id]);

  async function act(name: string, method: string, url: string, body?: Record<string, unknown>): Promise<void> {
    setBusy(name);
    setError('');
    try {
      const res = await call<{ reminder?: Reminder }>(method, url, body);
      if (res.reminder) {
        setR(res.reminder);
      }
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  const footer = r ? (
    <>
      <Button type="button" variant="danger" disabled={!canWrite} onClick={() => setConfirm(true)}>
        {t('action.delete')}
      </Button>
      <Button
        type="button"
        variant="secondary"
        disabled={!canWrite}
        busy={busy === 'pause'}
        onClick={() => void act('pause', 'POST', `/api/v1/captainremind/reminders/${r.id}/pause`, { paused: !r.paused })}
      >
        {r.paused ? t('action.resume') : t('action.pause')}
      </Button>
      <Button type="button" variant="secondary" disabled={!canWrite} onClick={() => onEdit(r)}>
        {t('action.edit')}
      </Button>
      <Button type="button" onClick={onClose}>
        {t('action.close')}
      </Button>
    </>
  ) : null;

  return (
    <Modal title={r ? r.contact_name : t('detail.loading')} eyebrow={r?.type_name} size="lg" onClose={onClose} footer={footer}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!r ? (
        <Spinner block />
      ) : (
        <>
          <dl className="rm-detail-grid">
            <div>
              <dt>{t('field.status')}</dt>
              <dd>
                <StatusChip r={r} />
              </dd>
            </div>
            <div>
              <dt>{t('field.due_at')}</dt>
              <dd>{fmtLocal(r.due_at, r.timezone || timezone)}</dd>
            </div>
            <div>
              <dt>{t('field.phones')}</dt>
              <dd>{r.phones.join(', ')}</dd>
            </div>
            <div>
              <dt>{t('field.next_call')}</dt>
              <dd>{r.next_call_at ? fmtLocal(r.next_call_at, timezone) : '—'}</dd>
            </div>
            {Object.entries(r.variables).map(([k, v]) =>
              v ? (
                <div key={k}>
                  <dt>{k.replace(/_/g, ' ')}</dt>
                  <dd>{String(v)}</dd>
                </div>
              ) : null,
            )}
            <div>
              <dt>{t('field.external_id')}</dt>
              <dd>
                {r.source} · {r.external_id}
              </dd>
            </div>
          </dl>

          {r.attention ? (
            <Alert tone="warning">
              <strong>{t(`attention.${r.attention}`)}</strong> {t(`attention_help.${r.attention}`)}
            </Alert>
          ) : null}

          <h4 className="rm-section-title">{t('detail.outcome')}</h4>
          <p className="rm-muted">{t('help.outcome')}</p>
          <OutcomeButtons r={r} disabled={!canWork} onDone={(x) => { setR({ ...x, timeline: r.timeline }); onChanged(); }} />

          <h4 className="rm-section-title">{t('detail.follow_up')}</h4>
          <Fields>
            <Field name="note" label={t('field.note')} help={t('help.note')}>
              <input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
            </Field>
          </Fields>
          <div className="rm-inline">
            <Button
              type="button"
              disabled={!canWork || !r.attention}
              busy={busy === 'handled'}
              onClick={() => void act('handled', 'POST', `/api/v1/captainremind/reminders/${r.id}/handled`, { note }).then(() => setNote(''))}
            >
              {t('action.mark_handled')}
            </Button>
            <Button
              type="button"
              variant="secondary"
              disabled={!canWork || note.trim() === ''}
              busy={busy === 'note'}
              onClick={() => void act('note', 'POST', `/api/v1/captainremind/reminders/${r.id}/note`, { note }).then(() => setNote(''))}
            >
              {t('action.add_note')}
            </Button>
          </div>
          {r.notes ? <p className="rm-notes">{r.notes}</p> : null}

          <h4 className="rm-section-title">{t('detail.timeline')}</h4>
          <ol className="rm-timeline">
            {(r.timeline ?? []).map((e, i) => (
              <li key={i}>
                <div className="rm-timeline__when">{fmtLocal(e.at, timezone)}</div>
                <div>
                  {e.kind === 'call' || e.kind === 'escalation_call'
                    ? t(`timeline.${e.kind}`, {
                        number: e.number ?? '',
                        result: e.result ? resultLabel(t, e.result) : t(`attempt_state.${e.state ?? 'queued'}`),
                        keys: e.keys || '—',
                        seconds: e.seconds ?? 0,
                      })
                    : t(`timeline.${e.kind}`, { text: e.kind === 'response' ? resultLabel(t, e.text ?? '') : e.kind === 'skipped' ? t(`skip.${e.text || 'stopped'}`) : e.text ?? '', by: e.by ?? '' })}
                </div>
              </li>
            ))}
          </ol>
        </>
      )}
      {confirm && r ? (
        <Confirm
          title={t('confirm.delete_reminder.title')}
          body={t('confirm.delete_reminder.body', { name: r.contact_name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirm(false)}
          onConfirm={() => {
            setConfirm(false);
            void act('delete', 'DELETE', `/api/v1/captainremind/reminders/${r.id}`).then(onClose);
          }}
        />
      ) : null}
    </Modal>
  );
}
