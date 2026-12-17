import { useEffect, useState } from 'react';
import { api, postMultipart } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, MediaAuthorStudio, Modal, Page, Table, Toggle, useToast, type MediaAuthorSaveResult, usePageLoading } from '@captaincore/ui';
import './moh.css';

export const routePath = '/moh';

type MohFile = { id: string; filename: string; bytes: number | null };
type MohClass = {
  id: string;
  name: string;
  class_key: string;
  sort: string;
  is_default: boolean;
  enabled: boolean;
  asterisk_class: string;
  files: MohFile[];
  notes?: string;
};

export function MohPage() {
  const t = useT('moh');
  const toast = useToast();
  const [classes, setClasses] = useState<MohClass[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<MohClass | null | undefined>(undefined);
  const [form, setForm] = useState({
    name: '',
    class_key: '',
    sort: 'alpha',
    is_default: false,
    enabled: true,
    notes: '',
  });
  const [busy, setBusy] = useState(false);
  const [progress, setProgress] = useState<number | null>(null);

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<MohClass[]> {
    try {
    const res = await api('GET', '/api/v1/moh/classes');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'load_failed'));
    }
    const list = Array.isArray(res.data.classes) ? (res.data.classes as MohClass[]) : [];
    setClasses(list);
    return list;
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  function openCreate(): void {
    setEdit(null);
    setForm({
      name: '',
      class_key: '',
      sort: 'alpha',
      is_default: classes.length === 0,
      enabled: true,
      notes: '',
    });
    setProgress(null);
    setError('');
  }

  function openEdit(row: MohClass): void {
    setEdit(row);
    setForm({
      name: row.name,
      class_key: row.class_key,
      sort: row.sort === 'random' ? 'random' : 'alpha',
      is_default: row.is_default,
      enabled: row.enabled,
      notes: row.notes ?? '',
    });
    setProgress(null);
    setError('');
  }

  async function saveAll(result: MediaAuthorSaveResult): Promise<void> {
    const name = form.name.trim();
    if (!name) {
      throw new Error('Name is required');
    }
    setBusy(true);
    setProgress(result.file ? 0 : null);
    try {
      const fd = new FormData();
      fd.set('name', name);
      fd.set('class_key', form.class_key.trim());
      fd.set('sort', form.sort === 'random' ? 'random' : 'alpha');
      fd.set('is_default', form.is_default ? '1' : '0');
      fd.set('enabled', form.enabled ? '1' : '0');
      fd.set('notes', form.notes);
      if (result.file) {
        fd.set('file', result.file);
      }
      const url = edit ? `/api/v1/moh/classes/${edit.id}` : '/api/v1/moh/classes';
      const body = await postMultipart(url, fd, setProgress);
      const saved = body.class as MohClass | undefined;
      toast.success(edit ? t('msg.music_on_hold_saved') : t('msg.music_on_hold_class_created'));
      const list = await reload();
      if (saved?.id) {
        const fresh = list.find((c) => c.id === saved.id);
        if (fresh && result.file) {
          // Stay open so more tracks can be added in the same editor.
          openEdit(fresh);
          setProgress(null);
          return;
        }
      }
      setEdit(undefined);
    } finally {
      setBusy(false);
      setProgress(null);
    }
  }

  async function removeFile(fileId: string, filename: string): Promise<void> {
    if (!edit) return;
    if (!(await askFirst(t('msg.remove_from_this_class', { filename: String(filename) }), { label: t('label.remove') }))) return;
    const res = await api('DELETE', `/api/v1/moh/classes/${edit.id}/files/${fileId}`);
    if (!res.ok) throw new Error(String(res.data.error ?? 'delete_failed'));
    toast.success(t('toast.track_removed'));
    const list = await reload();
    const fresh = list.find((c) => c.id === edit.id);
    if (fresh) openEdit(fresh);
  }

  async function remove(row: MohClass): Promise<void> {
    if (!(await askFirst(t('msg.delete_moh_class', { name: String(row.name) })))) return;
    const res = await api('DELETE', `/api/v1/moh/classes/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success(t('toast.deleted'));
    if (edit?.id === row.id) setEdit(undefined);
    await reload();
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button variant="primary" onClick={openCreate}>
          {t('action.add_class')}
        </Button>
      }
    >
      {error && edit === undefined ? <Alert tone="danger">{error}</Alert> : null}
      {classes.length === 0 ? (
        <EmptyState title={t('page.title_2')} body={t('body.create_a_class_and_add_hold_tracks_in_the_same_e')} />
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('header.class') },
            { key: 'files', header: t('header.audio') },
            { key: 'flags', header: '' },
            { key: 'actions', header: '' },
          ]}
          rows={classes.map((c) => ({
            key: c.id,
            name: (
              <>
                <CellTitle>{c.name}</CellTitle>
                <CellSub>{c.asterisk_class}</CellSub>
              </>
            ),
            files:
              c.files.length === 0 ? (
                <span className="moh-muted">{t('text.no_tracks_yet')}</span>
              ) : (
                <span>
                  {t(c.files.length === 1 ? 'tracks.one' : 'tracks.many', { count: String(c.files.length) })}
                  {c.sort === 'random' ? <CellSub>{t('tracks.shuffle')}</CellSub> : null}
                </span>
              ),
            flags: (
              <span className="moh-flags">
                {c.is_default ? <Badge>{t('text.default')}</Badge> : null}
                {!c.enabled ? <Badge tone="muted">{t('text.off')}</Badge> : null}
              </span>
            ),
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(c)}>
                  {t('text.edit')}
                </Button>
                <Button type="button" variant="danger" onClick={() => void remove(c)}>
                  {t('text.delete')}
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal
          size="lg"
          title={edit ? t('title.edit', { name: String(edit.name) }) : t('title.add_music_on_hold_class')}
          hint={t('hint.class_settings_and_audio_in_one_step_upload')}
          onClose={() => {
            if (!busy) setEdit(undefined);
          }}
        >
          <MediaAuthorStudio
            key={edit ? `${edit.id}-${edit.files.length}` : 'moh-new'}
            filename={`moh-${(form.class_key || form.name || 'track').replace(/[^a-zA-Z0-9._-]+/g, '_')}.wav`}
            formatHelp={t('formathelp.recommended_pcm_wav_8_khz_mono_16_bit_keep_e')}
            tracks={
              edit
                ? edit.files.map((f) => ({
                    id: f.id,
                    name: f.filename,
                    bytes: f.bytes,
                  }))
                : []
            }
            onRemoveTrack={
              edit
                ? (id) => {
                    const f = edit.files.find((x) => x.id === id);
                    if (f) return removeFile(f.id, f.filename);
                  }
                : undefined
            }
            shuffle={form.sort === 'random'}
            onShuffleChange={(on) => setForm({ ...form, sort: on ? 'random' : 'alpha' })}
            busy={busy}
            uploadProgress={progress}
            saveLabel={edit ? t('savelabel.save') : t('savelabel.create')}
            onCancel={() => setEdit(undefined)}
            onSave={saveAll}
            header={
              <Fields>
                <Field
                  name="name"
                  label={t('label.name')}
                  required
                  help={t('help.friendly_label_shown_when_picking_hold_music_on_')}
                >
                  <input
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                    required
                    disabled={busy}
                  />
                </Field>
                <Field
                  name="class_key"
                  label={t('label.key')}
                  help={t('help.short_lowercase_id_letters_numbers_hyphens_leave')}
                >
                  <input
                    value={form.class_key}
                    onChange={(e) => setForm({ ...form, class_key: e.target.value })}
                    placeholder={t('placeholder.auto_from_name')}
                    disabled={busy}
                  />
                </Field>
                <Field
                  name="is_default"
                  label={t('label.tenant_default')}
                  help={t('help.when_an_extension_or_route_does_not_pick_a_class')}
                >
                  <Toggle
                    checked={form.is_default}
                    onChange={(v) => setForm({ ...form, is_default: v })}
                    disabled={busy}
                  />
                </Field>
                <Field
                  name="enabled"
                  label={t('label.enabled')}
                  help={t('help.disabled_classes_are_not_written_into_asterisk_m')}
                >
                  <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} disabled={busy} />
                </Field>
                <Field name="notes" label={t('label.notes')} help={t('help.optional_operator_notes_not_heard_by_callers')}>
                  <input
                    value={form.notes}
                    onChange={(e) => setForm({ ...form, notes: e.target.value })}
                    disabled={busy}
                  />
                </Field>
              </Fields>
            }
          />
        </Modal>
      ) : null}
    </Page>
  );
}
