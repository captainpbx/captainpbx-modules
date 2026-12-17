import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, ColHelp, Field, Pagination, Table } from '@captaincore/ui';
import { CallDetails } from './CallDetails';
import { when } from './ReportParts';

type Group = {
  feature: string;
  source_module: string;
  vendor: string;
  model: string;
  unit: string;
  requests: number;
  quantity: number;
  cap_seconds: number;
  not_ok: number;
};

type Row = {
  id: string;
  occurred_at: string;
  feature: string;
  result: string;
  quantity: number;
  unit: string;
  estimated: boolean;
  vendor: string;
  model: string;
  vendor_request_id: string | null;
  source_module: string;
  source_type: string;
  source_id: string;
};

type Report = { groups: Group[]; rows: Row[]; total: number; page: number; per_page: number };

/** Every request of one section, closed until opened because it is only needed to check a bill. */
type Props = { feature: 'transcription' | 'voice_agent' };

const BASE = '/api/v1/captainai/tenant/usage';
const RESULTS = ['success', 'failed', 'unknown', 'capped'];

function monthStart(): string {
  return `${new Date().toISOString().slice(0, 8)}01`;
}

export function UsagePanel({ feature }: Props) {
  const t = useT('captainai');
  const [from, setFrom] = useState(monthStart);
  const [to, setTo] = useState('');
  const [result, setResult] = useState('');
  const [page, setPage] = useState(1);
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState('');
  const [shown, setShown] = useState(false);

  const query = new URLSearchParams();
  if (from) query.set('from', from);
  if (to) query.set('to', to);
  query.set('feature', feature);
  if (result) query.set('result', result);
  const qs = query.toString();

  useEffect(() => {
    if (!shown) return;
    let current = true;
    void api('GET', `${BASE}?${qs}&page=${page}`).then((res) => {
      if (!current) return;
      if (res.ok) {
        setError(null);
        setReport(res.data as Report);
      } else {
        setError(formatApiError(res.data, t('usage.load_failed')));
      }
    });
    return () => {
      current = false;
    };
  }, [qs, page, shown]);

  function change(set: (v: string) => void) {
    return (e: { target: { value: string } }) => {
      setPage(1);
      set(e.target.value);
    };
  }

  function amount(quantity: number, unit: string): string {
    if (unit === 'seconds') return t('usage.minutes', { n: (quantity / 60).toFixed(1) });
    if (unit === 'characters') return t('usage.characters', { n: quantity.toLocaleString() });
    return t('usage.tokens', { n: quantity.toLocaleString() });
  }

  function source(module: string): string {
    return module === '' ? t('usage.source_unknown') : t(`usage.source.${module}`);
  }

  // Only an agent call has something to open.
  const calls = feature === 'voice_agent';
  const body = (
    <>
      <p className="cai-hint">{t('usage.hint')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="cai-bar">
        <Field name="usage_from" label={t('usage.from')} help={t('help.usage.from')}>
          <input type="date" value={from} onChange={change(setFrom)} />
        </Field>
        <Field name="usage_to" label={t('usage.to')} help={t('help.usage.to')}>
          <input type="date" value={to} onChange={change(setTo)} />
        </Field>
        <Field name="usage_result" label={t('usage.result')} help={t('help.usage.result')}>
          <select value={result} onChange={change(setResult)}>
            <option value="">{t('usage.all')}</option>
            {RESULTS.map((r) => (
              <option key={r} value={r}>
                {t(`usage.result.${r}`)}
              </option>
            ))}
          </select>
        </Field>
        <Button viewOk onClick={() => window.location.assign(`${BASE}.csv?${qs}`)}>
          {t('usage.export')}
        </Button>
      </div>
      <h3>{t('usage.totals')}</h3>
      <Table
        columns={[
          { key: 'source', header: <ColHelp label={t('usage.source')} help={t('help.usage.source')} /> },
          { key: 'vendor', header: <ColHelp label={t('usage.vendor')} help={t('help.usage.vendor')} /> },
          { key: 'requests', header: <ColHelp label={t('usage.requests')} help={t('help.usage.requests')} /> },
          { key: 'amount', header: <ColHelp label={t('usage.amount')} help={t('help.usage.amount')} /> },
          { key: 'cap', header: <ColHelp label={t('usage.cap')} help={t('help.usage.cap')} /> },
        ]}
        rows={(report?.groups ?? []).map((g) => ({
          key: [g.feature, g.source_module, g.vendor, g.model, g.unit].join('|'),
          source: source(g.source_module),
          vendor: [g.vendor, g.model].filter(Boolean).join(' · ') || '—',
          requests: g.not_ok > 0 ? t('usage.requests_not_ok', { n: g.requests, bad: g.not_ok }) : g.requests,
          amount: amount(g.quantity, g.unit),
          cap: g.cap_seconds > 0 ? amount(g.cap_seconds, 'seconds') : '—',
        }))}
        empty={report && report.groups.length === 0 ? t('usage.empty') : undefined}
      />
      <h3>{t('usage.records')}</h3>
      <Table
        columns={[
          { key: 'when', header: <ColHelp label={t('col.when')} help={t('help.usage.when')} /> },
          { key: 'source', header: <ColHelp label={t('usage.source')} help={t('help.usage.source')} /> },
          { key: 'amount', header: <ColHelp label={t('usage.amount')} help={t('help.usage.amount')} /> },
          { key: 'request', header: <ColHelp label={t('usage.request_id')} help={t('help.usage.request_id')} /> },
          { key: 'result', header: <ColHelp label={t('usage.result')} help={t('help.usage.result')} /> },
          ...(calls ? [{ key: 'summary', header: <ColHelp label={t('label.summary')} help={t('help.usage.summary')} /> }] : []),
        ]}
        rows={(report?.rows ?? []).map((r) => ({
          key: r.id,
          when: when(r.occurred_at),
          source: (
            <>
              {source(r.source_module)}
              <div className="cai-usage-id">{r.source_id}</div>
            </>
          ),
          amount: (r.estimated ? '≈ ' : '') + amount(r.quantity, r.unit),
          request: <span className="cai-usage-id">{r.vendor_request_id ?? '—'}</span>,
          result: (
            <Badge tone={r.result === 'success' ? 'ok' : r.result === 'failed' ? 'muted' : 'warn'}>
              {t(`usage.result.${r.result}`)}
            </Badge>
          ),
          summary:
            r.source_type === 'agent_call' ? (
              <Button variant="ghost" viewOk onClick={() => setOpen(r.source_id)}>
                {t('calls.view_call')}
              </Button>
            ) : null,
        }))}
        empty={report && report.rows.length === 0 ? t('usage.empty') : undefined}
      />
      {report ? (
        <Pagination
          page={report.page}
          perPage={report.per_page}
          total={report.total}
          pageCount={Math.ceil(report.total / report.per_page)}
          onPage={setPage}
        />
      ) : null}
      {open ? <CallDetails id={open} onClose={() => setOpen('')} /> : null}
    </>
  );
  return (
    <details className="cai-call__more" onToggle={(e) => setShown(e.currentTarget.open)}>
      <summary>
        <strong>{t('usage.details')}</strong>
        <span>{t('usage.details_hint')}</span>
      </summary>
      {shown ? body : null}
    </details>
  );
}
