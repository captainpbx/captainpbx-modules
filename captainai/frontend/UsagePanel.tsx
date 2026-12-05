import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, ColHelp, Field, Fields, Pagination, Panel, Table } from '@captaincore/ui';

type Group = {
  feature: string;
  source_module: string;
  vendor: string;
  model: string;
  unit: string;
  currency: string;
  requests: number;
  quantity: number;
  cap_seconds: number;
  cost_micros: number | null;
  unpriced: number;
  not_ok: number;
};

type Row = {
  id: string;
  tenant_id?: string;
  occurred_at: string;
  feature: string;
  result: string;
  quantity: number;
  unit: string;
  estimated: boolean;
  vendor: string;
  model: string;
  vendor_request_id: string | null;
  cost_micros: number | null;
  currency: string;
  source_module: string;
  source_type: string;
  source_id: string;
};

type Report = { groups: Group[]; rows: Row[]; total: number; page: number; per_page: number };

type Props = {
  scope: 'tenant' | 'platform';
  /** The kinds of work this page shows. */
  features: string[];
  tenants?: Array<{ tenant_id: string; tenant_name: string }>;
};

const RESULTS = ['success', 'failed', 'unknown', 'capped'];

function monthStart(): string {
  return `${new Date().toISOString().slice(0, 8)}01`;
}

