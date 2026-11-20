import { useCallback, useEffect, useState } from 'react';
import { api, postMultipart } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  AudioPlayer,
  Badge,
  Button,
  Confirm,
  MediaAuthorStudio,
  Modal,
  Spinner,
  type MediaAuthorSaveResult,
} from '@captaincore/ui';
import './voicemail.css';

const SLOTS = ['unavailable', 'busy', 'name', 'temporary'] as const;
type SlotId = (typeof SLOTS)[number];
type GreetingSource = 'phone' | 'upload' | 'record';

type Greeting = {
  slot: SlotId;
  asterisk_file: string;
  recorded: boolean;
  source: GreetingSource | null;
  bytes: number;
  duration_ms: number;
  updated_at: string | null;
  audio_url: string | null;
};

type Payload = {
  greetings: Greeting[];
  temporary_active: boolean;
  record_hint: { code: string; enabled: boolean };
};

type Props = {
  /** Own mailbox (`/api/v1/voicemail/mailbox/greetings`). Portal only. */
  basePath: string;
};

function asPayload(data: Record<string, unknown>): Payload | null {
  const greetings = data.greetings;
  const hint = data.record_hint;
  if (!Array.isArray(greetings) || hint === null || typeof hint !== 'object') {
    return null;
  }
  const rec = hint as Record<string, unknown>;
  return {
    greetings: greetings as Greeting[],
    temporary_active: Boolean(data.temporary_active),
    record_hint: {
      code: typeof rec.code === 'string' && rec.code !== '' ? rec.code : '*97',
      enabled: rec.enabled !== false,
    },
  };
}

