import { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, Tabs } from '@captaincore/ui';

type Visibility = 'personal' | 'public';

type Note = {
  id: string;
  body: string;
  visibility?: Visibility;
  is_critical: boolean;
  mine: boolean;
  author: string;
  created_at: string;
  updated_at: string;
};

type Filter = 'all' | Visibility;

function visibilityOf(note: Note): Visibility {
  if (note.visibility === 'public' || note.visibility === 'personal') {
    return note.visibility;
  }
  return note.is_critical ? 'public' : 'personal';
}

function formatWhen(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
}

type Translate = (key: string, vars?: Record<string, string | number>) => string;

function errorMessage(t: Translate, res: { status: number; data: Record<string, unknown> }, fallback: string): string {
  if (res.data.error === 'validation') {
    return t('notes.error_empty');
  }
  if (typeof res.data.message === 'string' && res.data.message !== '') {
    return res.data.message;
  }
  if (res.status === 404 || res.status === 500) {
    return t('notes.error_storage');
  }
  return fallback;
}

export function NotesPanel({ hint }: { hint?: string }) {
  const t = useT('systemwatch');
  const [notes, setNotes] = useState<Note[]>([]);
  const [total, setTotal] = useState(0);
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<Filter>('all');
  const [draft, setDraft] = useState('');
  const [draftVisibility, setDraftVisibility] = useState<Visibility>('personal');
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editBody, setEditBody] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async (q = '') => {
    const res = await api('GET', '/api/v1/systemwatch/notes' + (q.trim() !== '' ? '?q=' + encodeURIComponent(q.trim()) : ''));
    if (!res.ok) {
      setError(errorMessage(t, res, t('notes.error_load')));
      return;
    }
    setNotes(Array.isArray(res.data.notes) ? (res.data.notes as Note[]) : []);
    setTotal(typeof res.data.total === 'number' ? res.data.total : 0);
    setError(null);
  }, [t]);

  useEffect(() => {
    void load();
  }, [load]);

  const visible = useMemo(() => {
    if (filter === 'all') {
      return notes;
    }
    return notes.filter((note) => visibilityOf(note) === filter);
  }, [filter, notes]);

  async function saveNew(): Promise<void> {
    if (draft.trim() === '' || busy) {
      return;
    }
    setBusy(true);
    const res = await api('POST', '/api/v1/systemwatch/notes', { body: draft, visibility: draftVisibility });
    setBusy(false);
    if (!res.ok) {
      setError(errorMessage(t, res, t('notes.error_save')));
      return;
    }
    setDraft('');
    setDraftVisibility('personal');
    await load();
  }

  async function saveEdit(id: string): Promise<void> {
    if (editBody.trim() === '' || busy) {
      return;
    }
    setBusy(true);
    const res = await api('PATCH', '/api/v1/systemwatch/notes/' + id, { body: editBody });
    setBusy(false);
    if (!res.ok) {
      setError(errorMessage(t, res, t('notes.error_update')));
      return;
    }
    setEditingId(null);
    await load();
  }

  async function setVisibility(note: Note, visibility: Visibility): Promise<void> {
    if (!note.mine || busy || visibilityOf(note) === visibility) {
      return;
    }
    setBusy(true);
    const res = await api('PATCH', '/api/v1/systemwatch/notes/' + note.id, { visibility });
    setBusy(false);
    if (!res.ok) {
      setError(errorMessage(t, res, t('notes.error_update')));
      return;
    }
    await load();
  }

  async function remove(note: Note): Promise<void> {
    if (!note.mine || busy) {
      return;
    }
    setBusy(true);
    const res = await api('DELETE', '/api/v1/systemwatch/notes/' + note.id);
    setBusy(false);
    if (!res.ok) {
      setError(errorMessage(t, res, t('notes.error_delete')));
      return;
    }
    if (editingId === note.id) {
      setEditingId(null);
    }
    await load();
  }

  return (
    <div className="pulse-notes">
      <p className="pulse-notes-hint">
        {hint ?? t('notes.hint')}
      </p>
      <label className="pulse-notes-search">
        <span className="visually-hidden">{t('placeholder.search_notes')}</span>
        <input
          type="search"
          value={query}
          placeholder={t('placeholder.search_notes')}
          onChange={(e) => setQuery(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              void load(query);
            }
          }}
        />
        <Button className="pulse-notes-btn" viewOk onClick={() => void load(query)}>
          {t('notes.search')}
        </Button>
      </label>
      <div className="pulse-notes-compose">
        <textarea
          value={draft}
          onChange={(e) => setDraft(e.target.value)}
          placeholder={t('placeholder.write_a_note')}
          rows={3}
        />
        <div className="pulse-notes-actions">
          <Tabs
            size="sm"
            aria-label={t('aria-label.note_visibility')}
            tabs={[
              { id: 'personal', label: t('notes.personal') },
              { id: 'public', label: t('notes.public') },
            ]}
            current={draftVisibility}
            onChange={(id) => setDraftVisibility(id as Visibility)}
          />
          <Button variant="primary" className="pulse-notes-btn is-primary" disabled={busy || draft.trim() === ''} onClick={() => void saveNew()}>
            {t('notes.save')}
          </Button>
        </div>
      </div>
      {error ? <p className="pulse-notes-error">{error}</p> : null}
      <div className="pulse-notes-bar">
        <p className="pulse-notes-count">{total === 1 ? t('notes.count_one') : t('notes.count', { count: total })}</p>
        <Tabs
          size="sm"
          aria-label={t('aria-label.filter_notes')}
          tabs={[
            { id: 'all', label: t('notes.all') },
            { id: 'personal', label: t('notes.personal') },
            { id: 'public', label: t('notes.public') },
          ]}
          current={filter}
          onChange={(id) => setFilter(id as Filter)}
        />
      </div>
      <ul className="pulse-notes-list">
        {visible.length === 0 ? (
          <li className="pulse-notes-empty">{t('notes.empty')}</li>
        ) : (
          visible.map((note) => {
            const vis = visibilityOf(note);
            return (
              <li key={note.id} className={`pulse-note is-${vis}`}>
                {editingId === note.id ? (
                  <>
                    <textarea value={editBody} onChange={(e) => setEditBody(e.target.value)} rows={3} />
                    <div className="pulse-notes-actions">
                      <Button variant="primary" className="pulse-notes-btn is-primary" disabled={busy} onClick={() => void saveEdit(note.id)}>
                        {t('notes.save')}
                      </Button>
                      <Button className="pulse-notes-btn" viewOk onClick={() => setEditingId(null)}>
                        {t('notes.cancel')}
                      </Button>
                    </div>
                  </>
                ) : (
                  <>
                    <p className="pulse-note-body">{note.body}</p>
                    <div className="pulse-note-meta">
                      <span className={`pulse-note-badge is-${vis}`}>{vis === 'public' ? t('notes.public') : t('notes.personal')}</span>
                      <span>{note.author || t('notes.unknown_author')}</span>
                      <small>{formatWhen(note.updated_at)}</small>
                    </div>
                    {note.mine ? (
                      <div className="pulse-notes-actions">
                        <Button
                          className="pulse-notes-btn"
                          onClick={() => {
                            setEditingId(note.id);
                            setEditBody(note.body);
                          }}
                        >
                          {t('notes.edit')}
                        </Button>
                        <Button className="pulse-notes-btn" onClick={() => void setVisibility(note, vis === 'public' ? 'personal' : 'public')}>
                          {vis === 'public' ? t('notes.make_personal') : t('notes.make_public')}
                        </Button>
                        <Button variant="danger" className="pulse-notes-btn is-danger" onClick={() => void remove(note)}>
                          {t('notes.delete')}
                        </Button>
                      </div>
                    ) : (
                      <p className="pulse-note-shared">{t('notes.shared_from', { author: note.author || t('notes.another_user') })}</p>
                    )}
                  </>
                )}
              </li>
            );
          })
        )}
      </ul>
    </div>
  );
}
