import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Modal, Page, Toggle, askFirst, useToast, useViewOnly } from '@captaincore/ui';
import { CodeText } from './CodeText';
import { Problems } from './Problems';
import { ScriptSettings } from './ScriptSettings';
import { LastCalls, TryScript } from './TryScript';
import { formOf, sameForm, withAnswer, type Form, type Item, type ItemSaved, type Kind, type Organization } from './items';
import type { Problem } from './forge';

type Props = {
  kind: Kind;
  /** Null for a new one. */
  item: Item | null;
  /** What to start with when it is new. */
  start: Form;
  organizations: Organization[];
  languages: string[] | null;
  onClose: () => void;
  onSaved: (id: string) => Promise<void>;
  onDeleted: () => Promise<void>;
  onTemplate: (form: Form) => void;
  onGo?: (path: string) => void;
};

export function ItemEditor({ kind, item, start, organizations, languages, onClose, onSaved, onDeleted, onTemplate, onGo }: Props) {
  const t = useT('captainforge');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const saved = useMemo(() => (item ? formOf(item) : start), [item, start]);
  const [form, setForm] = useState<Form>(saved);
  const [word, setWord] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [problems, setProblems] = useState<Problem[]>([]);
  const [warnings, setWarnings] = useState<Problem[] | null>(null);
  const [asking, setAsking] = useState(false);
  const [password, setPassword] = useState('');
  const top = useRef<HTMLDivElement>(null);

  useEffect(() => setForm(saved), [saved]);

  const dirty = !sameForm(form, saved) || (item === null && (form.contents !== '' || (form.settings.url ?? '') !== ''));
  const badLines = useMemo(() => new Set(problems.map((p) => p.line).filter((n) => n > 0)), [problems]);
  const title = item?.name ?? t(`new.${form.way}`);

  useEffect(() => {
    if (!dirty) {
      return;
    }
    const warn = (event: BeforeUnloadEvent): void => event.preventDefault();
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  function change(next: Partial<Form>): void {
    setForm((now) => ({ ...now, ...next }));
    if (next.contents !== undefined) {
      setProblems([]);
    }
  }

  function addAnswer(): void {
    const next = withAnswer(form.results, word);
    if (next) {
      change({ results: next });
      setWord('');
    }
  }

  function report(text: string | null, found: Problem[]): void {
    setError(text);
    setProblems(found);
    window.setTimeout(() => top.current?.focus(), 0);
  }

  async function send(accept: boolean, results = form.results): Promise<void> {
    setBusy(true);
    setError(null);
    setWarnings(null);
    const body = { ...form, results, ...(item ? { version: item.version } : {}), ...(kind === 'dialplan' ? { password, accept_warnings: accept } : {}) };
    const res = await api(item ? 'PUT' : 'POST', `/api/v1/captainforge/${kind}${item ? `/${item.id}` : ''}`, body);
    setBusy(false);
    const wrongPassword = !res.ok && typeof res.data.fields === 'object' && res.data.fields !== null && 'password' in res.data.fields;
    if (wrongPassword) {
      setError(formatApiError(res.data, t('error.save')));
      return;
    }
    setAsking(false);
    if (!res.ok) {
      setPassword('');
      report(formatApiError(res.data, t('error.save')), []);
      return;
    }
    const result = res.data as unknown as ItemSaved;
    if (result.status === 'warning') {
      setWarnings(result.warnings);
      return;
    }
    setPassword('');
    if (result.status === 'blocked') {
      report(null, result.problems);
      return;
    }
    if (result.status === 'saved') {
      toast.info(t('toast.saved'), t('toast.saved_next'));
    } else {
      toast.success(t('toast.item_applied'));
    }
    await onSaved(result.id ?? item?.id ?? '');
  }

  function save(event: FormEvent): void {
    event.preventDefault();
    // A word that was typed but not added counts too.
    const results = withAnswer(form.results, word) ?? form.results;
    addAnswer();
    if (kind === 'dialplan') {
      setError(null);
      setAsking(true);
      return;
    }
    void send(false, results);
  }

  async function remove(): Promise<void> {
    if (!item || !(await askFirst(t('item.delete_ask', { name: item.name })))) {
      return;
    }
    setBusy(true);
    const res = await api('DELETE', `/api/v1/captainforge/${kind}/${item.id}`);
    setBusy(false);
    if (!res.ok) {
      report(formatApiError(res.data, t('error.delete_item')), []);
      return;
    }
    toast.success(t('toast.item_deleted'));
    await onDeleted();
  }

  const answers = (
    <section className="ax-panel">
      <h2>{t('answers.title')}</h2>
      <p className="fg-note">{t(`answers.note_${kind}`)}</p>
      <ul className="fg-chips">
        {form.results.map((x) => (
          <li key={x}>
            <code>{x}</code>
            {viewOnly ? null : (
              <button type="button" aria-label={t('answers.remove', { answer: x })} onClick={() => change({ results: form.results.filter((y) => y !== x) })}>
                ×
              </button>
            )}
          </li>
        ))}
        <li className="is-fixed"><code>{t('step.failed')}</code></li>
      </ul>
      <div className="fg-add">
        <input
          aria-label={t('answers.new')}
          placeholder={t('answers.new')}
          maxLength={24}
          value={word}
          onChange={(e) => setWord(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              e.preventDefault();
              addAnswer();
            }
          }}
        />
        <Button disabled={withAnswer(form.results, word) === null} onClick={addAnswer}>{t('answers.add')}</Button>
      </div>
      <p className="fg-note">{t('answers.rule')}</p>
    </section>
  );

  const who = (
    <section className="ax-panel">
      <h2>{t('who.title')}</h2>
      <Fields compact>
        <Field name="everyone" label={t('who.everyone')} help={t('who.help')}>
          <Toggle checked={form.everyone} onChange={(everyone) => change({ everyone })} />
        </Field>
      </Fields>
      {form.everyone ? null : (
        <fieldset className="fg-orgs">
          <legend className="fg-label">{t('who.choose')}</legend>
          {organizations.map((o) => (
            <label key={o.id}>
              <input
                type="checkbox"
                checked={form.organizations.includes(o.id)}
                onChange={(e) => change({ organizations: e.target.checked ? [...form.organizations, o.id] : form.organizations.filter((x) => x !== o.id) })}
              />
              {o.name}
            </label>
          ))}
        </fieldset>
      )}
    </section>
  );

  return (
    <Page
      title={title}
      lede={t(`way.${form.way}.about`)}
      back={{ label: t(`page.title.${kind}`), onClick: onClose, dirty }}
      actions={
        <>
          {item ? <Button variant="danger" disabled={busy} onClick={() => void remove()}>{t('action.delete')}</Button> : null}
          <Button disabled={busy} onClick={() => onTemplate(form)}>{t('action.save_template')}</Button>
          <Button type="submit" form="fg-item" variant="primary" busy={busy && !asking} disabled={item !== null && !dirty}>{t('action.save')}</Button>
        </>
      }
    >
      <div ref={top} tabIndex={-1} className="fg-report">
        {error && !asking ? <Alert tone="danger">{error}</Alert> : null}
        {problems.length > 0 ? (
          <Alert tone="danger">
            <strong>{t('problem.title')}</strong>
            <Problems items={problems} />
          </Alert>
        ) : null}
      </div>
      <div className="fg-edit">
        <div className="fg-main">
          <form id="fg-item" className="ax-panel" onSubmit={save}>
            <Fields>
              <Field name="name" label={t('item.name')} help={t('item.name_help')}>
                <input required maxLength={80} value={form.name} onChange={(e) => change({ name: e.target.value })} />
              </Field>
              {kind === 'agi' ? (
                <Field name="time_limit" label={t('item.limit')} help={t('item.limit_help')}>
                  <input type="number" required min={1} max={60} value={form.time_limit || ''} onChange={(e) => change({ time_limit: Number(e.target.value) })} />
                </Field>
              ) : null}
            </Fields>
            {kind === 'agi' ? (
              <ScriptSettings form={form} hasSecret={item?.has_secret ?? false} languages={languages} readOnly={viewOnly || busy} onChange={change} />
            ) : (
              <>
                <CodeText value={form.contents} onChange={(contents) => change({ contents })} badLines={badLines} label={t('dialplan.text')} readOnly={viewOnly || busy} maxLength={32000} placeholder={'[my-check]\nexten => s,1,Set(RESULT=vip)\n same => n,Return()'} />
                <p className="fg-note">{t('dialplan.note')}</p>
              </>
            )}
          </form>
          {item?.previous ? (
            <p className="fg-note fg-head">
              {t('item.previous_note')}
              <Button onClick={() => change({ ...item.previous, everyone: form.everyone, organizations: form.organizations })}>{t('item.previous')}</Button>
            </p>
          ) : null}
        </div>
        <aside className="fg-main">
          {kind === 'agi' ? <TryScript id={item?.id ?? null} form={form} onAnswer={(results) => change({ results })} /> : null}
          {answers}
          {who}
          <section className="ax-panel">
            <h2>{t('use.title')}</h2>
            <p className="fg-note">{t(item ? `use.note_${kind}` : 'use.save_first')}</p>
            {item && item.used_by.length > 0 ? (
              <ul className="fg-plain">
                {item.used_by.map((u, i) => (
                  <li key={i}>{u.place} <span className="fg-note">{u.organization}</span></li>
                ))}
              </ul>
            ) : null}
            {item && onGo ? (
              <div className="fg-actions">
                <Button viewOk onClick={() => void (async () => (!dirty || (await askFirst(t('leave.ask', { file: title }), { label: t('leave.yes') }))) && onGo('/ivr'))()}>{t('use.open')}</Button>
              </div>
            ) : null}
          </section>
          {kind === 'agi' && item ? <LastCalls key={item.id} id={item.id} /> : null}
        </aside>
      </div>
      {asking ? (
        <Modal title={t('password.title')} hint={t('password.hint')} size="sm" onClose={() => (busy ? undefined : (setAsking(false), setPassword(''), setError(null)))}>
          <form
            onSubmit={(e) => {
              e.preventDefault();
              void send(false);
            }}
          >
            {error ? <Alert tone="danger">{error}</Alert> : null}
            <Fields compact>
              <Field name="password" label={t('password.label')} help={t('password.help')}>
                <input type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
              </Field>
            </Fields>
            <div className="fg-actions">
              <Button type="submit" variant="primary" busy={busy}>{t(busy ? 'action.testing' : 'action.save')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
      {warnings ? (
        <Modal
          title={t('warning.title')}
          hint={t('warning.hint')}
          onClose={() => (setWarnings(null), setPassword(''))}
          footer={
            <>
              <Button onClick={() => (setWarnings(null), setPassword(''))}>{t('warning.back')}</Button>
              <Button variant="primary" onClick={() => void send(true)}>{t('warning.apply')}</Button>
            </>
          }
        >
          <Problems items={warnings} className="fg-warnings" />
        </Modal>
      ) : null}
    </Page>
  );
}
