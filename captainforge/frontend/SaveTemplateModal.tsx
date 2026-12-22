import { useMemo, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Modal } from '@captaincore/ui';
import { CodeText } from './CodeText';
import { contextBlanks, findCandidates, findCodeCandidates, withBlanks, withCodeBlanks, type Blank, type Part, type Target, type TemplateDraft } from './forge';

type Props = { part?: Part; draft: TemplateDraft; uploaded: boolean; targets: Target[]; onClose: () => void; onSaved: () => Promise<void> };

/** Saves text as an own template. Values that differ next time become questions. */
export function SaveTemplateModal({ part = 'config', draft, uploaded, targets, onClose, onSaved }: Props) {
  const t = useT('captainforge');
  const [name, setName] = useState(draft.name);
  const [description, setDescription] = useState(draft.description);
  const source = useMemo(() => (part === 'dialplan' ? contextBlanks(draft.text) : draft.text), [part, draft.text]);
  const candidates = useMemo(() => (part === 'config' ? findCandidates(source, targets) : findCodeCandidates(source, part)), [part, source, targets]);
  const [questions, setQuestions] = useState<Record<string, string>>(() =>
    Object.fromEntries(candidates.filter((c) => c.suggested).map((c) => [c.id, question(c.type, c.name)])),
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  function question(type: string, key: string): string {
    if (type === 'target') {
      const number = /_(\d+)$/.exec(key)?.[1];
      return number ? `${t('save.who')} (${number})` : t('save.who');
    }
    const words = key.replace(/_/g, ' ');
    return words.charAt(0).toUpperCase() + words.slice(1);
  }

  const chosen = candidates.filter((c) => questions[c.id] !== undefined);
  const text = part === 'config' ? withBlanks(source, chosen) : withCodeBlanks(source, chosen);

  async function save(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    const fields: Blank[] = [...draft.fields, ...chosen.map((c) => ({ name: c.name, label: (questions[c.id] ?? '').trim(), type: c.type }))];
    const res = await api('POST', '/api/v1/captainforge/templates', { part, name, description, file: draft.file, text, fields, results: draft.results ?? [] });
    setBusy(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.save_template')));
      return;
    }
    await onSaved();
  }

  return (
    <Modal title={t(uploaded ? 'save.title_upload' : 'save.title')} hint={t(uploaded ? 'save.hint_upload' : part === 'config' ? 'save.hint' : 'save.hint_item')} size="lg" onClose={onClose}>
      <form onSubmit={(e) => void save(e)}>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <Fields>
          <Field name="name" label={t('save.name')} help={t(part === 'config' ? 'save.name_help' : 'save.name_help_item')}>
            <input required maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />
          </Field>
          <Field name="description" label={t('save.about')} help={t('save.about_help')}>
            <input maxLength={255} value={description} onChange={(e) => setDescription(e.target.value)} />
          </Field>
        </Fields>
        {candidates.length > 0 ? (
          <fieldset className="fg-blanks">
            <legend className="fg-label">{t('save.blanks')}</legend>
            <p className="fg-note">{t('save.blanks_help')}</p>
            {candidates.map((c) => (
              <div key={c.id} className="fg-blank">
                <label>
                  <input
                    type="checkbox"
                    checked={questions[c.id] !== undefined}
                    onChange={(e) =>
                      setQuestions((old) => {
                        const { [c.id]: _gone, ...others } = old;
                        return e.target.checked ? { ...others, [c.id]: question(c.type, c.name) } : others;
                      })
                    }
                  />
                  <code>{c.shown}</code>
                </label>
                {questions[c.id] !== undefined ? (
                  <input
                    required
                    maxLength={80}
                    aria-label={t('save.question', { value: c.shown })}
                    value={questions[c.id]}
                    onChange={(e) => setQuestions((old) => ({ ...old, [c.id]: e.target.value }))}
                  />
                ) : null}
              </div>
            ))}
          </fieldset>
        ) : null}
        <p className="fg-label">{t('save.preview')}</p>
        <CodeText value={text} label={t('save.preview')} />
        <div className="fg-actions">
          <Button type="submit" variant="primary" busy={busy}>{t('save.submit')}</Button>
          <Button viewOk onClick={onClose}>{t('action.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}
