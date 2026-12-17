import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, EmptyState, Field, Spinner, useToast } from '@captaincore/ui';
import { CallRows, ListFooter, type CallRow } from './CallRows';
import { Filters, Period, Search, type Dates } from './Filters';
import { MOODS, MoodBadge } from './Mood';
import { clock, when } from './ReportParts';
import { partyName, partyText, TranscriptDetails, type Party } from './TranscriptDetails';

export type Transcript = {
  id: string;
  at: string;
  kind: string;
  party_a: Party;
  party_b: Party;
  person: string;
  mood: string;
  status: string;
  error: string;
  seconds: number;
  text: string;
  readable: boolean;
};

type List = { rows: Transcript[]; total: number; page: number; per_page: number };

/** What the report hands over when a part of a chart is clicked. */
export type TranscriptFilter = Dates & { show: string; mood: string };

export const ALL_TRANSCRIPTS: TranscriptFilter = { days: '30', from: '', to: '', show: '', mood: '' };

export function useTranscriptRow(): (x: Transcript) => CallRow {
  const t = useT('captainai');
  return (x) => ({
    id: x.id,
    caller: partyName(x.party_a) || t('calls.hidden'),
    number: x.party_a.name ? x.party_a.number ?? '' : '',
    other: partyText(x.party_b) || '—',
    text: x.error ? `${t('transcripts.why')} ${x.error}` : x.text || t('empty.transcript'),
    badges: (
      <>
        <Badge tone="muted">{t(`kind.${x.kind}`)}</Badge>
        {x.status === 'failed' || x.status === 'capped' ? <Badge tone="warn">{t(`transcripts.${x.status}`)}</Badge> : <MoodBadge mood={x.mood} />}
      </>
    ),
    at: when(x.at),
    length: clock(x.seconds),
  });
}

/** Every transcribed call and voicemail, newest first. */
export function Transcripts({ filter, onFilter }: { filter: TranscriptFilter; onFilter: (f: TranscriptFilter) => void }) {
  const t = useT('captainai');
  const toast = useToast();
  const toRow = useTranscriptRow();
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [size, setSize] = useState(25);
  const [stamp, setStamp] = useState(0);
  const [list, setList] = useState<List | null>(null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState('');
  const [picked, setPicked] = useState<string[]>([]);
  const [deleting, setDeleting] = useState(false);
  const failed = filter.show === 'failed';

  useEffect(() => {
    let current = true;
    const query = new URLSearchParams({ days: filter.days, from: filter.from, to: filter.to, kind: failed ? '' : filter.show, mood: failed ? '' : filter.mood, failed: failed ? '1' : '0', q, page: String(page), per_page: String(size) });
    void api('GET', `/api/v1/captainai/tenant/transcripts?${query.toString()}`).then((res) => {
      if (!current) return;
      setError(res.ok ? '' : formatApiError(res.data, t('transcripts.load_failed')));
      if (res.ok) setList(res.data as List);
      setPicked([]);
    });
    return () => {
      current = false;
    };
  }, [filter, q, page, size, stamp]);

  function change(patch: Partial<TranscriptFilter>): void {
    setPage(1);
    onFilter({ ...filter, ...patch });
  }

  async function remove(): Promise<void> {
    setDeleting(false);
    const res = await api('DELETE', '/api/v1/captainai/tenant/conversations', { ids: picked });
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('toast.delete_failed')));
      return;
    }
    toast.success(t('toast.deleted'));
    setPage(1);
    setStamp(stamp + 1);
  }

  const rows = list?.rows ?? [];
  const narrowed = q !== '' || filter.show !== '' || filter.mood !== '' || filter.from !== '' || filter.to !== '';
  return (
    <>
      <Filters
        active={narrowed || filter.days !== ALL_TRANSCRIPTS.days}
        onClear={() => {
          setQ('');
          change(ALL_TRANSCRIPTS);
        }}
      >
        <Search
          value={q}
          label={t('transcripts.search')}
          help={t('help.transcripts.search')}
          hint={t('transcripts.search_hint')}
          onChange={(text) => {
            setPage(1);
            setQ(text);
          }}
        />
        <Period value={filter} onChange={({ days, from, to }) => change({ days, from, to })} />
        <Field name="tr_show" label={t('transcripts.show')} help={t('help.transcripts.show')}>
          <select value={filter.show} onChange={(e) => change({ show: e.target.value })}>
            {['', 'call', 'voicemail', 'failed'].map((k) => (
              <option key={k} value={k}>
                {t(`transcripts.show.${k || 'all'}`)}
              </option>
            ))}
          </select>
        </Field>
        {failed ? null : (
          <Field name="tr_mood" label={t('col.sentiment')} help={t('help.col.sentiment')}>
            <select value={filter.mood} onChange={(e) => change({ mood: e.target.value })}>
              <option value="">{t('usage.all')}</option>
              {MOODS.map((m) => (
                <option key={m} value={m}>
                  {t(`sentiment.${m}`)}
                </option>
              ))}
            </select>
          </Field>
        )}
      </Filters>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!list ? (
        error ? null : <Spinner block />
      ) : rows.length === 0 ? (
        <EmptyState title={t(narrowed ? 'transcripts.no_match' : 'transcripts.empty')}>{t(narrowed ? 'transcripts.no_match_help' : 'transcripts.empty_help')}</EmptyState>
      ) : (
        <>
          {picked.length > 0 ? (
            <div>
              <Button variant="danger" onClick={() => setDeleting(true)}>
                {t('rows.delete', { n: picked.length })}
              </Button>
            </div>
          ) : null}
          <CallRows other="to" rows={rows.map(toRow)} onOpen={failed ? undefined : setOpen} picked={picked} onPick={setPicked} />
          <ListFooter
            page={list.page}
            size={size}
            total={list.total}
            onPage={setPage}
            onSize={(n) => {
              setPage(1);
              setSize(n);
            }}
          />
        </>
      )}
      {open ? <TranscriptDetails id={open} onClose={() => setOpen('')} /> : null}
      {deleting ? (
        <Confirm danger title={t('confirm.delete_title')} body={t('confirm.delete_body', { n: String(picked.length) })} confirmLabel={t('action.delete_selected')} onCancel={() => setDeleting(false)} onConfirm={() => void remove()} />
      ) : null}
    </>
  );
}
