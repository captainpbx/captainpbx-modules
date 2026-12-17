import { useMemo, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, DestinationPicker, Field, Fields, Modal, Stepper } from '@captaincore/ui';
import { MessageSection, WindowFields, draftFromTemplate, draftPayload, keySummary, useScheduleText, type Draft } from './TypeForm';
import { call, type DestinationRef, type Options, type ReminderType, type Template } from './remindTypes';

type Props = {
  options: Options;
  onClose: () => void;
  onSaved: (type: ReminderType, next: 'done' | 'add') => void;
};

/**
 * Four short steps from nothing to a working reminder: pick a template, answer what only the
 * business knows, listen to the message, confirm. Everything else keeps the template's defaults.
 */
export function TypeWizard({ options, onClose, onSaved }: Props) {
  const t = useT('captainremind');
  const scheduleText = useScheduleText();
  const [step, setStep] = useState(0);
  const [industry, setIndustry] = useState('');
  const [draft, setDraft] = useState<Draft | null>(null);
  const [business, setBusiness] = useState(options.settings.business_name);
  const [callback, setCallback] = useState(options.settings.callback_number);
  const [talkTo, setTalkTo] = useState<DestinationRef>({ type: 'hangup', id: null });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});

  const industries = useMemo(
    () => options.industries.filter((i) => options.templates.some((tpl) => tpl.industry === i)),
    [options],
  );
  const templates = options.templates.filter((tpl) => industry === '' || tpl.industry === industry);
  const hasTransfer = draft?.keys.some((k) => k.action === 'transfer') ?? false;

  function pick(tpl: Template): void {
    setDraft(draftFromTemplate(tpl, options));
    setStep(1);
  }

  function withTalkTo(d: Draft): Draft {
    if (talkTo.type === 'hangup') {
      return d;
    }
    return { ...d, keys: d.keys.map((k) => (k.action === 'transfer' && !k.dest ? { ...k, dest: talkTo } : k)) };
  }

  async function save(next: 'done' | 'add'): Promise<void> {
    if (!draft) {
      return;
    }
    setBusy(true);
    setError('');
    setErrors({});
    try {
      if (business !== options.settings.business_name || callback !== options.settings.callback_number) {
        await call('PUT', '/api/v1/captainremind/settings', { business_name: business, callback_number: callback });
      }
      const res = await call<{ type: ReminderType }>('POST', '/api/v1/captainremind/types', draftPayload(withTalkTo(draft)));
      onSaved(res.type, next);
    } catch (e) {
      setError((e as Error).message);
      setErrors((e as Error & { fields?: Record<string, string[]> }).fields ?? {});
    } finally {
      setBusy(false);
    }
  }

  const steps = [
    { id: 'template', title: t('wizard.step.template') },
    { id: 'details', title: t('wizard.step.details') },
    { id: 'message', title: t('wizard.step.message') },
    { id: 'review', title: t('wizard.step.review') },
  ];

  const footer = (
    <>
      <Button type="button" variant="secondary" onClick={onClose}>
        {t('action.cancel')}
      </Button>
      {step > 0 ? (
        <Button type="button" variant="secondary" onClick={() => setStep(step - 1)}>
          {t('action.back')}
        </Button>
      ) : null}
      {step > 0 && step < 3 ? (
        <Button variant="primary" type="button" disabled={!draft || draft.name.trim() === ''} onClick={() => setStep(step + 1)}>
          {t('action.next')}
        </Button>
      ) : null}
      {step === 3 ? (
        <>
          <Button type="button" variant="secondary" busy={busy} onClick={() => void save('add')}>
            {t('action.save_and_add')}
          </Button>
          <Button variant="primary" type="button" busy={busy} onClick={() => void save('done')}>
            {t('action.save_and_test')}
          </Button>
        </>
      ) : null}
    </>
  );

  return (
    <Modal title={t('wizard.title')} hint={t('wizard.hint')} size="xl" onClose={onClose} footer={footer}>
      <Stepper steps={steps} current={step} />
      {error ? <Alert tone="danger">{error}</Alert> : null}

      {step === 0 ? (
        <div>
          <p className="rm-muted">{t('wizard.pick_lede')}</p>
          <div className="rm-industries" role="group" aria-label={t('field.industry')}>
            <Button type="button" variant={industry === '' ? 'primary' : 'pill'} onClick={() => setIndustry('')}>
              {t('industry.all')}
            </Button>
            {industries.map((i) => (
              <Button key={i} type="button" variant={industry === i ? 'primary' : 'pill'} onClick={() => setIndustry(i)}>
                {t(`industry.${i}`)}
              </Button>
            ))}
          </div>
          <div className="rm-templates">
            {templates.map((tpl) => (
              <button key={tpl.key} type="button" className="rm-template" onClick={() => pick(tpl)}>
                <span className="rm-template__industry">{t(`industry.${tpl.industry}`)}</span>
                <strong>{tpl.name}</strong>
                <span className="rm-template__desc">{tpl.description}</span>
                <span className="rm-template__keys">
                  {tpl.keys
                    .filter((k) => k.action !== 'repeat')
                    .map((k) => (
                      <span key={k.key} className="rm-chip">
                        {keySummary(k)}
                      </span>
                    ))}
                </span>
                <span className="rm-template__desc">{tpl.schedule.map((s) => scheduleText(s.offset_minutes, s.at)).join(' · ')}</span>
              </button>
            ))}
          </div>
        </div>
      ) : null}

      {step === 1 && draft ? (
        <div>
          <p className="rm-muted">{t('wizard.details_lede')}</p>
          <Fields>
            <Field name="type_name" label={t('field.type_name')} help={t('help.type_name')}>
              <input value={draft.name} maxLength={128} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
            </Field>
            <Field name="business_name" label={t('field.business_name')} help={t('help.business_name')}>
              <input value={business} maxLength={128} onChange={(e) => setBusiness(e.target.value)} />
            </Field>
            <Field name="callback_number" label={t('field.callback_number')} help={t('help.callback_number')}>
              <input value={callback} inputMode="tel" maxLength={64} onChange={(e) => setCallback(e.target.value)} />
            </Field>
            <Field name="caller_id" label={t('field.type_caller_id')} help={t('help.type_caller_id')}>
              <select value={draft.caller_id} onChange={(e) => setDraft({ ...draft, caller_id: e.target.value })}>
                <option value="">{t('caller_id.default')}</option>
                {options.caller_ids.map((c) => (
                  <option key={c.number} value={c.number}>
                    {c.label}
                  </option>
                ))}
              </select>
            </Field>
          </Fields>
          {hasTransfer ? (
            <DestinationPicker
              value={talkTo}
              onChange={setTalkTo}
              categoryLabel={t('field.talk_to')}
              categoryHelp={t('help.talk_to')}
              targetHelp={t('help.talk_to_target')}
            />
          ) : null}
          <WindowFields
            days={draft.rules.window_days}
            start={draft.rules.window_start}
            end={draft.rules.window_end}
            hard={options.settings.hard_window}
            onChange={(w) => setDraft({ ...draft, rules: { ...draft.rules, window_days: w.days, window_start: w.start, window_end: w.end } })}
          />
        </div>
      ) : null}

      {step === 2 && draft ? (
        <MessageSection draft={withTalkTo({ ...draft })} onChange={(d) => setDraft(d)} options={options} errors={errors} compact />
      ) : null}

      {step === 3 && draft ? (
        <div className="rm-summary">
          <p>
            {t('review.when', {
              calls: draft.schedule.map((s) => scheduleText(s.offset_minutes, s.at)).join(t('review.and')),
              from: draft.rules.window_start,
              to: draft.rules.window_end,
            })}
          </p>
          <p>{t('review.caller_id', { number: draft.caller_id || options.settings.caller_id || t('caller_id.default') })}</p>
          <p>{t('review.keys')}</p>
          <ul>
            {draft.keys.map((k) => (
              <li key={k.key}>
                {t(`review.key.${k.action}`, { key: k.key, label: k.label })}
                {k.action === 'transfer' && !k.dest && talkTo.type === 'hangup' ? ` ${t('review.no_destination')}` : ''}
              </li>
            ))}
          </ul>
          <p>{t('review.outcomes', { list: draft.outcomes.map((o) => o.label).join(', ') })}</p>
          {draft.rules.recurrence ? <p>{t('review.recurrence', { freq: t(`recurrence.${draft.rules.recurrence.freq}`) })}</p> : null}
          {draft.script.identity.mode !== 'none' ? <p>{t('review.identity')}</p> : null}
          <Alert tone="info">{t('review.testing_first')}</Alert>
          <Alert tone="info">{t('review.change_later')}</Alert>
        </div>
      ) : null}
    </Modal>
  );
}
