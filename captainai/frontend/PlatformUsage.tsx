import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, ColHelp, Field, Fields, Modal, Panel, Spinner, Table, Toggle, useToast, useViewOnly } from '@captaincore/ui';
import { Meter, minutes } from './ReportParts';

type Kind = 'transcription' | 'voice_agent';
type Limits = Record<Kind, number>;

type Row = {
  tenant_id: string;
  tenant_name: string;
  active: boolean;
  entitled: boolean;
  limits: Limits;
  hard_cap: boolean;
  notes: string;
  max_agent_calls: number;
  used: Limits & { speech: number };
};

type Usage = { month: string; months: string[]; limits: Limits; total: Limits & { speech: number }; rows: Row[] };

type Form = { row: Row | null; entitled: boolean; transcription: string; voice_agent: string; hard_cap: boolean; calls: string };

const BASE = '/api/v1/captainai/platform';
const KINDS: Kind[] = ['transcription', 'voice_agent'];
/** Where an organization sees its own details. */
const REPORTS: Record<Kind, string> = { transcription: '/captain-ai-tenant', voice_agent: '/captain-ai-agents?tab=report' };

const monthName = (m: string): string => new Date(Date.UTC(Number(m.slice(0, 4)), Number(m.slice(4)) - 1, 15)).toLocaleDateString(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' });

/** Minutes used, next to the limit. Limits only count for the current month, so older months show the minutes alone. */
function Used({ seconds, limit, current }: { seconds: number; limit: number; current: boolean }) {
  const t = useT('captainai');
  return (
    <div className="cai-used">
      <span>
        <strong>{minutes(seconds)}</strong> {current ? (limit > 0 ? t('limits.of', { n: limit.toLocaleString() }) : t('limits.no_limit')) : t('report.min')}
      </span>
      {current && limit > 0 ? <Meter used={seconds} limit={limit * 60} label={t('allow.limit')} /> : null}
    </div>
  );
}

/** What each organization used and may use. Single calls are not shown here; the links open the organization's own report. */
export function PlatformUsage() {
  const t = useT('captainai');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [month, setMonth] = useState('');
  const [usage, setUsage] = useState<Usage | null>(null);
  const [error, setError] = useState('');
  const [stamp, setStamp] = useState(0);
  const [form, setForm] = useState<Form | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let current = true;
    void api('GET', `${BASE}/usage?month=${month}`).then((res) => {
      if (!current) return;
      setError(res.ok ? '' : formatApiError(res.data, t('usage.load_failed')));
      if (res.ok) setUsage(res.data as Usage);
    });
    return () => {
      current = false;
    };
  }, [month, stamp]);

  if (!usage) return error ? <Alert tone="danger">{error}</Alert> : <Spinner block />;

  const current = usage.month === usage.months[0];
  const whole = (n: string): boolean => /^\d{1,9}$/.test(n.trim());
  const valid = form !== null && whole(form.transcription) && whole(form.voice_agent) && (form.row === null || whole(form.calls));

  async function save(): Promise<void> {
    if (!form) return;
    setBusy(true);
    const limits = { transcription_minutes: Number(form.transcription), voice_agent_minutes: Number(form.voice_agent) };
    const res = form.row
      ? await api('PUT', `${BASE}/entitlements/${form.row.tenant_id}`, { ...limits, entitled: form.entitled, hard_cap: form.hard_cap, max_agent_calls: Number(form.calls) })
      : await api('PUT', `${BASE}/limits`, limits);
    setBusy(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('limits.save_failed')));
      return;
    }
    toast.success(t('limits.saved'));
    setForm(null);
    setStamp(stamp + 1);
  }

  /** Switches to the organization, as the picker in the header does, then opens its page. */
  async function open(row: Row, kind: Kind): Promise<void> {
    setBusy(true);
    const res = await api('POST', '/api/v1/tenants/select', { tenant_id: row.tenant_id });
    if (res.ok) {
      window.location.assign(REPORTS[kind]);
      return;
    }
    setBusy(false);
    toast.error(formatApiError(res.data, t('limits.open_failed')));
  }

  const edit = (row: Row | null): void => {
    const limits = row?.limits ?? usage.limits;
    setForm({ row, entitled: row?.entitled ?? true, transcription: String(limits.transcription), voice_agent: String(limits.voice_agent), hard_cap: row?.hard_cap ?? true, calls: String(row?.max_agent_calls ?? 0) });
  };

  return (
    <div className="cai-report">
      <div className="cai-bar">
        <Field name="usage_month" label={t('limits.month')} help={t('help.limits.month')}>
          <select value={usage.month} onChange={(e) => setMonth(e.target.value)}>
            {usage.months.map((m) => (
              <option key={m} value={m}>
                {monthName(m)}
              </option>
            ))}
          </select>
        </Field>
        <Button viewOk onClick={() => window.location.assign(`${BASE}/usage.csv?month=${usage.month}`)}>
          {t('usage.export')}
        </Button>
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <div className="cai-tiles">
        {KINDS.map((k) => (
          <div key={k} className="cai-tile">
            <ColHelp label={t(`limits.${k}`)} help={t(`help.limits.${k}`)} />
            <p className="cai-tile__value">
              {minutes(usage.total[k])}
              <span> {t('report.min')}</span>
            </p>
            {current && usage.limits[k] > 0 ? <Meter used={usage.total[k]} limit={usage.limits[k] * 60} label={t('limits.platform')} /> : null}
            {current ? <p className="cai-tile__note">{usage.limits[k] > 0 ? t('limits.platform_of', { n: usage.limits[k].toLocaleString() }) : t('limits.platform_none')}</p> : null}
          </div>
        ))}
        <div className="cai-tile">
          <ColHelp label={t('tab.speech')} help={t('hint.speech')} />
          <p className="cai-tile__value">
            {usage.total.speech.toLocaleString()}
            <span> {t('limits.characters')}</span>
          </p>
          <p className="cai-tile__note">{t('limits.speech_free')}</p>
        </div>
      </div>

      <Panel title={t('tab.tenants')}>
        <div className="cai-panel-intro">
          <p className="cai-hint">{t('limits.hint')}</p>
          <Button viewOk onClick={() => edit(null)}>
            {t('limits.platform_edit')}
          </Button>
        </div>
        <Table
          columns={[
            { key: 'name', header: <ColHelp label={t('limits.organization')} help={t('help.limits.organization')} /> },
            ...KINDS.map((k) => ({ key: k, header: <ColHelp label={t(`limits.${k}`)} help={t('help.limits.used')} /> })),
            { key: 'speech', header: <ColHelp label={t('tab.speech')} help={t('hint.speech')} /> },
            { key: 'actions', header: '' },
          ]}
          rows={usage.rows.map((r) => ({
            key: r.tenant_id,
            name: (
              <div className="cai-org">
                <strong>{r.tenant_name}</strong>
                <Badge tone={r.entitled && r.active ? 'ok' : 'muted'}>{t(r.entitled && r.active ? 'limits.on' : 'limits.off')}</Badge>
              </div>
            ),
            ...Object.fromEntries(
              KINDS.map((k) => [
                k,
                <div key={k}>
                  <Used seconds={r.used[k]} limit={r.limits[k]} current={current && r.entitled} />
                  {r.entitled && r.active ? (
                    <button type="button" className="cai-linkish ax-view-ok" disabled={busy} title={t('limits.details_help', { name: r.tenant_name })} onClick={() => void open(r, k)}>
                      {t('limits.details')}
                    </button>
                  ) : null}
                </div>,
              ]),
            ),
            speech: t('usage.characters', { n: r.used.speech.toLocaleString() }),
            actions: r.active ? (
              <Button viewOk onClick={() => edit(r)}>
                {t('limits.edit')}
              </Button>
            ) : null,
          }))}
          empty={usage.rows.length === 0 ? t('empty.tenants') : undefined}
        />
      </Panel>

      {form ? (
        <Modal
          title={form.row ? form.row.tenant_name : t('limits.platform_edit')}
          onClose={() => setForm(null)}
          footer={
            <>
              <Button variant="secondary" viewOk onClick={() => setForm(null)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" busy={busy} disabled={!valid || viewOnly} onClick={() => void save()}>
                {t('limits.save')}
              </Button>
            </>
          }
        >
          {form.row ? null : <p className="cai-hint">{t('limits.platform_hint')}</p>}
          <Fields>
            {form.row ? (
              <Field name="entitled" label={t('limits.access')} help={t('help.limits.access')}>
                <Toggle checked={form.entitled} onChange={(entitled) => setForm({ ...form, entitled })} />
              </Field>
            ) : null}
            {KINDS.map((k) => (
              <Field key={k} name={`limit_${k}`} label={t(`limits.field.${k}`)} help={t(`help.limits.field.${k}`)}>
                <input type="number" min={0} value={form[k]} disabled={viewOnly} onChange={(e) => setForm({ ...form, [k]: e.target.value })} />
              </Field>
            ))}
            {form.row ? (
              <>
                <Field name="hard_cap" label={t('limits.stop')} help={t('help.limits.stop')}>
                  <Toggle checked={form.hard_cap} onChange={(hard_cap) => setForm({ ...form, hard_cap })} />
                </Field>
                <Field name="max_agent_calls" label={t('col.max_agent_calls')} help={t('help.col.max_agent_calls')}>
                  <input type="number" min={0} max={1000} value={form.calls} disabled={viewOnly} onChange={(e) => setForm({ ...form, calls: e.target.value })} />
                </Field>
              </>
            ) : null}
          </Fields>
        </Modal>
      ) : null}
    </div>
  );
}
