import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { AudioPlayer, Button, CellTitle, DataTable, EmptyState, FilterBar, FilterSelect, Metric, Page, RangeBar, ReportFrame, Tabs } from '@captaincore/ui';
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

  const kpis = report?.kpis;
  const sessions = visibleSessions();
  const rooms = report?.by_room ?? [];

  function change(next: Partial<{ from: string; to: string; room_id: string }>, key: PresetKey | '' = preset): void {
    setPreset(key);
    setApplied((old) => ({ ...old, ...next }));
  }

  return (
    <Page
      title={t('page.analytics_title')}
      lede={t('page.analytics_lede')}
      actions={
        <Button viewOk disabled={busy || !report} onClick={downloadCsv}>
          {t('export.csv')}
        </Button>
      }
    >
      <Tabs
        aria-label={t('tpl.label')}
        tabs={TEMPLATES.map((id) => ({ id, label: t(`tpl.${id}`) }))}
        current={template}
        onChange={(id) => setTemplate(id as TemplateId)}
      />
      <ReportFrame
        busy={busy}
        range={
          <RangeBar
            presets={PRESETS.map((key) => ({ key, label: t(`preset.${key}`) }))}
            value={preset}
            onPick={(key) => change(presetRange(key as PresetKey), key as PresetKey)}
            type="datetime-local"
            from={applied.from}
            to={applied.to}
            onDates={(field, value) => change({ [field]: value }, '')}
          />
        }
        filters={
          <FilterBar>
            <FilterSelect
              label={t('filter.room')}
              value={applied.room_id}
              onChange={(room_id) => change({ room_id })}
              options={[
                { value: '', label: t('filter.room.all') },
                ...(report?.rooms ?? []).map((room) => ({ value: room.id, label: `${room.name} (${room.number})` })),
              ]}
            />
          </FilterBar>
        }
        metrics={
          kpis
            ? (['sessions', 'open', 'rooms', 'peak', 'participants', 'recorded'] as const).map((key) => (
                <Metric key={key} label={t(`kpi.${key}`)} help={t(`help.kpi.${key}`)} value={kpis[key]} />
              ))
            : undefined
        }
      >
        {template === 'overview' || template === 'rooms' ? (
          <DataTable
            label={t('tpl.rooms')}
            loading={busy}
            error={error || undefined}
            onRetry={() => void load(applied)}
            rows={rooms}
            rowKey={(row) => String(row.room_id ?? row.room_number)}
            empty={<EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>}
            columns={[
              { key: 'room', label: t('col.name'), render: (row) => <CellTitle>{row.room_name}</CellTitle> },
              { key: 'number', label: t('col.number'), render: (row) => row.room_number },
              { key: 'sessions', label: t('col.sessions'), align: 'end', render: (row) => row.sessions },
              { key: 'peak', label: t('col.peak'), align: 'end', render: (row) => row.peak },
              { key: 'people', label: t('col.people'), align: 'end', render: (row) => row.participants },
              { key: 'mix', label: t('col.recorded'), align: 'end', render: (row) => row.recorded },
            ]}
          />
        ) : (
          <DataTable
            label={t('tpl.sessions')}
            loading={busy}
            error={error || undefined}
            onRetry={() => void load(applied)}
            rows={sessions}
            rowKey={(row) => row.id}
            empty={<EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>}
            columns={[
              { key: 'when', label: t('col.when'), render: (row) => fmtWhen(row.started_at) },
              { key: 'ended', label: t('col.ended'), render: (row) => (row.open ? <span className="ax-status is-ok">{t('status.open')}</span> : fmtWhen(row.ended_at)) },
              { key: 'room', label: t('col.name'), render: (row) => `${row.room_name} (${row.room_number})` },
              { key: 'dur', label: t('col.duration'), align: 'end', render: (row) => fmtDur(row.duration_seconds) },
              { key: 'peak', label: t('col.peak'), align: 'end', render: (row) => row.peak },
              { key: 'people', label: t('col.people'), align: 'end', render: (row) => row.participants },
              { key: 'mix', label: t('col.mix'), render: (row) => (row.has_mix && row.stream_url ? <AudioPlayer fetchUrl={row.stream_url} /> : t('mix.no')) },
            ]}
          />
        )}
      </ReportFrame>
    </Page>
  );
}
