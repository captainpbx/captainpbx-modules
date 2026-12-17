import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, Confirm, Field, Fields, Modal, Pagination, Panel, Table, Toggle, useToast } from '@captaincore/ui';
import { CallDetails } from './CallDetails';

type Caller = { id: string; number: string; name: string; notes: string; remember: boolean; calls: number; last_call_at: string | null };
type History = { id: string; at: string; agent: string; topic: string; summary: string };
type List = { total: number; page: number; per_page: number; keep_days: number; rows: Caller[] };

const BASE = '/api/v1/captainai/tenant/callers';

const when = (at: string | null): string => (at ? new Date(`${at.slice(0, 19).replace(' ', 'T')}Z`).toLocaleString() : '—');

/** People who called an agent, and what agents may know about them. */
export function CallersPanel() {
  const t = useT('captainai');
  const toast = useToast();
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [list, setList] = useState<List | null>(null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState<(Caller & { history: History[] }) | null>(null);
  const [forgetting, setForgetting] = useState<Caller | null>(null);
  const [call, setCall] = useState('');
  const [busy, setBusy] = useState(false);
  const [stamp, setStamp] = useState(0);

  useEffect(() => {
    let current = true;
    const timer = setTimeout(() => {
      void api('GET', `${BASE}?${new URLSearchParams({ q, page: String(page) }).toString()}`).then((res) => {
        if (!current) return;
        if (res.ok) {
          setError('');
          setList(res.data as List);
        } else setError(formatApiError(res.data, t('callers.load_failed')));
      });
    }, 250);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [q, page, stamp]);

  async function show(c: Caller): Promise<void> {
    const res = await api('GET', `${BASE}/${c.id}`);
    if (res.ok) setOpen((res.data as { caller: Caller & { history: History[] } }).caller);
    else toast.error(formatApiError(res.data, t('callers.load_failed')));
  }

  async function save(): Promise<void> {
    if (!open) return;
    setBusy(true);
    const res = await api('PUT', `${BASE}/${open.id}`, { name: open.name, notes: open.notes, remember: open.remember });
    setBusy(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('callers.save_failed')));
      return;
    }
    toast.success(t('callers.saved'));
    setOpen(null);
    setStamp(stamp + 1);
  }

  async function forget(c: Caller): Promise<void> {
    setForgetting(null);
    const res = await api('DELETE', `${BASE}/${c.id}`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('callers.save_failed')));
      return;
    }
    toast.success(t('callers.forgotten'));
    setOpen(null);
    setStamp(stamp + 1);
  }

  async function keep(days: string): Promise<void> {
    const res = await api('PUT', `${BASE}/settings`, { keep_days: Number(days) });
    if (!res.ok) toast.error(formatApiError(res.data, t('callers.save_failed')));
    else toast.success(t('callers.saved'));
    setStamp(stamp + 1);
  }

  return (
    <Panel title={t('tab.callers')}>
      <p className="cai-hint">{t('callers.hint')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="cai-filters">
        <Fields>
          <Field name="callers_q" label={t('callers.search')} help={t('help.callers.search')}>
            <input
              value={q}
              maxLength={64}
              onChange={(e) => {
                setPage(1);
                setQ(e.target.value);
              }}
            />
          </Field>
          <Field name="callers_keep" label={t('callers.keep')} help={t('help.callers.keep_all')}>
            <select value={String(list?.keep_days ?? 90)} onChange={(e) => void keep(e.target.value)}>
              {['30', '90', '180', '365'].map((n) => (
                <option key={n} value={n}>
                  {t('callers.days', { n })}
                </option>
              ))}
            </select>
          </Field>
        </Fields>
      </div>
      <Table
        columns={[
          { key: 'name', header: <ColHelp label={t('callers.name')} help={t('help.callers.name')} /> },
          { key: 'number', header: <ColHelp label={t('callers.number')} help={t('help.callers.number')} /> },
          { key: 'calls', header: <ColHelp label={t('calls.count')} help={t('help.callers.calls')} /> },
          { key: 'last', header: <ColHelp label={t('callers.last')} help={t('help.callers.last')} /> },
          { key: 'remember', header: <ColHelp label={t('callers.remember')} help={t('help.callers.remember')} /> },
          { key: 'actions', header: '' },
        ]}
        rows={(list?.rows ?? []).map((c) => ({
          key: c.id,
          name: c.name || '—',
          number: c.number,
          calls: c.calls,
          last: when(c.last_call_at),
          remember: t(c.remember ? 'status.on' : 'status.off'),
          actions: (
            <div className="cai-row-actions cai-agent-actions">
              <Button variant="ghost" viewOk onClick={() => void show(c)}>
                {t('callers.open')}
              </Button>
              <Button variant="ghost" onClick={() => setForgetting(c)}>
                {t('callers.forget')}
              </Button>
            </div>
          ),
        }))}
        empty={list && list.rows.length === 0 ? t('callers.empty') : undefined}
      />
      {list && list.total > list.per_page ? (
        <Pagination page={list.page} perPage={list.per_page} total={list.total} pageCount={Math.ceil(list.total / list.per_page)} onPage={setPage} />
      ) : null}

      {open ? (
        <Modal
          title={open.name || open.number}
          size="lg"
          onClose={() => setOpen(null)}
          footer={
            <>
              <Button variant="danger" onClick={() => setForgetting(open)}>
                {t('callers.forget')}
              </Button>
              <Button variant="secondary" viewOk onClick={() => setOpen(null)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" busy={busy} onClick={() => void save()}>
                {t('callers.save')}
              </Button>
            </>
          }
        >
          <Fields>
            <Field name="caller_name" label={t('callers.name')} help={t('help.callers.name')}>
              <input value={open.name} maxLength={64} onChange={(e) => setOpen({ ...open, name: e.target.value })} />
            </Field>
            <Field name="caller_notes" label={t('callers.notes')} help={t('help.callers.notes')}>
              <textarea rows={3} value={open.notes} maxLength={1500} onChange={(e) => setOpen({ ...open, notes: e.target.value })} />
            </Field>
            <Field name="caller_remember" label={t('callers.remember')} help={t('help.callers.remember')}>
              <Toggle checked={open.remember} onChange={(remember) => setOpen({ ...open, remember })} />
            </Field>
          </Fields>
          <h3>{t('callers.history')}</h3>
          <Table
            columns={[
              { key: 'at', header: <ColHelp label={t('col.when')} help={t('help.calls.when')} /> },
              { key: 'agent', header: <ColHelp label={t('agent.name')} help={t('help.agent.name')} /> },
              { key: 'summary', header: <ColHelp label={t('label.summary')} help={t('help.calls.summary')} /> },
              { key: 'actions', header: '' },
            ]}
            rows={open.history.map((h) => ({
              key: h.id,
              at: when(h.at),
              agent: h.agent,
              summary: (
                <>
                  {h.topic ? <strong>{h.topic}</strong> : null}
                  <div className="cai-call-summary">{h.summary || '—'}</div>
                </>
              ),
              actions: (
                <Button variant="ghost" viewOk onClick={() => setCall(h.id)}>
                  {t('calls.open')}
                </Button>
              ),
            }))}
            empty={open.history.length === 0 ? t('calls.empty') : undefined}
          />
        </Modal>
      ) : null}
      {call ? <CallDetails id={call} onClose={() => setCall('')} /> : null}
      {forgetting ? (
        <Confirm
          danger
          title={t('callers.forget')}
          body={t('callers.forget_body', { name: forgetting.name || forgetting.number })}
          confirmLabel={t('callers.forget')}
          onCancel={() => setForgetting(null)}
          onConfirm={() => void forget(forgetting)}
        />
      ) : null}
    </Panel>
  );
}
