import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, Button, ColHelp, EmptyState, Page, Spinner, Table } from '@captaincore/ui';
import './conferences.css';

export const routePath = '/conference-analytics';

type TemplateId = 'overview' | 'sessions' | 'rooms' | 'recordings';
type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';

type Session = {
  id: string;
  room_id: string | null;
  room_number: string;
  room_name: string;
  started_at: string | null;
  ended_at: string | null;
  duration_seconds: number;
  peak: number;
  participants: number;
  open: boolean;
  has_mix: boolean;
  stream_url: string | null;
};

type RoomRow = {
  room_id: string | null;
  room_number: string;
  room_name: string;
  sessions: number;
  peak: number;
  participants: number;
  recorded: number;
  open: number;
};

type RoomOpt = { id: string; number: string; name: string };

type Kpis = {
  sessions: number;
  open: number;
  rooms: number;
  peak: number;
  recorded: number;
  participants: number;
};

type Report = {
  kpis: Kpis;
  rooms: RoomOpt[];
  by_room: RoomRow[];
  items: Session[];
};

const PRESETS: PresetKey[] = ['today', 'yesterday', '7d', '30d', 'month'];
const TEMPLATES: TemplateId[] = ['overview', 'sessions', 'rooms', 'recordings'];

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

function toLocalInput(d: Date): string {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function startOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(0, 0, 0, 0);
  return x;
}

function endOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(23, 59, 59, 0);
  return x;
}

