import { useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  AudioPlayer,
  Button,
  ColHelp,
  Confirm,
  Field,
  Fields,
  Modal,
  Page,
  Panel,
  Table,
  Tabs,
  TabPanel,
  Toggle,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import { PeoplePoliciesPanel } from './PeoplePoliciesPanel';
import './captainai.css';

export const routePath = '/captain-ai-tenant';

type Status = {
  entitled: boolean;
  settings: {
    call_inbound: boolean;
    call_outbound: boolean;
    call_internal: boolean;
    call_external: boolean;
    voicemail: boolean;
    portal_transcripts: boolean;
    language: string;
  };
  cap_minutes: number;
  usage_seconds: number;
  period: string;
};

type Template = {
  id: string;
  label: string;
  description: string;
  filters: { kind?: string; sentiment?: string; status?: string };
};

type Party = { number?: string; name?: string };

type ActivityRow = {
  id: string;
  kind: string;
  person?: string;
  party_a?: Party;
  party_b?: Party;
  audio_url?: string | null;
  sentiment_overall?: string | null;
  status: string;
  usage_seconds: number;
  created_at?: string | null;
  has_transcript?: boolean;
  transcript_preview?: string;
  source_type?: string;
  source_id?: string;
  error?: string;
};

type Utterance = {
  start: number;
  end: number;
  text: string;
  sentiment?: string | null;
  party?: string;
  role?: string;
  label?: string;
};

type ConversationDetail = {
  conversation: {
    id: string;
    kind?: string;
    sentiment_overall?: string | null;
    has_transcript?: boolean;
    party_a?: Party;
    party_b?: Party;
    audio_url?: string | null;
    usage_seconds?: number;
    created_at?: string | null;
  };
  summary?: string;
  transcript?: string;
  utterances?: Utterance[];
};

type Activity = {
  template: string;
  filters: { kind?: string | null; sentiment?: string | null; status?: string | null };
  kpis: {
    usage_seconds: number;
    cap_seconds: number;
    completed: number;
    total: number;
    filtered: number;
    negative_pct: number;
    calls: number;
    voicemail: number;
  };
  charts: {
    by_kind_count: Record<string, number>;
    by_kind_seconds: Record<string, number>;
    by_sentiment: Record<string, number>;
  };
  rows: ActivityRow[];
  period: string;
};

function fmtWhen(raw?: string | null): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z');
  if (Number.isNaN(d.getTime())) return String(raw);
  return d.toLocaleString();
}

function fmtMin(seconds: number): string {
  return `${(seconds / 60).toFixed(1)}m`;
}

function BarChart({
  title,
  help,
  items,
  activeKey,
  onSelect,
  toneFor,
}: {
  title: string;
  help: string;
  items: Array<{ key: string; label: string; value: number }>;
  activeKey: string | null;
  onSelect: (key: string | null) => void;
  toneFor?: (key: string) => string;
}) {
  const max = Math.max(1, ...items.map((i) => i.value));
  return (
    <section className="cai-chart">
      <header className="cai-chart__head">
        <ColHelp label={title} help={help} />
        {activeKey ? (
          <Button variant="ghost" onClick={() => onSelect(null)}>
            Clear
          </Button>
        ) : null}
      </header>
      <ul className="cai-chart__bars">
        {items.map((item) => {
          const pct = Math.round((item.value / max) * 100);
          const active = activeKey === item.key;
          return (
            <li key={item.key}>
              <button
                type="button"
                className={`cai-chart__row${active ? ' is-active' : ''}`}
                onClick={() => onSelect(active ? null : item.key)}
              >
                <span className="cai-chart__label">{item.label}</span>
                <span className="cai-chart__track">
                  <span
                    className={`cai-chart__fill cai-chart__fill--${toneFor?.(item.key) ?? 'default'}`}
                    style={{ width: `${pct}%` }}
                  />
                </span>
                <span className="cai-chart__value">{item.value}</span>
              </button>
            </li>
          );
        })}
      </ul>
    </section>
  );
}

function partyText(party?: Party): string {
  const name = (party?.name ?? '').trim();
  const number = (party?.number ?? '').trim();
  if (name !== '' && number !== '' && name !== number && !name.endsWith(number)) return `${name} · ${number}`;
  return name || number || '—';
}