export function UsagePanel({ scope, features, tenants = [] }: Props) {
  const t = useT('captainai');
  const [from, setFrom] = useState(monthStart);
  const [to, setTo] = useState('');
  const [feature, setFeature] = useState('');
  const [result, setResult] = useState('');
  const [tenantId, setTenantId] = useState('');
  const [page, setPage] = useState(1);
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);

  const query = new URLSearchParams();
  if (from) query.set('from', from);
  if (to) query.set('to', to);
  query.set('feature', feature || features.join(','));
  if (result) query.set('result', result);
  if (scope === 'platform' && tenantId) query.set('tenant_id', tenantId);
  const qs = query.toString();
  const base = `/api/v1/captainai/${scope}/usage`;

  useEffect(() => {
    let current = true;
    void api('GET', `${base}?${qs}&page=${page}`).then((res) => {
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
  }, [base, qs, page]);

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

  function cost(micros: number | null, currency: string): string {
    return micros === null ? t('usage.no_price') : `${(micros / 1000000).toFixed(4)} ${currency}`;
  }

  function source(module: string): string {
    return module === '' ? t('usage.source_unknown') : t(`usage.source.${module}`);
  }

  function tenantName(id?: string): string {
    return tenants.find((x) => x.tenant_id === id)?.tenant_name ?? id ?? '';
  }

  const platform = scope === 'platform';

  return (
    <Panel title={t('usage.title')}>
      <p className="cai-hint">{t('usage.hint')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Fields>
        <Field name="usage_from" label={t('usage.from')} help={t('help.usage.from')}>
          <input type="date" value={from} onChange={change(setFrom)} />
        </Field>
        <Field name="usage_to" label={t('usage.to')} help={t('help.usage.to')}>
          <input type="date" value={to} onChange={change(setTo)} />
        </Field>
        {features.length > 1 ? (
          <Field name="usage_feature" label={t('usage.feature')} help={t('help.usage.feature')}>
            <select value={feature} onChange={change(setFeature)}>
              <option value="">{t('usage.all')}</option>
              {features.map((f) => (
                <option key={f} value={f}>
                  {t(`usage.feature.${f}`)}
                </option>
              ))}
            </select>
          </Field>
        ) : null}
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
        {platform ? (
          <Field name="usage_tenant" label={t('col.tenant')} help={t('help.usage.tenant')}>
            <select value={tenantId} onChange={change(setTenantId)}>
              <option value="">{t('usage.all')}</option>
              {tenants.map((x) => (
                <option key={x.tenant_id} value={x.tenant_id}>
                  {x.tenant_name}
                </option>
              ))}
            </select>
          </Field>
        ) : null}
      </Fields>
      <div className="cai-list-tools">
        <Button viewOk onClick={() => window.location.assign(`${base}.csv?${qs}`)}>
          {t('usage.export')}
        </Button>
      </div>
      <h3>{t('usage.totals')}</h3>
      <Table
        columns={[
          { key: 'feature', header: <ColHelp label={t('usage.feature')} help={t('help.usage.feature')} /> },
          { key: 'source', header: <ColHelp label={t('usage.source')} help={t('help.usage.source')} /> },
          { key: 'vendor', header: <ColHelp label={t('usage.vendor')} help={t('help.usage.vendor')} /> },
          { key: 'requests', header: <ColHelp label={t('usage.requests')} help={t('help.usage.requests')} /> },
          { key: 'amount', header: <ColHelp label={t('usage.amount')} help={t('help.usage.amount')} /> },
          { key: 'cap', header: <ColHelp label={t('usage.cap')} help={t('help.usage.cap')} /> },
          { key: 'cost', header: <ColHelp label={t('usage.cost')} help={t('help.usage.cost')} /> },
        ]}
        rows={(report?.groups ?? []).map((g) => ({
          key: [g.feature, g.source_module, g.vendor, g.model, g.unit, g.currency].join('|'),
          feature: t(`usage.feature.${g.feature}`),
          source: source(g.source_module),
          vendor: [g.vendor, g.model].filter(Boolean).join(' · ') || '—',
          requests: g.not_ok > 0 ? t('usage.requests_not_ok', { n: g.requests, bad: g.not_ok }) : g.requests,
          amount: amount(g.quantity, g.unit),
          cap: g.cap_seconds > 0 ? amount(g.cap_seconds, 'seconds') : '—',
          cost:
            g.cost_micros !== null && g.unpriced > 0
              ? t('usage.cost_partial', { cost: cost(g.cost_micros, g.currency), n: g.unpriced })
              : cost(g.cost_micros, g.currency),
        }))}
        empty={report && report.groups.length === 0 ? t('usage.empty') : undefined}
      />
      <h3>{t('usage.records')}</h3>
      <Table
        columns={[
          { key: 'when', header: <ColHelp label={t('col.when')} help={t('help.usage.when')} /> },
          ...(platform ? [{ key: 'tenant', header: <ColHelp label={t('col.tenant')} help={t('help.usage.tenant')} /> }] : []),
          { key: 'feature', header: <ColHelp label={t('usage.feature')} help={t('help.usage.feature')} /> },
          { key: 'source', header: <ColHelp label={t('usage.source')} help={t('help.usage.source')} /> },
          { key: 'amount', header: <ColHelp label={t('usage.amount')} help={t('help.usage.amount')} /> },
          { key: 'cost', header: <ColHelp label={t('usage.cost')} help={t('help.usage.cost')} /> },
          { key: 'request', header: <ColHelp label={t('usage.request_id')} help={t('help.usage.request_id')} /> },
          { key: 'result', header: <ColHelp label={t('usage.result')} help={t('help.usage.result')} /> },
        ]}
        rows={(report?.rows ?? []).map((r) => ({
          key: r.id,
          when: new Date(`${r.occurred_at.slice(0, 19).replace(' ', 'T')}Z`).toLocaleString(),
          tenant: tenantName(r.tenant_id),
          feature: t(`usage.feature.${r.feature}`),
          source: (
            <>
              {source(r.source_module)}
              <div className="cai-usage-id">{r.source_id}</div>
            </>
          ),
          amount: (r.estimated ? '≈ ' : '') + amount(r.quantity, r.unit),
          cost: cost(r.cost_micros, r.currency),
          request: <span className="cai-usage-id">{r.vendor_request_id ?? '—'}</span>,
          result: (
            <Badge tone={r.result === 'success' ? 'ok' : r.result === 'failed' ? 'muted' : 'warn'}>
              {t(`usage.result.${r.result}`)}
            </Badge>
          ),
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
    </Panel>
  );
}
