import { useRef } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, useToast } from '@captaincore/ui';
import { CodeText } from './CodeText';
import { answersOf, CALL_VALUES, COMMENTS, LANGUAGES, languageOf, SOUNDS, type Form, type Settings } from './items';

type Props = {
  form: Form;
  /** A key is stored but never shown. */
  hasSecret: boolean;
  /** What this server can run. Null when it is not known. */
  languages: string[] | null;
  readOnly: boolean;
  onChange: (next: Partial<Form>) => void;
};

/** The part of a script that differs per kind. */
export function ScriptSettings({ form, hasSecret, languages, readOnly, onChange }: Props) {
  const t = useT('captainforge');
  const toast = useToast();
  const upload = useRef<HTMLInputElement>(null);
  const address = useRef<HTMLInputElement>(null);
  const s = form.settings;
  const set = (next: Settings): void => onChange({ settings: { ...s, ...next } });

  /** Puts {caller} and the like where the cursor is. */
  function insert(name: string): void {
    const at = address.current?.selectionStart ?? (s.url ?? '').length;
    const url = s.url ?? '';
    set({ url: `${url.slice(0, at)}{${name}}${url.slice(at)}` });
    address.current?.focus();
  }

  async function read(file: File | undefined): Promise<void> {
    if (!file) {
      return;
    }
    const text = file.size <= 60_000 ? await file.text() : '';
    if (text.trim() === '' || text.includes('\0') || text.includes('\ufffd')) {
      toast.error(t('script.upload_wrong'));
      return;
    }
    const language = languageOf(file.name, text) ?? form.language;
    onChange({ contents: text.replace(/\r\n?/g, '\n'), language, name: form.name || file.name.replace(/\.[^.]+$/, '') });
  }

  function number(key: 'min' | 'max' | 'tries' | 'wait', least: number, most: number) {
    return (
      <Field name={key} label={t(`digits.${key}`)} help={t(`digits.${key}_help`)}>
        <input type="number" required min={least} max={most} value={s[key] ?? ''} onChange={(e) => set({ [key]: e.target.value === '' ? undefined : Number(e.target.value) })} />
      </Field>
    );
  }

  const web = (
    <>
      <Fields compact>
        <Field name="url" label={t('web.url')} help={t(form.way === 'digits' ? 'web.url_help_digits' : 'web.url_help')}>
          <input ref={address} type="text" inputMode="url" required maxLength={1000} spellCheck={false} placeholder="https://crm.example.com/find?phone={caller}" value={s.url ?? ''} onChange={(e) => set({ url: e.target.value })} />
        </Field>
      </Fields>
      <div className="fg-values" role="group" aria-label={t('web.values')}>
        <span className="fg-note">{t('web.values')}</span>
        {[...(form.way === 'digits' ? (['number'] as const) : []), ...CALL_VALUES].map((name) => (
          <Button key={name} variant="pill" onClick={() => insert(name)}>
            {t(`value.${name}`)}
          </Button>
        ))}
      </div>
      <p className="fg-note">{t('web.answer_note')}</p>
      <details className="fg-more" open={Boolean(s.answer_field || s.key_name || hasSecret) || undefined}>
        <summary>{t('web.more')}</summary>
        <Fields>
          <Field name="answer_field" label={t('web.field')} help={t('web.field_help')}>
            <input maxLength={80} spellCheck={false} placeholder="result" value={s.answer_field ?? ''} onChange={(e) => set({ answer_field: e.target.value })} />
          </Field>
          <Field name="key_name" label={t('web.key_name')} help={t('web.key_name_help')}>
            <input maxLength={60} spellCheck={false} placeholder="X-Api-Key" value={s.key_name ?? ''} onChange={(e) => set({ key_name: e.target.value })} />
          </Field>
          <Field name="secret" label={t('web.key')} help={t('web.key_help')}>
            <input type="password" autoComplete="new-password" maxLength={2000} placeholder={hasSecret && form.secret === undefined ? t('web.key_stored') : ''} value={form.secret ?? ''} onChange={(e) => onChange({ secret: e.target.value })} />
          </Field>
        </Fields>
        {hasSecret && form.secret === undefined ? <Button onClick={() => onChange({ secret: '' })}>{t('web.key_remove')}</Button> : null}
      </details>
    </>
  );

  if (form.way === 'web') {
    return web;
  }

  if (form.way === 'remote') {
    return (
      <Fields compact>
        <Field name="url" label={t('remote.url')} help={t('remote.url_help')}>
          <input required maxLength={400} spellCheck={false} placeholder="agi://10.0.0.5/lookup" value={s.url ?? ''} onChange={(e) => set({ url: e.target.value })} />
        </Field>
      </Fields>
    );
  }

  if (form.way === 'digits') {
    return (
      <>
        <Fields>
          <Field name="sound" label={t('digits.sound')} help={t('digits.sound_help')}>
            <select value={s.sound} onChange={(e) => set({ sound: e.target.value })}>
              {SOUNDS.map((x) => (
                <option key={x} value={x}>{t(`sound.${x}`)}</option>
              ))}
            </select>
          </Field>
          {number('min', 1, 20)}
          {number('max', 1, 20)}
          {number('tries', 1, 9)}
          {number('wait', 2, 30)}
          <Field name="check" label={t('digits.check')} help={t('digits.check_help')}>
            <select
              value={s.check}
              onChange={(e) => {
                const check = e.target.value as Settings['check'];
                // Own words stay, the fixed ones of the earlier choice go.
                const words = form.results.filter((x) => !['ok', 'wrong', 'nothing'].includes(x));
                onChange({ settings: { ...s, check }, results: [...answersOf(check), ...words] });
              }}
            >
              {(['none', 'list', 'web'] as const).map((x) => (
                <option key={x} value={x}>{t(`check.${x}`)}</option>
              ))}
            </select>
          </Field>
        </Fields>
        {s.check === 'list' ? (
          <Fields compact>
            <Field name="codes" label={t('digits.codes')} help={t('digits.codes_help')}>
              <textarea required rows={5} inputMode="numeric" value={(s.codes ?? []).join('\n')} onChange={(e) => set({ codes: e.target.value.split(/[\n,;]/).map((x) => x.trim()).filter((x, i, all) => x !== '' || i === all.length - 1) })} />
            </Field>
          </Fields>
        ) : null}
        {s.check === 'web' ? web : null}
        {s.check === 'none' ? <p className="fg-note">{t('digits.number_note')}</p> : null}
      </>
    );
  }

  const missing = form.language !== null && languages !== null && !languages.includes(form.language);
  return (
    <>
      <div className="fg-head">
        <Fields>
          <Field name="language" label={t('script.language')} help={t('script.language_help')}>
            <select value={form.language ?? ''} onChange={(e) => onChange({ language: e.target.value })}>
              {LANGUAGES.map((x) => (
                <option key={x} value={x} disabled={languages !== null && !languages.includes(x) && x !== form.language}>
                  {t(`language.${x}`)}
                </option>
              ))}
            </select>
          </Field>
        </Fields>
        <input
          ref={upload}
          type="file"
          hidden
          aria-label={t('script.upload')}
          onChange={(e) => {
            const file = e.target.files?.[0];
            e.target.value = '';
            void read(file);
          }}
        />
        <Button onClick={() => upload.current?.click()}>{t('script.upload')}</Button>
      </div>
      {missing ? <Alert tone="warning">{t('script.language_missing')}</Alert> : null}
      <CodeText value={form.contents} onChange={(contents) => onChange({ contents })} comments={COMMENTS[form.language ?? ''] ?? []} label={t('script.code')} readOnly={readOnly} maxLength={60000} />
      <p className="fg-note">{t('script.note')}</p>
    </>
  );
}
