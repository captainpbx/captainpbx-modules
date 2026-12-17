import { useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Confirm, Field, Fields, Modal, Tabs, Toggle } from '@captaincore/ui';
import { MessageSection, OutcomesSection, RulesSection, ScheduleSection, VariablesSection, draftPayload, type Draft } from './TypeForm';
import { call, type Options, type ReminderType } from './remindTypes';

type Props = {
  options: Options;
  type: ReminderType;
  onClose: () => void;
  onSaved: (type: ReminderType) => void;
  onDeleted: () => void;
};

const SECTIONS = ['message', 'schedule', 'outcomes', 'details', 'rules'] as const;

export function TypeEditor({ options, type, onClose, onSaved, onDeleted }: Props) {
  const t = useT('captainremind');
  const [draft, setDraft] = useState<Draft>(type);
  const [section, setSection] = useState<string>('message');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [confirmDelete, setConfirmDelete] = useState(false);
  const readOnly = !options.can.admin;

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    setErrors({});
    try {
      const res = await call<{ type: ReminderType }>('PATCH', `/api/v1/captainremind/types/${type.id}`, draftPayload(draft));
      onSaved(res.type);
    } catch (e) {
      setError((e as Error).message);
      setErrors((e as Error & { fields?: Record<string, string[]> }).fields ?? {});
    } finally {
      setBusy(false);
    }
  }

  async function remove(): Promise<void> {
    setConfirmDelete(false);
    try {
      await call('DELETE', `/api/v1/captainremind/types/${type.id}`);
      onDeleted();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  const footer = (
    <>
      {readOnly ? null : (
        <Button type="button" variant="danger" onClick={() => setConfirmDelete(true)}>
          {t('action.delete')}
        </Button>
      )}
      <Button type="button" variant="secondary" onClick={onClose}>
        {t('action.close')}
      </Button>
      {readOnly ? null : (
        <Button variant="primary" type="button" busy={busy} onClick={() => void save()}>
          {t('action.save')}
        </Button>
      )}
    </>
  );

  return (
    <Modal title={t('editor.title', { name: type.name })} hint={t('editor.hint')} size="xl" onClose={onClose} footer={footer}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {Object.keys(errors).length ? (
        <Alert tone="danger">
          {Object.entries(errors)
            .map(([k, v]) => `${k}: ${(v as string[]).join(', ')}`)
            .join(' · ')}
        </Alert>
      ) : null}
      {readOnly ? <Alert tone="info">{t('editor.read_only')}</Alert> : null}
      <Tabs
        className="rm-tabs"
        tabs={SECTIONS.map((s) => ({ id: s, label: t(`section.${s}`) }))}
        current={section}
        onChange={setSection}
        size="sm"
      />
      <fieldset className="rm-lock" disabled={readOnly}>
      {section === 'message' ? <MessageSection draft={draft} onChange={setDraft} options={options} errors={errors} /> : null}
      {section === 'schedule' ? <ScheduleSection draft={draft} onChange={setDraft} options={options} /> : null}
      {section === 'outcomes' ? <OutcomesSection draft={draft} onChange={setDraft} options={options} errors={errors} /> : null}
      {section === 'details' ? (
        <div>
          <Fields>
            <Field name="type_name" label={t('field.type_name')} help={t('help.type_name')}>
              <input value={draft.name} maxLength={128} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
            </Field>
            <Field name="category" label={t('field.category')} help={t('help.category')}>
              <select value={draft.category} onChange={(e) => setDraft({ ...draft, category: e.target.value })}>
                {['healthcare', 'financial', 'service', 'staff', 'informational'].map((c) => (
                  <option key={c} value={c}>
                    {t(`category.${c}`)}
                  </option>
                ))}
              </select>
            </Field>
            <Field name="paused" label={t('field.type_paused')} help={t('help.type_paused')}>
              <Toggle checked={draft.paused} onChange={(v) => setDraft({ ...draft, paused: v })} />
            </Field>
          </Fields>
          <h4 className="rm-section-title">{t('section.variables')}</h4>
          <VariablesSection draft={draft} onChange={setDraft} options={options} />
        </div>
      ) : null}
      {section === 'rules' ? <RulesSection draft={draft} onChange={setDraft} options={options} /> : null}
      </fieldset>
      {confirmDelete ? (
        <Confirm
          title={t('confirm.delete_type.title')}
          body={t('confirm.delete_type.body', { name: type.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirmDelete(false)}
          onConfirm={() => void remove()}
        />
      ) : null}
    </Modal>
  );
}
