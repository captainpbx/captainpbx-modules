import { useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Modal, Toggle } from '@captaincore/ui';
import { call, toLocalInput, type Options, type Reminder, type ReminderType } from './remindTypes';

type Props = {
  options: Options;
  types: ReminderType[];
  reminder?: Reminder | null;
  defaultTypeId?: string;
  onClose: () => void;
  onSaved: (r: Reminder) => void;
};

export function ReminderForm({ options, types, reminder, defaultTypeId, onClose, onSaved }: Props) {
  const t = useT('captainremind');
  const tz = reminder?.timezone || options.settings.timezone;
  const [typeId, setTypeId] = useState(reminder?.type_id ?? defaultTypeId ?? types[0]?.id ?? '');
  const [name, setName] = useState(reminder?.contact_name ?? '');
  const [phones, setPhones] = useState((reminder?.phones ?? []).join(', '));
  const [due, setDue] = useState(reminder ? toLocalInput(reminder.due_at, tz) : '');
  const [timezone, setTimezone] = useState(tz);
  const [vars, setVars] = useState<Record<string, string>>({ ...(reminder?.variables ?? {}) });
  const [escalation, setEscalation] = useState(reminder?.escalation_phone ?? '');
  const [consent, setConsent] = useState(reminder?.consent ?? 'unknown');
  const [notes, setNotes] = useState(reminder?.notes ?? '');
  const [externalId, setExternalId] = useState(reminder?.external_id ?? '');
  const [recurrence, setRecurrence] = useState(reminder?.recurrence?.freq ?? '');
  const [until, setUntil] = useState(reminder?.recurrence?.until ?? '');
  const [paused, setPaused] = useState(reminder?.paused ?? false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const type = types.find((x) => x.id === typeId);

  const err = (k: string): string | undefined => (errors[k]?.length ? t(`error.${errors[k][0]}`) : undefined);

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    setErrors({});
    const body: Record<string, unknown> = {
      type_id: typeId,
      contact_name: name,
      phones: phones.split(/[,;]/).map((p) => p.trim()).filter(Boolean),
      due_at: due.replace('T', ' '),
      timezone,
      variables: vars,
      escalation_phone: escalation,
      consent,
      notes,
      paused,
      recurrence: recurrence ? { freq: recurrence, interval: 1, until: until || null } : null,
    };
    if (!reminder && externalId.trim() !== '') {
      body.external_id = externalId.trim();
    }
    try {
      const res = reminder
        ? await call<{ reminder: Reminder }>('PATCH', `/api/v1/captainremind/reminders/${reminder.id}`, body)
        : await call<{ reminder: Reminder }>('POST', '/api/v1/captainremind/reminders', body);
      onSaved(res.reminder);
    } catch (e) {
      setError((e as Error).message);
      setErrors((e as Error & { fields?: Record<string, string[]> }).fields ?? {});
    } finally {
      setBusy(false);
    }
  }

  const footer = (
    <>
      <Button type="button" variant="secondary" onClick={onClose}>
        {t('action.cancel')}
      </Button>
      <Button variant="primary" type="button" busy={busy} disabled={!options.can.write || typeId === ''} onClick={() => void save()}>
        {reminder ? t('action.save') : t('action.add_reminder')}
      </Button>
    </>
  );

  return (
    <Modal title={reminder ? t('form.edit_title') : t('form.new_title')} hint={t('form.hint')} size="lg" onClose={onClose} footer={footer}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {types.length === 0 ? <Alert tone="warning">{t('form.no_types')}</Alert> : null}
      <Fields>
        <Field name="type_id" label={t('field.type')} help={t('help.type')}>
          <select value={typeId} onChange={(e) => setTypeId(e.target.value)} disabled={!!reminder}>
            {types.map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </select>
        </Field>
        <Field name="contact_name" label={t('field.contact_name')} help={err('contact_name') ?? t('help.contact_name')}>
          <input value={name} maxLength={128} autoFocus onChange={(e) => setName(e.target.value)} />
        </Field>
        <Field name="phones" label={t('field.phones')} help={err('phones') ?? t('help.phones')}>
          <input value={phones} inputMode="tel" placeholder="07700 900123" onChange={(e) => setPhones(e.target.value)} />
        </Field>
        <Field name="due_at" label={t('field.due_at')} help={err('due_at') ?? t('help.due_at')}>
          <input type="datetime-local" value={due} onChange={(e) => setDue(e.target.value)} />
        </Field>
      </Fields>
      {type && type.variables.length ? (
        <>
          <h4 className="rm-section-title">{t('form.details')}</h4>
          <Fields>
            {type.variables.map((v) => (
              <Field
                key={v.key}
                name={`var_${v.key}`}
                label={v.label + (v.required ? ' *' : '')}
                help={err(`variables.${v.key}`) ?? (v.help || t('help.variable_example', { example: v.example ?? '' }))}
              >
                <input
                  value={vars[v.key] ?? ''}
                  placeholder={v.example ?? ''}
                  onChange={(e) => setVars({ ...vars, [v.key]: e.target.value })}
                />
              </Field>
            ))}
          </Fields>
        </>
      ) : null}
      <details className="rm-advanced">
        <summary>{t('section.more')}</summary>
        <Fields>
          <Field name="timezone" label={t('field.timezone')} help={t('help.reminder_timezone')}>
            <select value={timezone} onChange={(e) => setTimezone(e.target.value)}>
              {options.timezones.map((z) => (
                <option key={z} value={z}>
                  {z}
                </option>
              ))}
            </select>
          </Field>
          <Field name="consent" label={t('field.consent')} help={t('help.consent')}>
            <select value={consent} onChange={(e) => setConsent(e.target.value)}>
              {['yes', 'no', 'unknown'].map((c) => (
                <option key={c} value={c}>
                  {t(`consent.${c}`)}
                </option>
              ))}
            </select>
          </Field>
          <Field name="escalation_phone" label={t('field.escalation_phone')} help={err('escalation_phone') ?? t('help.escalation_phone')}>
            <input value={escalation} inputMode="tel" onChange={(e) => setEscalation(e.target.value)} />
          </Field>
          <Field name="recurrence" label={t('field.recurrence')} help={t('help.reminder_recurrence')}>
            <select value={recurrence} onChange={(e) => setRecurrence(e.target.value)}>
              <option value="">{t('recurrence.none')}</option>
              {['daily', 'weekdays', 'weekly', 'monthly'].map((f) => (
                <option key={f} value={f}>
                  {t(`recurrence.${f}`)}
                </option>
              ))}
            </select>
          </Field>
          {recurrence ? (
            <Field name="until" label={t('field.until')} help={t('help.until')}>
              <input type="date" value={until} onChange={(e) => setUntil(e.target.value)} />
            </Field>
          ) : null}
          {!reminder ? (
            <Field name="external_id" label={t('field.external_id')} help={err('external_id') ?? t('help.external_id')}>
              <input value={externalId} maxLength={128} onChange={(e) => setExternalId(e.target.value)} />
            </Field>
          ) : null}
          <Field name="paused" label={t('field.reminder_paused')} help={t('help.reminder_paused')}>
            <Toggle checked={paused} onChange={setPaused} />
          </Field>
        </Fields>
        <Fields>
          <Field name="notes" label={t('field.notes')} help={t('help.notes')}>
            <textarea className="rm-textarea rm-textarea--short" value={notes} maxLength={4000} onChange={(e) => setNotes(e.target.value)} />
          </Field>
        </Fields>
      </details>
    </Modal>
  );
}