function Parties({ a, b, mailbox }: { a?: Party; b?: Party; mailbox?: boolean }) {
  const t = useT('captainai');
  return (
    <div className="cai-parties">
      <div className="cai-party-line">
        <span className="cai-who cai-who--caller">{t('party.caller')}</span>
        <span>{partyText(a)}</span>
      </div>
      <div className="cai-party-line">
        <span className={`cai-who ${mailbox ? 'cai-who--mailbox' : 'cai-who--callee'}`}>
          {t(mailbox ? 'party.mailbox' : 'party.callee')}
        </span>
        <span>{partyText(b)}</span>
      </div>
    </div>
  );
}

function lineRole(line: Utterance, kind: string): 'caller' | 'callee' | 'mailbox' {
  if (line.role === 'mailbox' || line.role === 'callee' || line.role === 'caller') return line.role;
  if (line.party === 'b') return kind === 'voicemail' ? 'mailbox' : 'callee';
  return 'caller';
}

function SentimentMark({ value }: { value?: string | null }) {
  const t = useT('captainai');
  const raw = (value ?? '').toLowerCase();
  const key = raw === 'positive' || raw === 'negative' || raw === 'neutral' ? raw : 'unknown';
  const label = t(`sentiment.${key}`);
  return (
    <span className={`cai-sent cai-sent--${key}`} title={label} aria-label={label}>
      {key === 'positive' ? (
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
          <path fill="currentColor" d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zm-3.2 7.2a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zm6.4 0a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zM8.2 14.2c1.1 1.5 2.4 2.2 3.8 2.2s2.7-.7 3.8-2.2.3-1.1-.5-.8c-.9.8-2 1.2-3.3 1.2s-2.4-.4-3.3-1.2c-.8-.3-1.6-.7-.5.8z" />
        </svg>
      ) : key === 'negative' ? (
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
          <path fill="currentColor" d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zm-3.2 7.2a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zm6.4 0a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zM7.6 16.6c.6-.4 1.4 0 2.2.2 1 .3 2.2.3 3.2 0 .8-.2 1.6-.6 2.2-.2.7.4.9 1.2.2 1.5-1.1 1.3-2.8 1.8-4.4 1.8s-3.3-.5-4.4-1.8c-.7-.3-.5-1.1.2-1.5z" />
        </svg>
      ) : key === 'neutral' ? (
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
          <path fill="currentColor" d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zm-3.2 7.2a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zm6.4 0a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4zM8 16.2h8v1.6H8z" />
        </svg>
      ) : (
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
          <circle cx="12" cy="12" r="3" fill="currentColor" />
        </svg>
      )}
    </span>
  );
}

function PlayGlyph() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path d="M8 5.5v13l11-6.5-11-6.5z" fill="currentColor" />
    </svg>
  );
}

