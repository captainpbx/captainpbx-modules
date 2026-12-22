import { useMemo, useRef, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Field, Fields, Page, Tabs, askFirst, useToast } from '@captaincore/ui';
import { CodeText } from './CodeText';
import { ALL_PHONES, ALL_TRUNKS, exportTemplate, fillText, importTemplate, type Blank, type Part, type Target, type Template, type TemplateDraft } from './forge';
import { COMMENTS } from './items';

type Props = {
  part?: Part;
  ready: Template[];
  own: Template[];
  targets: Target[];
  onClose: () => void;
  onAdd: (file: string, text: string, results: string[], name: string) => Promise<void>;
  onUpload: (draft: TemplateDraft) => void;
  onDeleted: () => Promise<void>;
};

function firstValues(template: Template): Record<string, string> {
  return Object.fromEntries(template.fields.map((f) => [f.name, f.default ?? '']));
}

export function TemplatePicker({ part = 'config', ready, own, targets, onClose, onAdd, onUpload, onDeleted }: Props) {
  const t = useT('captainforge');
  const toast = useToast();
  const [tab, setTab] = useState('ready');
  const [picked, setPicked] = useState<Template | null>(null);
  const [values, setValues] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const upload = useRef<HTMLInputElement>(null);

  const isOwn = tab === 'own';
  const shown = isOwn ? own : ready.filter((x) => !x.starter);
  /** Words that differ per page. */
  const say = (key: string, more?: Record<string, string>): string => t(part === 'config' ? key : `${key}.${part}`, more);
  const title = (x: Template): string => x.name ?? t(`tpl.${x.id}`);
  const about = (x: Template): string => x.description ?? t(`tpl.${x.id}.about`);
  const preview = useMemo(() => (picked ? fillText(picked, values, targets).split('{{context}}').join(`my-${picked.id.length === 26 ? 'copy' : picked.id}`) : ''), [picked, values, targets]);

  function pick(next: Template): void {
    setPicked(next);
    setValues(firstValues(next));
    setError(null);
  }

  async function add(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (!picked) {
      return;
    }
    setBusy(true);
    setError(null);
    const res = await api('POST', `/api/v1/captainforge/templates/${picked.id}/fill`, { values });
    if (!res.ok) {
      setBusy(false);
      setError(formatApiError(res.data, t('error.add')));
      return;
    }
    await onAdd(String(res.data.file), String(res.data.text), (res.data.results ?? []) as string[], title(picked));
    setBusy(false);
  }

  async function remove(x: Template): Promise<void> {
    if (!(await askFirst(t('own.delete_ask', { name: title(x) })))) {
      return;
    }
    const res = await api('DELETE', `/api/v1/captainforge/templates/${x.id}`);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('error.delete')));
      return;
    }
    setPicked(null);
    toast.success(t('toast.template_deleted'));
    await onDeleted();
  }

  function download(x: Template): void {
    const url = URL.createObjectURL(new Blob([exportTemplate({ name: title(x), description: about(x), file: x.file, text: x.text, fields: x.fields, results: x.results }, part)], { type: 'application/json' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `${title(x).replace(/[^A-Za-z0-9]+/g, '-').toLowerCase() || 'template'}.json`;
    link.click();
    URL.revokeObjectURL(url);
  }

  async function read(file: File | undefined): Promise<void> {
    const draft = file && file.size < 200_000 ? importTemplate(await file.text(), part) : null;
    if (draft === null) {
      toast.error(t('error.upload'));
      return;
    }
    onUpload(draft);
  }

  return (
    <Page
      title={t('templates.title')}
      lede={say('templates.lede')}
      back={{ label: say('templates.back'), onClick: onClose }}
      actions={
        isOwn ? (
          <>
            <input
              ref={upload}
              type="file"
              accept=".json,application/json"
              hidden
              aria-label={t('own.upload')}
              onChange={(e) => {
                const file = e.target.files?.[0];
                e.target.value = '';
                void read(file);
              }}
            />
            <Button onClick={() => upload.current?.click()}>{t('own.upload')}</Button>
          </>
        ) : undefined
      }
    >
      <Tabs
        variant="line"
        fullWidth={false}
        aria-label={t('templates.title')}
        tabs={[
          { id: 'ready', label: t('templates.ready') },
          { id: 'own', label: t('templates.own'), badge: own.length || undefined },
        ]}
        current={tab}
        onChange={(next) => {
          setTab(next);
          setPicked(null);
        }}
      />
      <div className="fg-pick">
        {shown.length === 0 ? (
          <EmptyState title={t('own.empty')}>{say('own.empty_hint')}</EmptyState>
        ) : (
          <ul className="fg-tiles">
            {shown.map((x) => (
              <li key={x.id}>
                <button type="button" className={`fg-tile ax-view-ok${picked?.id === x.id ? ' is-on' : ''}`} aria-pressed={picked?.id === x.id} onClick={() => pick(x)}>
                  <strong>{title(x)}</strong>
                  <span>{about(x)}</span>
                  {part === 'config' ? <code>{x.file}</code> : x.results?.length ? <code>{t('answers.of', { list: x.results.join(', ') })}</code> : null}
                </button>
              </li>
            ))}
          </ul>
        )}
        <section className="ax-panel fg-fill" aria-live="polite">
          {picked ? (
            <form onSubmit={(e) => void add(e)}>
              <h2>{title(picked)}</h2>
              {error ? <Alert tone="danger">{error}</Alert> : null}
              <Fields>
                {picked.fields.map((field) => (
                  <Field key={field.name} name={field.name} label={field.label ?? t(`tpl.${picked.id}.${field.name}`)} help={isOwn ? t(`own.help_${field.type}`) : t(field.type === 'target' ? 'own.help_target' : `tpl.${picked.id}.${field.name}.help`)}>
                    {blankInput(field)}
                  </Field>
                ))}
              </Fields>
              <p className="fg-label">{say('templates.preview', { file: `${picked.file}_custom.conf` })}</p>
              <CodeText value={preview} comments={part === 'agi' ? COMMENTS[picked.file] ?? [] : undefined} label={say('templates.preview', { file: `${picked.file}_custom.conf` })} />
              <div className="fg-actions">
                <Button type="submit" variant="primary" busy={busy}>{say('templates.add')}</Button>
                {isOwn ? (
                  <>
                    <Button viewOk onClick={() => download(picked)}>{t('own.download')}</Button>
                    <Button variant="danger" onClick={() => void remove(picked)}>{t('own.delete')}</Button>
                  </>
                ) : null}
              </div>
              <p className="fg-note">{say('templates.add_note')}</p>
            </form>
          ) : (
            <EmptyState title={t('templates.choose')}>{t('templates.choose_hint')}</EmptyState>
          )}
        </section>
      </div>
    </Page>
  );

  function blankInput(field: Blank) {
    const value = values[field.name] ?? '';
    const set = (next: string): void => setValues((old) => ({ ...old, [field.name]: next }));
    if (field.type === 'target') {
      const trunks = targets.filter((x) => x.kind === 'trunk');
      const phones = targets.filter((x) => x.kind === 'phone');
      const option = (x: Target) => <option key={x.id} value={x.id}>{x.organization ? `${x.label} (${x.organization})` : x.label}</option>;
      return (
        <select value={value} required onChange={(e) => set(e.target.value)}>
          <option value="">{t('target.choose')}</option>
          {trunks.length > 0 ? (
            <optgroup label={t('target.trunks')}>
              <option value={ALL_TRUNKS}>{t('target.all_trunks')}</option>
              {trunks.map(option)}
            </optgroup>
          ) : null}
          {phones.length > 0 ? (
            <optgroup label={t('target.phones')}>
              <option value={ALL_PHONES}>{t('target.all_phones')}</option>
              {phones.map(option)}
            </optgroup>
          ) : null}
        </select>
      );
    }
    if (field.type === 'choice') {
      return (
        <select value={value} onChange={(e) => set(e.target.value)}>
          {(field.options ?? []).map((x) => {
            const key = `tpl.${picked?.id}.${field.name}.${x}`;
            const words = t(key);
            return <option key={x} value={x}>{words === key ? x.split(',').join(', ') : words}</option>;
          })}
        </select>
      );
    }
    return field.type === 'number' ? (
      <input type="number" required value={value} min={field.min ?? 0} max={field.max} onChange={(e) => set(e.target.value)} />
    ) : (
      <input required maxLength={200} value={value} onChange={(e) => set(e.target.value)} />
    );
  }
}