export function GreetingSlots({ basePath }: Props) {
  const t = useT('voicemail');
  const [payload, setPayload] = useState<Payload | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState<string | null>(null);
  const [pendingClear, setPendingClear] = useState<SlotId | null>(null);
  const [authoring, setAuthoring] = useState<{ slot: SlotId; tab: 'upload' | 'record' } | null>(null);
  const [progress, setProgress] = useState<number | null>(null);

  const load = useCallback(
    async (refresh = false): Promise<void> => {
      if (refresh) {
        setBusy('refresh');
      }
      try {
        const res = refresh ? await api('POST', basePath, {}) : await api('GET', basePath);
        if (!res.ok) {
          setError(res.status === 404 ? t('greet.no_mailbox') : t('greet.failed'));
          setPayload(null);
          return;
        }
        const next = asPayload(res.data);
        if (next === null) {
          setError(t('greet.failed'));
          return;
        }
        setPayload(next);
        setError(null);
      } finally {
        setBusy(null);
        setLoading(false);
      }
    },
    [basePath, t],
  );

  useEffect(() => {
    setLoading(true);
    void load(false);
  }, [load]);

  async function saveFile(slot: SlotId, file: File, source: 'upload' | 'record'): Promise<void> {
    setBusy(slot);
    setProgress(0);
    setError(null);
    try {
      const fd = new FormData();
      fd.set('file', file);
      fd.set('source', source);
      const body = await postMultipart(`${basePath}/${slot}`, fd, setProgress);
      const next = asPayload(body);
      if (next) {
        setPayload(next);
      } else {
        await load(false);
      }
      setAuthoring(null);
    } catch {
      setError(t('greet.failed'));
      throw new Error(t('greet.failed'));
    } finally {
      setBusy(null);
      setProgress(null);
    }
  }

  async function saveMedia(result: MediaAuthorSaveResult): Promise<void> {
    if (!authoring) {
      return;
    }
    if (!result.file) {
      setAuthoring(null);
      return;
    }
    const source = result.source === 'record' ? 'record' : 'upload';
    await saveFile(authoring.slot, result.file, source);
  }

  async function clearSlot(slot: SlotId): Promise<void> {
    setBusy(slot);
    const res = await api('DELETE', `${basePath}/${slot}`, {});
    setBusy(null);
    if (!res.ok) {
      setError(t('greet.failed'));
      return;
    }
    const next = asPayload(res.data);
    if (next) {
      setPayload(next);
    } else {
      await load(false);
    }
  }

  if (loading && payload === null) {
    return <Spinner block />;
  }
  if (error && payload === null) {
    return <Alert tone="warning">{error}</Alert>;
  }
  if (payload === null) {
    return null;
  }

  const hint = payload.record_hint;
  const lede = hint.enabled
    ? t('greet.portal_hint', { code: hint.code })
    : t('greet.portal_hint_nophone');
  const authorRow = authoring ? payload.greetings.find((g) => g.slot === authoring.slot) : null;

  return (
    <div className="vm-greet vm-greet--portal">
      <p className="vm-greet__lede">{lede}</p>
      {payload.temporary_active ? <Alert tone="warning">{t('greet.temp_on')}</Alert> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="vm-greet__toolbar">
        <h3 className="vm-greet__title">{t('greet.list_title')}</h3>
        <Button variant="secondary" disabled={busy !== null} onClick={() => void load(true)}>
          {busy === 'refresh' ? t('greet.refreshing') : t('greet.refresh')}
        </Button>
      </div>
      <ul className="vm-greet__list">
        {SLOTS.map((id) => {
          const row = payload.greetings.find((g) => g.slot === id);
          const recorded = Boolean(row?.recorded);
          const source = row?.source;
          return (
            <li key={id} className={`vm-greet__card${recorded ? ' is-recorded' : ''}`}>
              <div className="vm-greet__head">
                <div>
                  <strong>{t(`greet.slot.${id}`)}</strong>
                  {recorded ? (
                    <Badge tone="ok">{t('greet.recorded')}</Badge>
                  ) : (
                    <Badge>{t('greet.empty')}</Badge>
                  )}
                  {recorded && source === 'phone' ? <Badge>{t('greet.source_phone')}</Badge> : null}
                  {recorded && source === 'upload' ? <Badge>{t('greet.source_upload')}</Badge> : null}
                  {recorded && source === 'record' ? <Badge>{t('greet.source_record')}</Badge> : null}
                </div>
                <p className="vm-greet__help">{t(`greet.slot.${id}_help`)}</p>
              </div>
              {recorded && row?.audio_url ? (
                <AudioPlayer fetchUrl={row.audio_url} durationMs={row.duration_ms} />
              ) : null}
              <div className="vm-greet__actions">
                <Button
                  variant="primary"
                  disabled={busy !== null}
                  onClick={() => setAuthoring({ slot: id, tab: 'record' })}
                >
                  {t('greet.record')}
                </Button>
                <Button
                  variant="ghost"
                  disabled={busy !== null}
                  onClick={() => setAuthoring({ slot: id, tab: 'upload' })}
                >
                  {t('greet.upload')}
                </Button>
                {recorded ? (
                  <Button
                    variant="danger"
                    disabled={busy !== null}
                    onClick={() => setPendingClear(id)}
                  >
                    {t('greet.delete')}
                  </Button>
                ) : null}
              </div>
            </li>
          );
        })}
      </ul>
      {authoring ? (
        <Modal
          size="lg"
          title={t('greet.author_title', { slot: t(`greet.slot.${authoring.slot}`) })}
          hint={t('greet.author_hint')}
          onClose={() => {
            if (busy === null) {
              setAuthoring(null);
            }
          }}
        >
          <MediaAuthorStudio
            key={`${authoring.slot}-${authoring.tab}`}
            initialTab={authoring.tab}
            filename={`${authoring.slot}.wav`}
            accept=".wav,.mp3,.m4a,.aac,.ogg,.webm,.flac,audio/*"
            requireAudio={!authorRow?.recorded}
            existingUrl={authorRow?.recorded ? authorRow.audio_url : null}
            existingLabel={t(`greet.slot.${authoring.slot}`)}
            busy={busy === authoring.slot}
            uploadProgress={progress}
            saveLabel={t('greet.save')}
            cancelLabel={t('greet.record_cancel')}
            onCancel={() => setAuthoring(null)}
            onSave={saveMedia}
          />
        </Modal>
      ) : null}
      {pendingClear ? (
        <Confirm
          title={t('greet.delete_confirm_title')}
          body={t('greet.delete_confirm_body')}
          confirmLabel={t('greet.delete')}
          danger
          onCancel={() => setPendingClear(null)}
          onConfirm={() => {
            const slot = pendingClear;
            setPendingClear(null);
            void clearSlot(slot);
          }}
        />
      ) : null}
    </div>
  );
}