function presetRange(key: PresetKey): { from: string; to: string } {
  const now = new Date();
  if (key === 'today') {
    return { from: toLocalInput(startOfDay(now)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === 'yesterday') {
    const y = new Date(now);
    y.setDate(y.getDate() - 1);
    return { from: toLocalInput(startOfDay(y)), to: toLocalInput(endOfDay(y)) };
  }
  if (key === '7d') {
    const a = new Date(now);
    a.setDate(a.getDate() - 6);
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === '30d') {
    const a = new Date(now);
    a.setDate(a.getDate() - 29);
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  return { from: toLocalInput(startOfDay(new Date(now.getFullYear(), now.getMonth(), 1))), to: toLocalInput(endOfDay(now)) };
}

function toApiDateTime(local: string, endOfMinute = false): string {
  const raw = local.trim().replace('T', ' ');
  const full = raw.match(/^(\d{4}-\d{2}-\d{2})[ ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!full) {
    return raw;
  }
  const sec = full[4] ?? (endOfMinute ? '59' : '00');
  return `${full[1]} ${full[2]}:${full[3]}:${sec}`;
}

function fmtWhen(iso: string | null): string {
  if (!iso) {
    return '—';
  }
  return iso.replace('T', ' ').slice(0, 19);
}

function fmtDur(seconds: number): string {
  const total = Math.max(0, Math.floor(seconds));
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  if (h > 0) {
    return `${h}h ${m}m`;
  }
  if (m > 0) {
    return `${m}m ${s}s`;
  }
  return `${s}s`;
}

function csvEscape(value: string): string {
  if (/[",\n]/.test(value)) {
    return `"${value.replace(/"/g, '""')}"`;
  }
  return value;
}

export function ConferenceReportsPage() {
  const t = useT('conferences');
  const initial = presetRange('7d');
  const [template, setTemplate] = useState<TemplateId>('overview');
  const [from, setFrom] = useState(initial.from);
  const [to, setTo] = useState(initial.to);
  const [roomId, setRoomId] = useState('');
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [applied, setApplied] = useState({ from: initial.from, to: initial.to, room_id: '' });
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(true);

  const load = useCallback(async (filters: { from: string; to: string; room_id: string }) => {
    setError('');
    setBusy(true);
    try {
      const q = new URLSearchParams();
      if (filters.from) q.set('from', toApiDateTime(filters.from, false));
      if (filters.to) q.set('to', toApiDateTime(filters.to, true));
      if (filters.room_id) q.set('room_id', filters.room_id);
      const res = await api('GET', `/api/v1/conferences/report?${q}`);
      if (!res.ok) {
        setError(String(res.data.message ?? res.data.error ?? t('report.load_failed')));
        setReport(null);
        return;
      }
      setReport({
        kpis: (res.data.kpis as Kpis) ?? { sessions: 0, open: 0, rooms: 0, peak: 0, recorded: 0, participants: 0 },
        rooms: (res.data.rooms as RoomOpt[]) ?? [],
        by_room: (res.data.by_room as RoomRow[]) ?? [],
        items: (res.data.items as Session[]) ?? [],
      });
    } finally {
      setBusy(false);
    }
  }, [t]);

  useEffect(() => {
    void load(applied);
  }, [applied, load]);

  function apply(): void {
    setApplied({ from, to, room_id: roomId });
  }

  function applyPreset(key: PresetKey): void {
    const next = presetRange(key);
    setFrom(next.from);
    setTo(next.to);
    setPreset(key);
    setApplied({ from: next.from, to: next.to, room_id: roomId });
  }

  function downloadCsv(): void {
    const rows = template === 'rooms' || template === 'overview'
      ? (report?.by_room ?? []).map((r) => [r.room_name, r.room_number, String(r.sessions), String(r.peak), String(r.participants), String(r.recorded)])
      : visibleSessions().map((s) => [
          fmtWhen(s.started_at),
          fmtWhen(s.ended_at),
          `${s.room_name} (${s.room_number})`,
          fmtDur(s.duration_seconds),
          String(s.peak),
          String(s.participants),
          s.has_mix ? 'yes' : 'no',
        ]);
    const header = template === 'rooms' || template === 'overview'
      ? ['Room', 'Number', 'Sessions', 'Peak', 'Participants', 'Recorded']
      : ['Started', 'Ended', 'Room', 'Duration', 'Peak', 'Participants', 'Recording'];
    const body = [header, ...rows].map((line) => line.map(csvEscape).join(',')).join('\n');
    const blob = new Blob([body], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'conference-analytics.csv';
    a.click();
    URL.revokeObjectURL(url);
  }

  function visibleSessions(): Session[] {
    const items = report?.items ?? [];
    if (template === 'recordings') {
      return items.filter((s) => s.has_mix);
    }
    return items;
  }

  const dirty = from !== applied.from || to !== applied.to || roomId !== applied.room_id;
  const kpis = report?.kpis;

  return (
    <Page
      className="ca-page"
      title={t('page.analytics_title')}
      lede={t('page.analytics_lede')}
      actions={
        <div className="ca-export">
          <Button type="button" variant="secondary" disabled={busy || !report} onClick={downloadCsv}>
            {t('export.csv')}
          </Button>
        </div>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <div className="ca-templates" role="tablist" aria-label={t('tpl.label')}>
        {TEMPLATES.map((id) => (
          <button
            key={id}
            type="button"
            role="tab"
            aria-selected={template === id}
            className={template === id ? 'is-active' : ''}
            onClick={() => setTemplate(id)}
          >
            <strong>{t(`tpl.${id}`)}</strong>
            <span>{t(`tpl.${id}.lede`)}</span>
          </button>
        ))}
      </div>

      <div className="ca-toolbar">
        <div className="ca-presets" role="group" aria-label={t('filter.range')}>
          {PRESETS.map((key) => (
            <button
              key={key}
              type="button"
              className={preset === key ? 'is-active' : ''}
              onClick={() => applyPreset(key)}
            >
              {t(`preset.${key}`)}
            </button>
          ))}
        </div>
        <label>
          <span className="ca-filter-label">{t('filter.from')}</span>
          <input
            type="datetime-local"
            value={from}
            onChange={(e) => {
              setFrom(e.target.value);
              setPreset('');
            }}
          />
        </label>
        <label>
          <span className="ca-filter-label">{t('filter.to')}</span>
          <input
            type="datetime-local"
            value={to}
            onChange={(e) => {
              setTo(e.target.value);
              setPreset('');
            }}
          />
        </label>
        <label>
          <span className="ca-filter-label">{t('filter.room')}</span>
          <select
            value={roomId}
            onChange={(e) => {
              const next = e.target.value;
              setRoomId(next);
              setApplied({ from, to, room_id: next });
            }}
          >
            <option value="">{t('filter.room.all')}</option>
            {(report?.rooms ?? []).map((r) => (
              <option key={r.id} value={r.id}>
                {r.name} ({r.number})
              </option>
            ))}
          </select>
        </label>
        <Button type="button" disabled={busy} onClick={apply}>
          {busy ? t('filter.applying') : t('filter.apply')}
        </Button>
      </div>
      {dirty && !busy ? <p className="ca-pending">{t('filter.pending')}</p> : null}

      <div className={`ca-body${busy ? ' is-loading' : ''}`}>
        {busy ? (
          <div className="ca-body__spinner">
            <Spinner block />
          </div>
        ) : null}
        <div className="ca-body__content">
          {kpis ? (
            <div className="ca-kpis">
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.sessions')} help={t('help.kpi.sessions')} />
                </span>
                <strong>{kpis.sessions}</strong>
              </div>
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.open')} help={t('help.kpi.open')} />
                </span>
                <strong>{kpis.open}</strong>
              </div>
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.rooms')} help={t('help.kpi.rooms')} />
                </span>
                <strong>{kpis.rooms}</strong>
              </div>
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.peak')} help={t('help.kpi.peak')} />
                </span>
                <strong>{kpis.peak}</strong>
              </div>
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.participants')} help={t('help.kpi.participants')} />
                </span>
                <strong>{kpis.participants}</strong>
              </div>
              <div>
                <span className="ca-kpi-label">
                  <ColHelp label={t('kpi.recorded')} help={t('help.kpi.recorded')} />
                </span>
                <strong>{kpis.recorded}</strong>
              </div>
            </div>
          ) : null}

          {template === 'overview' || template === 'rooms' ? (
            (report?.by_room.length ?? 0) === 0 ? (
              <EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>
            ) : (
              <Table
                columns={[
                  { key: 'room', header: t('col.name') },
                  { key: 'number', header: t('col.number') },
                  { key: 'sessions', header: t('col.sessions') },
                  { key: 'peak', header: t('col.peak') },
                  { key: 'people', header: t('col.people') },
                  { key: 'mix', header: t('col.recorded') },
                ]}
                rows={(report?.by_room ?? []).map((r) => ({
                  key: String(r.room_id ?? r.room_number),
                  room: r.room_name,
                  number: r.room_number,
                  sessions: r.sessions,
                  peak: r.peak,
                  people: r.participants,
                  mix: r.recorded,
                }))}
              />
            )
          ) : (visibleSessions().length === 0 ? (
            <EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>
          ) : (
            <Table
              columns={[
                { key: 'when', header: t('col.when') },
                { key: 'ended', header: t('col.ended') },
                { key: 'room', header: t('col.name') },
                { key: 'dur', header: t('col.duration') },
                { key: 'peak', header: t('col.peak') },
                { key: 'people', header: t('col.people') },
                { key: 'mix', header: t('col.mix') },
              ]}
              rows={visibleSessions().map((s) => ({
                key: s.id,
                when: fmtWhen(s.started_at),
                ended: s.open ? t('status.open') : fmtWhen(s.ended_at),
                room: `${s.room_name} (${s.room_number})`,
                dur: fmtDur(s.duration_seconds),
                peak: s.peak,
                people: s.participants,
                mix: s.has_mix && s.stream_url ? <AudioPlayer fetchUrl={s.stream_url} /> : t('mix.no'),
              }))}
            />
          ))}
        </div>
      </div>
    </Page>
  );
}
