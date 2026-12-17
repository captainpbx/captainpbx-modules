import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Spinner } from '@captaincore/ui';
import { CallRows } from './CallRows';
import { MOOD_TONES, MOODS } from './Mood';
import { Allowance, Card, Change, DayChart, Legend, minutes, Range, Ranking, Split, Tiles, type Minutes, type Series } from './ReportParts';
import { TranscriptDetails } from './TranscriptDetails';
import { useTranscriptRow, type Transcript, type TranscriptFilter } from './Transcripts';
import { UsagePanel } from './UsagePanel';

type Kinds = { call: number; voicemail: number };

type Report = {
  days: number;
  count: Kinds;
  seconds: Kinds;
  before: { count: number; seconds: number };
  by_day: Record<string, Kinds>;
  moods: Record<string, number>;
  people: Array<{ id: string; name: string; count: number; seconds: number }>;
  failed: { failed: number; capped: number };
  attention: Transcript[];
};

/** What was transcribed, how callers felt and which calls deserve a look. Only transcription; voice agents have their own report. */
export function TranscriptionReport({ status, days, onDays, onOpen }: { status: Minutes; days: string; onDays: (d: string) => void; onOpen: (f: Partial<TranscriptFilter>) => void }) {
  const t = useT('captainai');
  const toRow = useTranscriptRow();
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState('');

  useEffect(() => {
    let current = true;
    void api('GET', `/api/v1/captainai/tenant/transcripts/report?days=${days}`).then((res) => {
      if (!current) return;
      setError(res.ok ? '' : formatApiError(res.data, t('transcripts.load_failed')));
      if (res.ok) setReport(res.data as Report);
    });
    return () => {
      current = false;
    };
  }, [days]);

  if (!report) return error ? <Alert tone="danger">{error}</Alert> : <Spinner block />;

  const count = report.count.call + report.count.voicemail;
  const seconds = report.seconds.call + report.seconds.voicemail;
  const moods = MOODS.reduce((n, m) => n + (report.moods[m] ?? 0), 0);
  const failed = report.failed.failed + report.failed.capped;
  const list = Object.keys(report.by_day);
  const series: Series[] = (['call', 'voicemail'] as const).map((k) => ({
    key: k,
    label: t(`transcripts.show.${k}`),
    tone: k === 'call' ? 'a' : 'b',
    values: Object.fromEntries(list.map((d) => [d, report.by_day[d][k] / 60])),
  }));
  return (
    <>
      <div className="cai-bar">
        <Range value={days} onChange={onDays} />
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Allowance minutes={status} feature="transcription" />
      {count + failed + moods === 0 ? (
        <EmptyState title={t('transcripts.empty')}>{t('transcripts.empty_help')}</EmptyState>
      ) : (
        <>
          <Tiles
            items={[
              { label: t('report.transcripts'), help: t('help.report.transcripts'), value: count.toLocaleString(), note: <Change now={count} before={report.before.count} days={report.days} /> },
              { label: t('report.minutes'), help: t('help.report.minutes'), value: minutes(seconds), unit: t('report.min'), note: <Change now={seconds} before={report.before.seconds} days={report.days} /> },
              { label: t('report.unhappy'), help: t('help.report.unhappy'), value: moods > 0 ? `${Math.round(((report.moods.negative ?? 0) / moods) * 100)}%` : '—', note: t('report.n_of', { n: report.moods.negative ?? 0, all: moods }) },
              { label: t('report.failed'), help: t('help.report.failed'), value: failed.toLocaleString(), note: failed > 0 ? t('report.failed_n', { n: report.failed.failed, cap: report.failed.capped }) : t('report.failed_none') },
            ]}
          />
          <div className="cai-cards">
            <Card title={t('report.by_day')} help={t('help.report.by_day')} wide action={<Legend items={series} />}>
              <DayChart label={t('report.by_day')} days={list} series={series} format={(n) => n.toLocaleString(undefined, { maximumFractionDigits: 1 })} />
            </Card>
            <Card title={t('report.moods')} help={t('help.report.moods')}>
              <Split items={MOODS.map((m) => ({ key: m, label: t(`sentiment.${m}`), value: report.moods[m] ?? 0, tone: MOOD_TONES[m] }))} onOpen={(mood) => onOpen({ mood })} />
            </Card>
            <Card title={t('report.kinds')} help={t('help.report.kinds')}>
              <Split items={series.map((s) => ({ key: s.key, label: s.label, value: report.count[s.key as keyof Kinds], tone: s.tone }))} onOpen={(show) => onOpen({ show })} />
            </Card>
            <Card title={t('report.people')} help={t('help.report.people')}>
              <Ranking items={report.people.map((p) => ({ key: p.id, label: p.name || t('usage.source_unknown'), value: p.count }))} empty={t('report.people_none')} />
            </Card>
          </div>
          {report.attention.length > 0 || failed > 0 ? (
            <Card
              title={t('report.attention')}
              help={t('help.report.attention')}
              action={
                failed > 0 ? (
                  <Button variant="ghost" viewOk onClick={() => onOpen({ show: 'failed' })}>
                    {t('report.see_failed', { n: failed })}
                  </Button>
                ) : null
              }
            >
              {report.attention.length > 0 ? <CallRows other="to" rows={report.attention.map(toRow)} onOpen={setOpen} /> : <p className="cai-hint">{t('report.attention_none')}</p>}
            </Card>
          ) : null}
        </>
      )}
      <UsagePanel feature="transcription" />
      {open ? <TranscriptDetails id={open} onClose={() => setOpen('')} /> : null}
    </>
  );
}