function clock(seconds: number): string {
  const whole = Math.max(0, Math.floor(seconds));
  return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

function activeLine(lines: Utterance[], seconds: number): number {
  let last = -1;
  for (let i = 0; i < lines.length; i++) {
    if (lines[i].start <= seconds + 0.05) last = i;
    if (seconds >= lines[i].start && seconds < Math.max(lines[i].end, lines[i].start + 0.05)) return i;
  }
  return last;
}

function Replay({
  detail,
  autoplay,
  onPdf,
  onTranscript,
}: {
  detail: ConversationDetail;
  autoplay: boolean;
  onPdf: () => void;
  onTranscript: () => void;
}) {
  const t = useT('captainai');
  const lines = detail.utterances ?? [];
  const [seconds, setSeconds] = useState(0);
  const [seek, setSeek] = useState<{ seconds: number; token: number } | null>(
    autoplay ? { seconds: 0, token: 1 } : null,
  );
  const current = activeLine(lines, seconds);
  const refs = useRef<Array<HTMLTableRowElement | null>>([]);

  useEffect(() => {
    const el = current >= 0 ? refs.current[current] : null;
    el?.scrollIntoView({ block: 'nearest' });
  }, [current]);

  const conv = detail.conversation;
  const kind = conv.kind ?? '';

  return (
    <div className="cai-replay">
      <div className="cai-replay__meta">
        <div>
          <Parties a={conv.party_a} b={conv.party_b} mailbox={kind === 'voicemail'} />
          <p className="cai-summary">
            {fmtWhen(conv.created_at)} · {fmtMin(conv.usage_seconds ?? 0)}
          </p>
        </div>
        <SentimentMark value={conv.sentiment_overall} />
        <div className="cai-row-actions">
          <button type="button" className="cai-act cai-act--pdf" onClick={onPdf}>
            {t('action.pdf')}
          </button>
          {conv.has_transcript ? (
            <button type="button" className="cai-act cai-act--transcript" onClick={onTranscript}>
              {t('action.transcript')}
            </button>
          ) : null}
        </div>
      </div>
      {detail.summary ? (
        <p className="cai-brief">
          <span>{t('label.summary')}</span>
          {detail.summary}
        </p>
      ) : null}
      {conv.audio_url ? (
        <AudioPlayer
          fetchUrl={conv.audio_url}
          durationMs={(conv.usage_seconds ?? 0) * 1000}
          seekRequest={seek}
          onTime={setSeconds}
        />
      ) : null}
      {lines.length > 0 ? (
        <div className="cai-script-wrap">
          <table className="cai-script">
            <thead>
              <tr>
                <th>{t('col.time')}</th>
                <th>{t('col.who')}</th>
                <th>{t('col.said')}</th>
              </tr>
            </thead>
            <tbody>
              {lines.map((line, i) => {
                const role = lineRole(line, kind);
                const who = t(role === 'mailbox' ? 'party.mailbox' : role === 'callee' ? 'party.callee' : 'party.caller');
                return (
                  <tr
                    key={`${line.start}-${i}`}
                    ref={(el) => {
                      refs.current[i] = el;
                    }}
                    className={i === current ? 'is-current' : undefined}
                    onClick={() => setSeek({ seconds: line.start, token: Date.now() })}
                  >
                    <td className="cai-script__time">{clock(line.start)}</td>
                    <td>
                      <span className={`cai-who cai-who--${role}`}>{who}</span>
                      {line.label ? <div className="cai-who__id">{line.label}</div> : null}
                    </td>
                    <td>
                      {line.text}
                      {line.sentiment ? (
                        <span className="cai-script__sent">
                          <SentimentMark value={line.sentiment} />
                        </span>
                      ) : null}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      ) : detail.transcript ? (
        <pre className="cai-full">{detail.transcript}</pre>
      ) : (
        <p className="cai-hint">{t('empty.transcript')}</p>
      )}
    </div>
  );
}

export function CaptainAiTenantPage() {
  const t = useT('captainai');
  const toast = useToast();
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState('activity');
  const [error, setError] = useState<string | null>(null);
  const [status, setStatus] = useState<Status | null>(null);
  const [templates, setTemplates] = useState<Template[]>([]);
  const [templateId, setTemplateId] = useState('all');
  const [kindFilter, setKindFilter] = useState<string | null>(null);
  const [sentimentFilter, setSentimentFilter] = useState<string | null>(null);
  const [activity, setActivity] = useState<Activity | null>(null);
  const [busy, setBusy] = useState(false);
  const [detail, setDetail] = useState<ConversationDetail | null>(null);
  const [playOnOpen, setPlayOnOpen] = useState(false);
  const [picked, setPicked] = useState<string[]>([]);
  const [pendingDelete, setPendingDelete] = useState(false);

  async function reloadStatus() {
    const res = await api('GET', '/api/v1/captainai/tenant/status');
    if (!res.ok) {
      setError(t('page.not_entitled'));
      setStatus(null);
      return;
    }
    setError(null);
    setStatus(res.data as Status);
  }

  useEffect(() => {
    void (async () => {
      await reloadStatus();
      finish();
    })();
  }, []);

  useEffect(() => {
    if (!status?.entitled) return;
    if (tab === 'activity') {
      void api('GET', '/api/v1/captainai/tenant/insights/templates').then((r) => {
        if (r.ok) setTemplates((r.data as { templates: Template[] }).templates ?? []);
      });
      void loadActivity(templateId, kindFilter, sentimentFilter);
    }
  }, [tab, status?.entitled]);

  useEffect(() => {
    if (!status?.entitled || tab !== 'activity') return;
    void loadActivity(templateId, kindFilter, sentimentFilter);
  }, [templateId, kindFilter, sentimentFilter]);

  async function loadActivity(id: string, kind: string | null, sentiment: string | null) {
    setBusy(true);
    const q = new URLSearchParams();
    if (kind) q.set('kind', kind);
    if (sentiment) q.set('sentiment', sentiment);
    const qs = q.toString();
    const res = await api('GET', `/api/v1/captainai/tenant/insights/${encodeURIComponent(id)}${qs ? `?${qs}` : ''}`);
    setBusy(false);
    if (res.ok) {
      setActivity(res.data as Activity);
      setPicked([]);
    }
  }

  function applyTemplate(tpl: Template) {
    setTemplateId(tpl.id);
    setKindFilter(tpl.filters.kind ?? null);
    setSentimentFilter(tpl.filters.sentiment ?? null);
  }

  async function saveSettings(patch: Partial<Status['settings']>) {
    if (!status) return;
    const res = await api('PUT', '/api/v1/captainai/tenant/settings', { ...status.settings, ...patch });
    if (!res.ok) {
      toast.error(t('toast.settings_failed'));
      return;
    }
    setStatus(res.data as Status);
    toast.success(t('toast.settings_saved'));
  }

  async function openConversation(id: string, play = false) {
    const res = await api('GET', `/api/v1/captainai/tenant/conversations/${id}`);
    if (res.ok) {
      setPlayOnOpen(play);
      setDetail(res.data as ConversationDetail);
    } else toast.error(t('toast.open_failed'));
  }

  function downloadTranscript(id: string) {
    window.location.assign(`/api/v1/captainai/tenant/conversations/${id}/transcript.json`);
  }

  function downloadPdf(id: string) {
    window.location.assign(`/api/v1/captainai/tenant/conversations/${id}/transcript.pdf`);
  }

  async function deletePicked() {
    const ids = picked;
    setPendingDelete(false);
    if (ids.length === 0) return;
    const res = await api('DELETE', '/api/v1/captainai/tenant/conversations', { ids });
    if (!res.ok) {
      toast.error(t('toast.delete_failed'));
      return;
    }
    if (detail && ids.includes(detail.conversation.id)) setDetail(null);
    toast.success(t('toast.deleted'));
    setPicked([]);
    void loadActivity(templateId, kindFilter, sentimentFilter);
  }

  const kindItems = useMemo(() => {
    const c = activity?.charts.by_kind_count ?? {};
    return [
      { key: 'call', label: t('chart.calls'), value: c.call ?? 0 },
      { key: 'voicemail', label: t('chart.voicemail'), value: c.voicemail ?? 0 },
    ];
  }, [activity, t]);

  const rows = activity?.rows ?? [];

  const sentimentItems = useMemo(() => {
    const s = activity?.charts.by_sentiment ?? {};
    return [
      { key: 'positive', label: t('chart.positive'), value: s.positive ?? 0 },
      { key: 'neutral', label: t('chart.neutral'), value: s.neutral ?? 0 },
      { key: 'negative', label: t('chart.negative'), value: s.negative ?? 0 },
      { key: 'unknown', label: t('chart.unknown'), value: s.unknown ?? 0 },
    ];
  }, [activity, t]);

  const secondsItems = useMemo(() => {
    const s = activity?.charts.by_kind_seconds ?? {};
    return [
      { key: 'call', label: t('chart.calls_min'), value: Math.round((s.call ?? 0) / 60) },
      { key: 'voicemail', label: t('chart.voicemail_min'), value: Math.round((s.voicemail ?? 0) / 60) },
    ];
  }, [activity, t]);

  if (!status?.entitled && error) {
    return (
      <Page title={t('page.tenant_title')} loading={loading}>
        <Alert tone="warning">{error}</Alert>
      </Page>
    );
  }

  const s = status?.settings;
  const kpis = activity?.kpis;

  return (
    <Page title={t('page.tenant_title')} lede={t('page.tenant_lede')} loading={loading}>
      <div className="cai-page">
        <Tabs
          aria-label={t('page.tenant_title')}
          variant="bar"
          current={tab}
          onChange={setTab}
          tabs={[
            { id: 'activity', label: t('tab.activity') },
            { id: 'people', label: t('tab.people') },
            { id: 'settings', label: t('tab.settings') },
          ]}
        />

        <TabPanel id="activity" current={tab}>
          <Panel title={t('panel.activity')}>
            <p className="cai-hint">{t('hint.activity')}</p>

            <div className="cai-template-row" role="group" aria-label={t('label.templates')}>
              {templates.map((tpl) => (
                <button
                  key={tpl.id}
                  type="button"
                  className={`cai-chip${templateId === tpl.id ? ' is-active' : ''}`}
                  title={tpl.description}
                  onClick={() => applyTemplate(tpl)}
                >
                  {tpl.label}
                </button>
              ))}
            </div>

            {kpis ? (
              <div className="cai-kpis">
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.used')} help={t('help.kpi.used')} />
                  </div>
                  <div className="cai-kpi__value">{fmtMin(kpis.usage_seconds)}</div>
                </div>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.cap')} help={t('help.kpi.cap')} />
                  </div>
                  <div className="cai-kpi__value">
                    {kpis.cap_seconds > 0 ? fmtMin(kpis.cap_seconds) : '∞'}
                  </div>
                </div>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.insight_completed')} help={t('help.kpi.insight_completed')} />
                  </div>
                  <div className="cai-kpi__value">{kpis.completed}</div>
                </div>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.showing')} help={t('help.kpi.showing')} />
                  </div>
                  <div className="cai-kpi__value">
                    {kpis.filtered}
                    <span className="cai-kpi__sub"> / {kpis.total}</span>
                  </div>
                </div>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.insight_negative')} help={t('help.kpi.insight_negative')} />
                  </div>
                  <div className="cai-kpi__value">{kpis.negative_pct}%</div>
                </div>
              </div>
            ) : null}

            <div className={`cai-charts${busy ? ' is-loading' : ''}`}>
              <BarChart
                title={t('chart.by_kind')}
                help={t('help.chart.by_kind')}
                items={kindItems}
                activeKey={kindFilter}
                onSelect={setKindFilter}
                toneFor={(k) => (k === 'voicemail' ? 'vm' : 'call')}
              />
              <BarChart
                title={t('chart.by_minutes')}
                help={t('help.chart.by_minutes')}
                items={secondsItems}
                activeKey={kindFilter}
                onSelect={setKindFilter}
                toneFor={(k) => (k === 'voicemail' ? 'vm' : 'call')}
              />
              <BarChart
                title={t('chart.by_sentiment')}
                help={t('help.chart.by_sentiment')}
                items={sentimentItems}
                activeKey={sentimentFilter}
                onSelect={setSentimentFilter}
                toneFor={(k) => k}
              />
            </div>

            <div className="cai-list-tools">
              <Button variant="danger" disabled={picked.length === 0} onClick={() => setPendingDelete(true)}>
                {t('action.delete_selected')}
              </Button>
            </div>
            <Table
              columns={[
                {
                  key: 'pick',
                  className: 'ax-col-check',
                  header: (
                    <input
                      type="checkbox"
                      checked={rows.length > 0 && picked.length === rows.length}
                      ref={(el) => {
                        if (el) el.indeterminate = picked.length > 0 && picked.length < rows.length;
                      }}
                      onChange={(e) => setPicked(e.target.checked ? rows.map((r) => r.id) : [])}
                      aria-label={t('action.select_all')}
                    />
                  ),
                },
                { key: 'when', header: <ColHelp label={t('col.when')} help={t('help.col.when')} /> },
                { key: 'kind', header: <ColHelp label={t('col.kind')} help={t('help.col.kind')} /> },
                { key: 'parties', header: <ColHelp label={t('col.parties')} help={t('help.col.parties')} /> },
                { key: 'sentiment', header: <ColHelp label={t('col.sentiment')} help={t('help.col.sentiment')} /> },
                { key: 'dur', header: <ColHelp label={t('col.duration')} help={t('help.col.duration')} /> },
                { key: 'status', header: <ColHelp label={t('col.status')} help={t('help.col.status')} /> },
                { key: 'actions', header: t('col.actions'), className: 'cai-col-actions' },
              ]}
              rows={rows.map((r) => ({
                key: r.id,
                pick: (
                  <input
                    type="checkbox"
                    checked={picked.includes(r.id)}
                    onChange={(e) => {
                      setPicked((prev) => (e.target.checked ? [...prev, r.id] : prev.filter((id) => id !== r.id)));
                    }}
                    aria-label={t('action.select_row')}
                  />
                ),
                when: fmtWhen(r.created_at),
                kind: r.kind === 'voicemail' ? t('kind.voicemail') : t('kind.call'),
                parties: <Parties a={r.party_a} b={r.party_b} mailbox={r.kind === 'voicemail'} />,
                sentiment: <SentimentMark value={r.sentiment_overall} />,
                dur: fmtMin(r.usage_seconds),
                status: r.status || '—',
                actions: (
                  <div className="cai-row-actions">
                    {r.has_transcript ? (
                      <button type="button" className="cai-act cai-act--play ax-view-ok" onClick={() => void openConversation(r.id, true)}>
                        <PlayGlyph />
                        {t('action.play')}
                      </button>
                    ) : null}
                    {r.has_transcript ? (
                      <button type="button" className="cai-act cai-act--pdf" onClick={() => downloadPdf(r.id)}>
                        {t('action.pdf')}
                      </button>
                    ) : null}
                    {r.has_transcript ? (
                      <button type="button" className="cai-act cai-act--transcript" onClick={() => downloadTranscript(r.id)}>
                        {t('action.transcript')}
                      </button>
                    ) : null}
                  </div>
                ),
              }))}
              empty={rows.length === 0 ? t('empty.activity') : undefined}
            />
          </Panel>
        </TabPanel>

        <TabPanel id="people" current={tab}>
          <Panel title={t('panel.people')}>
            <PeoplePoliciesPanel />
          </Panel>
        </TabPanel>

        <TabPanel id="settings" current={tab}>
          <Panel title={t('panel.transcription')}>
            <p className="cai-hint">{t('hint.transcription')}</p>
            {status ? (
              <div className="cai-kpis" style={{ marginBottom: '1rem' }}>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.used')} help={t('help.kpi.used')} />
                  </div>
                  <div className="cai-kpi__value">{fmtMin(status.usage_seconds)}</div>
                </div>
                <div className="cai-kpi">
                  <div className="cai-kpi__label">
                    <ColHelp label={t('kpi.cap')} help={t('help.kpi.cap')} />
                  </div>
                  <div className="cai-kpi__value">
                    {status.cap_minutes > 0 ? `${status.cap_minutes}m` : '∞'}
                  </div>
                </div>
              </div>
            ) : null}
            {s ? (
              <Fields>
                <Field name="call_inbound" label={t('label.call_inbound')} help={t('help.call_inbound')}>
                  <Toggle checked={s.call_inbound} onChange={(v) => void saveSettings({ call_inbound: v })} />
                </Field>
                <Field name="call_outbound" label={t('label.call_outbound')} help={t('help.call_outbound')}>
                  <Toggle checked={s.call_outbound} onChange={(v) => void saveSettings({ call_outbound: v })} />
                </Field>
                <Field name="call_internal" label={t('label.call_internal')} help={t('help.call_internal')}>
                  <Toggle checked={s.call_internal} onChange={(v) => void saveSettings({ call_internal: v })} />
                </Field>
                <Field name="call_external" label={t('label.call_external')} help={t('help.call_external')}>
                  <Toggle checked={s.call_external} onChange={(v) => void saveSettings({ call_external: v })} />
                </Field>
                <Field name="voicemail" label={t('label.voicemail')} help={t('help.voicemail')}>
                  <Toggle checked={s.voicemail} onChange={(v) => void saveSettings({ voicemail: v })} />
                </Field>
                <Field name="portal_transcripts" label={t('label.portal_transcripts')} help={t('help.portal_transcripts')}>
                  <Toggle checked={s.portal_transcripts} onChange={(v) => void saveSettings({ portal_transcripts: v })} />
                </Field>
              </Fields>
            ) : null}
          </Panel>
        </TabPanel>

        {detail ? (
          <Modal title={t('modal.conversation')} size="lg" resizable onClose={() => setDetail(null)}>
            <Replay
              key={`${detail.conversation.id}-${playOnOpen ? 'play' : 'read'}`}
              detail={detail}
              autoplay={playOnOpen}
              onPdf={() => downloadPdf(detail.conversation.id)}
              onTranscript={() => downloadTranscript(detail.conversation.id)}
            />
          </Modal>
        ) : null}
        {pendingDelete ? (
          <Confirm
            danger
            title={t('confirm.delete_title')}
            body={t('confirm.delete_body', { n: String(picked.length) })}
            confirmLabel={t('action.delete_selected')}
            onCancel={() => setPendingDelete(false)}
            onConfirm={() => void deletePicked()}
          />
        ) : null}
      </div>
    </Page>
  );
}
