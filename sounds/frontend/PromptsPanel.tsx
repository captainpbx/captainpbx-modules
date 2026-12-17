import { useEffect, useState } from 'react';
import { api, formatApiError, postMultipart } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  AudioPlayer,
  Badge,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  EmptyState,
  Field,
  Fields,
  MediaAuthorStudio,
  Modal,
  Table,
  Toggle,
  useToast,
  type MediaAuthorSaveResult,
} from '@captaincore/ui';
import './prompts.css';

type Prompt = {
  id: string;
  name: string;
  description: string | null;
  status: string;
  source: string;
  bytes: number | null;
  duration_ms: number | null;
  agent_pick: boolean;
  has_audio: boolean;
  stream_url: string;
};

type Props = {
  /** When set, open create modal immediately (from Announcements CTA). */
  openCreateToken?: number;
  onChanged?: () => void;
};

export function PromptsPanel({ openCreateToken = 0, onChanged }: Props) {
  const t = useT('sounds');
  const toast = useToast();
  const [prompts, setPrompts] = useState<Prompt[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Prompt | null | undefined>(undefined);
  const [confirmDelete, setConfirmDelete] = useState<Prompt | null>(null);
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [busy, setBusy] = useState(false);
  const [progress, setProgress] = useState<number | null>(null);
  const [ttsOn, setTtsOn] = useState(false);
  const [voices, setVoices] = useState<{ id: string; label: string; language: string }[]>([]);
  const [ttsText, setTtsText] = useState('');
  const [voice, setVoice] = useState('');
  const [agentPick, setAgentPick] = useState(false);

  async function reload(): Promise<void> {
    const res = await api('GET', '/api/v1/prompts');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'load_failed'));
    }
    setPrompts(Array.isArray(res.data.prompts) ? (res.data.prompts as Prompt[]) : []);
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
    api('GET', '/api/v1/prompts/tts')
      .then((res) => {
        if (!res.ok) return;
        setTtsOn(!!res.data.available);
        const next = Array.isArray(res.data.voices)
          ? (res.data.voices as { id: string; label: string; language: string }[])
          : [];
        setVoices(next);
        if (next[0]) setVoice(next[0].id);
      })
      .catch(() => undefined);
  }, []);

  useEffect(() => {
    if (openCreateToken > 0) {
      openCreate();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openCreateToken]);

  function openCreate(): void {
    setEdit(null);
    setName('');
    setDescription('');
    setProgress(null);
    setError('');
    setTtsText('');
    setAgentPick(false);
  }

  function openEdit(row: Prompt): void {
    setEdit(row);
    setName(row.name);
    setDescription(row.description ?? '');
    setProgress(null);
    setError('');
    setAgentPick(!!row.agent_pick);
  }

  async function saveMedia(result: MediaAuthorSaveResult): Promise<void> {
    const trimmed = name.trim();
    if (!trimmed) {
      throw new Error('Name is required');
    }
    if (!edit && !result.file) {
      throw new Error('Add audio via Upload or Record before saving');
    }
    setBusy(true);
    setProgress(result.file ? 0 : null);
    setError('');
    try {
      const fd = new FormData();
      fd.set('name', trimmed);
      fd.set('description', description);
      fd.set('agent_pick', agentPick ? '1' : '0');
      fd.set('source', result.file ? result.source : 'upload');
      if (result.file) fd.set('file', result.file);
      const url = edit ? `/api/v1/prompts/${edit.id}` : '/api/v1/prompts';
      const body = await postMultipart(url, fd, setProgress);
      toast.success(edit ? t('toast.prompt_updated') : t('toast.prompt_created'));
      const saved = body.prompt;
      if (saved && typeof saved === 'object' && typeof (saved as Prompt).id === 'string') {
        const row = saved as Prompt;
        setPrompts((prev) => {
          const next = prev.filter((p) => p.id !== row.id);
          next.push(row);
          next.sort((a, b) => a.name.localeCompare(b.name));
          return next;
        });
      }
      setEdit(undefined);
      await reload();
      onChanged?.();
    } finally {
      setBusy(false);
      setProgress(null);
    }
  }

  async function saveTts(): Promise<void> {
    const trimmed = name.trim();
    if (!trimmed) {
      throw new Error(t('label.name'));
    }
    setBusy(true);
    setError('');
    try {
      const url = edit ? `/api/v1/prompts/${edit.id}/tts` : '/api/v1/prompts/tts';
      const method = edit ? 'PATCH' : 'POST';
      const res = await api(method, url, {
        name: trimmed,
        text: ttsText,
        voice,
        description,
        agent_pick: agentPick,
      });
      if (!res.ok) {
        throw new Error(formatApiError(res.data, t('body.tts_failed')));
      }
      toast.success(edit ? t('toast.prompt_updated') : t('toast.prompt_created'));
      setEdit(undefined);
      await reload();
      onChanged?.();
    } finally {
      setBusy(false);
    }
  }

  async function removeConfirmed(): Promise<void> {
    const row = confirmDelete;
    if (!row) return;
    setConfirmDelete(null);
    try {
      const res = await api('DELETE', `/api/v1/prompts/${row.id}`);
      if (!res.ok) throw new Error(formatApiError(res.data, 'delete_failed'));
      toast.success(t('toast.prompt_deleted'));
      await reload();
      onChanged?.();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'delete_failed');
    }
  }

  return (
    <div className="sounds-panel">
      {error && edit === undefined ? <Alert tone="danger">{error}</Alert> : null}
      <div className="prompts-toolbar">
        <Button type="button" variant="primary" onClick={openCreate}>
          {t('action.add_prompt')}
        </Button>
      </div>
      {prompts.length === 0 ? (
        <EmptyState title={t('page.prompts_empty')}>{t('body.create_a_prompt_then_upload_or_record_a_greeting')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('label.name') },
            { key: 'status', header: t('header.status') },
            { key: 'audio', header: t('header.audio') },
            { key: 'actions', header: '' },
          ]}
          rows={prompts.map((p) => ({
            key: p.id,
            name: (
              <>
                <CellTitle>{p.name}</CellTitle>
                {p.description ? <CellSub>{p.description}</CellSub> : null}
              </>
            ),
            status: <Badge tone={p.has_audio ? 'ok' : 'muted'}>{p.status}</Badge>,
            audio: p.has_audio ? (
              <AudioPlayer src={p.stream_url} />
            ) : (
              <span className="prompts-muted">{t('text.no_file')}</span>
            ),
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(p)}>
                  {t('action.edit')}
                </Button>
                <Button type="button" variant="danger" onClick={() => setConfirmDelete(p)}>
                  {t('action.delete')}
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal
          size="lg"
          title={edit ? t('title.edit_prompt') : t('action.add_prompt')}
          hint={t('hint.upload_wav_mp3_webm_converted_on_the_applian')}
          onClose={() => {
            if (!busy) setEdit(undefined);
          }}
        >
          <MediaAuthorStudio
            filename={`${(name || 'prompt').replace(/[^a-zA-Z0-9._-]+/g, '_') || 'prompt'}.wav`}
            accept=".wav,.mp3,.m4a,.aac,.ogg,.webm,.flac,audio/*"
            requireAudio={!edit}
            existingUrl={edit?.has_audio ? edit.stream_url : null}
            existingLabel={edit ? edit.name : undefined}
            busy={busy}
            uploadProgress={progress}
            saveLabel={edit ? t('savelabel.save_prompt') : t('savelabel.create_prompt')}
            onCancel={() => setEdit(undefined)}
            onSave={saveMedia}
            speech={{
              label: t('prompts.tts'),
              disabled: busy || !ttsOn || ttsText.trim() === '' || name.trim() === '',
              onSave: saveTts,
              content: (
                <Fields>
                  {!ttsOn ? (
                    <p className="ax-media-studio__muted">
                      {t('body.tts_unavailable')}{' '}
                      <a href="/captain-ai-tenant">{t('link.captain_ai')}</a>
                    </p>
                  ) : null}
                  <Field name="tts_text" label={t('label.tts_text')} help={t('help.tts_text')}>
                    <textarea
                      rows={4}
                      maxLength={500}
                      value={ttsText}
                      onChange={(e) => setTtsText(e.target.value)}
                      disabled={busy || !ttsOn}
                    />
                  </Field>
                  {voices.length > 0 ? (
                    <Field name="tts_voice" label={t('label.tts_voice')}>
                      <select value={voice} onChange={(e) => setVoice(e.target.value)} disabled={busy}>
                        {voices.map((v) => (
                          <option key={v.id} value={v.id}>
                            {v.label}
                          </option>
                        ))}
                      </select>
                    </Field>
                  ) : null}
                </Fields>
              ),
            }}
            header={
              <Fields>
                <Field
                  name="name"
                  label={t('label.name')}
                  required
                  help={t('help.label_shown_when_picking_this_prompt_in_ivr_anno')}
                >
                  <input value={name} onChange={(e) => setName(e.target.value)} required disabled={busy} />
                </Field>
                <Field name="description" label={t('label.description')} help={t('help.optional_notes_for_operators_not_heard_by_caller')}>
                  <input value={description} onChange={(e) => setDescription(e.target.value)} disabled={busy} />
                </Field>
                <Field name="agent_pick" label={t('label.agent_pick')} help={t('help.agent_pick')}>
                  <Toggle checked={agentPick} onChange={setAgentPick} />
                </Field>
              </Fields>
            }
          />
        </Modal>
      ) : null}

      {confirmDelete ? (
        <Confirm
          title={t('confirm.delete_prompt_title')}
          body={t('confirm.delete_prompt_body', { name: confirmDelete.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirmDelete(null)}
          onConfirm={() => void removeConfirmed()}
        />
      ) : null}
    </div>
  );
}
