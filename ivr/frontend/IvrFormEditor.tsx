import { useEffect, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  DestinationPicker,
  Field,
  Fields,
  FormSection,
  RecordForm,
  Toggle,
  type DestinationValue,
} from '@captaincore/ui';
import type { IvrGraph } from './IvrBuilder';
import { formToGraph, graphToForm, type DigitRoute, type IvrFormState } from './ivrFormModel';

const DIGIT_CHOICES = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'] as const;

type Props = {
  graph: IvrGraph;
  onChange: (graph: IvrGraph) => void;
};

type MediaOption = { id: string; name: string };

function PromptSelect({
  value,
  options,
  onChange,
  emptyLabel,
}: {
  value: string;
  options: MediaOption[];
  onChange: (id: string) => void;
  emptyLabel?: string;
}) {
  const t = useT('ivr');
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">{emptyLabel ?? t('form.silence')}</option>
      {options.map((p) => (
        <option key={p.id} value={p.id}>
          {p.name}
        </option>
      ))}
    </select>
  );
}

function DestBlock({
  title,
  badge,
  label,
  destination,
  ai,
  returnToIvr,
  mohClassId,
  mohOptions,
  onLabel,
  onDest,
  onReturn,
  onMoh,
  onRemove,
}: {
  title: string;
  badge?: string;
  label: string;
  destination: DestinationValue;
  ai?: boolean;
  returnToIvr: boolean;
  mohClassId: string;
  mohOptions: MediaOption[];
  onLabel: (v: string) => void;
  onDest: (v: DestinationValue) => void;
  onReturn: (v: boolean) => void;
  onMoh: (v: string) => void;
  onRemove?: () => void;
}) {
  const t = useT('ivr');
  return (
    <div className="ivr-route">
      <div className="ivr-route__key">{badge ? <kbd title={title}>{badge}</kbd> : <strong>{title}</strong>}</div>
      <div className="ivr-route__to">
        {ai ? <p className="ax-page-note">{t('help.talk_with_ai_set_on_canvas')}</p> : <DestinationPicker value={destination} onChange={onDest} />}
        <details className="ivr-more">
          <summary>{t('form.more')}</summary>
          <Fields>
            <Field name="dest_label" label={t('form.label')} help={t('help.form.label')}>
              <input value={label} onChange={(e) => onLabel(e.target.value)} />
            </Field>
            <Field name="dest_moh" label={t('form.moh')} help={t('help.form.moh')}>
              <select value={mohClassId} onChange={(e) => onMoh(e.target.value)}>
                <option value="">{t('form.moh_default')}</option>
                {mohOptions.map((row) => (
                  <option key={row.id} value={row.id}>
                    {row.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field name="return_ivr" label={t('form.return')} help={t('help.form.return')}>
              <Toggle checked={returnToIvr} onChange={onReturn} />
            </Field>
          </Fields>
        </details>
      </div>
      {onRemove ? (
        <Button variant="danger" onClick={onRemove}>
          {t('form.remove')}
        </Button>
      ) : null}
    </div>
  );
}

export function IvrFormEditor({ graph, onChange }: Props) {
  const t = useT('ivr');
  const [form, setForm] = useState<IvrFormState>(() => graphToForm(graph));
  const graphRef = useRef(graph);
  const [promptOptions, setPromptOptions] = useState<MediaOption[]>([]);
  const [mohOptions, setMohOptions] = useState<MediaOption[]>([]);
  const [addDigit, setAddDigit] = useState('3');

  useEffect(() => {
    graphRef.current = graph;
  }, [graph]);

  useEffect(() => {
    void Promise.all([api('GET', '/api/v1/prompts'), api('GET', '/api/v1/moh/classes')]).then(([promptsRes, mohRes]) => {
      if (promptsRes.ok) {
        const list = (promptsRes.data.prompts as Array<{ id: string; name: string; status?: string }>) ?? [];
        setPromptOptions(list.filter((p) => !p.status || p.status === 'ready').map((p) => ({ id: p.id, name: p.name })));
      }
      if (mohRes.ok) {
        const list = (mohRes.data.classes as Array<{ id: string; name: string; enabled?: boolean }>) ?? [];
        setMohOptions(list.filter((row) => row.enabled !== false).map((row) => ({ id: row.id, name: row.name })));
      }
    });
  }, []);

  function commit(next: IvrFormState): void {
    setForm(next);
    const nextGraph = formToGraph(next, graphRef.current);
    graphRef.current = nextGraph;
    onChange(nextGraph);
  }

  function patchDigit(index: number, patch: Partial<DigitRoute>): void {
    commit({ ...form, digits: form.digits.map((row, i) => (i === index ? { ...row, ...patch } : row)) });
  }

  function removeDigit(index: number): void {
    if (form.digits.length <= 1) return;
    commit({ ...form, digits: form.digits.filter((_, i) => i !== index) });
  }

  const unusedDigits = DIGIT_CHOICES.filter((d) => !form.digits.some((row) => row.digit === d));
  const nextDigit = unusedDigits.find((d) => d === addDigit) ?? unusedDigits[0] ?? '';

  function addDigitRow(): void {
    if (nextDigit === '') return;
    commit({
      ...form,
      digits: [
        ...form.digits,
        {
          digit: nextDigit,
          label: `Press ${nextDigit}`,
          destination: { type: 'hangup', id: null, arg: null },
          return_to_ivr: false,
          moh_class_id: '',
        },
      ],
    });
  }

  return (
    <>
      {form.complex ? <Alert tone="warning">{t('form.complex')}</Alert> : null}
      <RecordForm>
        <FormSection title={t('form.hear')} note={t('form.hear_note')}>
          <Field name="welcome" label={t('form.welcome')} help={t('help.form.welcome')}>
            <PromptSelect
              value={form.welcome_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, welcome_prompt_id: id })}
              emptyLabel={t('form.no_welcome')}
            />
          </Field>
          <Field name="menu_prompt" label={t('form.menu_prompt')} help={t('help.form.menu_prompt')}>
            <PromptSelect
              value={form.menu_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, menu_prompt_id: id })}
            />
          </Field>
          <Field name="timeout_seconds" label={t('form.timeout_seconds')} help={t('help.form.timeout_seconds')}>
            <input
              type="number"
              min={1}
              max={60}
              value={form.timeout_seconds}
              onChange={(e) => commit({ ...form, timeout_seconds: Number(e.target.value) || 10 })}
            />
          </Field>
        </FormSection>
        <FormSection title={t('form.keys')} note={t('form.keys_note')}>
          <div className="ivr-routes">
            {form.digits.map((row, index) => (
          <DestBlock
            key={row.digit}
            badge={row.digit}
            title={t('form.key', { key: row.digit })}
            label={row.label}
            destination={row.destination}
            ai={row.ai}
            returnToIvr={row.return_to_ivr}
            mohClassId={row.moh_class_id}
            mohOptions={mohOptions}
            onLabel={(v) => patchDigit(index, { label: v })}
            onDest={(v) => patchDigit(index, { destination: v })}
            onReturn={(v) => patchDigit(index, { return_to_ivr: v })}
            onMoh={(v) => patchDigit(index, { moh_class_id: v })}
            onRemove={form.digits.length > 1 ? () => removeDigit(index) : undefined}
          />
            ))}
            {unusedDigits.length > 0 ? (
              <div className="ivr-route__add">
                <select aria-label={t('form.add_key')} value={nextDigit} onChange={(e) => setAddDigit(e.target.value)}>
                  {unusedDigits.map((d) => (
                    <option key={d} value={d}>
                      {d}
                    </option>
                  ))}
                </select>
                <Button onClick={addDigitRow}>{t('form.add_key')}</Button>
              </div>
            ) : null}
          </div>
        </FormSection>
        <FormSection title={t('form.else')} note={t('form.else_note')}>
          <div className="ivr-routes">
        <DestBlock
          title={t('form.no_key')}
          label={form.timeout.label}
          destination={form.timeout.destination}
          ai={form.timeout.ai}
          returnToIvr={form.timeout.return_to_ivr}
          mohClassId={form.timeout.moh_class_id}
          mohOptions={mohOptions}
          onLabel={(v) => commit({ ...form, timeout: { ...form.timeout, label: v } })}
          onDest={(v) => commit({ ...form, timeout: { ...form.timeout, destination: v } })}
          onReturn={(v) => commit({ ...form, timeout: { ...form.timeout, return_to_ivr: v } })}
          onMoh={(v) => commit({ ...form, timeout: { ...form.timeout, moh_class_id: v } })}
        />
        <DestBlock
          title={t('form.wrong_key')}
          label={form.invalid.label}
          destination={form.invalid.destination}
          ai={form.invalid.ai}
          returnToIvr={form.invalid.return_to_ivr}
          mohClassId={form.invalid.moh_class_id}
          mohOptions={mohOptions}
          onLabel={(v) => commit({ ...form, invalid: { ...form.invalid, label: v } })}
          onDest={(v) => commit({ ...form, invalid: { ...form.invalid, destination: v } })}
          onReturn={(v) => commit({ ...form, invalid: { ...form.invalid, return_to_ivr: v } })}
          onMoh={(v) => commit({ ...form, invalid: { ...form.invalid, moh_class_id: v } })}
        />
          </div>
        </FormSection>
        <FormSection advanced title={t('form.advanced')} note={t('form.advanced_note')}>
          <Field name="timeout_retries" label={t('form.timeout_retries')} help={t('help.form.timeout_retries')}>
            <input
              type="number"
              min={0}
              max={9}
              value={form.timeout_retries}
              onChange={(e) => commit({ ...form, timeout_retries: Number(e.target.value) || 0 })}
            />
          </Field>
          <Field name="timeout_prompt" label={t('form.timeout_prompt')} help={t('help.form.timeout_prompt')}>
            <PromptSelect
              value={form.timeout_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, timeout_prompt_id: id })}
              emptyLabel={t('form.replay')}
            />
          </Field>
          <Field name="invalid_retries" label={t('form.invalid_retries')} help={t('help.form.invalid_retries')}>
            <input
              type="number"
              min={0}
              max={9}
              value={form.invalid_retries}
              onChange={(e) => commit({ ...form, invalid_retries: Number(e.target.value) || 0 })}
            />
          </Field>
          <Field name="invalid_prompt" label={t('form.invalid_prompt')} help={t('help.form.invalid_prompt')}>
            <PromptSelect
              value={form.invalid_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, invalid_prompt_id: id })}
              emptyLabel={t('form.replay')}
            />
          </Field>
          <Field name="record" label={t('form.record')} help={t('help.form.record')}>
            <select value={form.record} onChange={(e) => commit({ ...form, record: e.target.value })}>
              <option value="inherit">{t('form.record.inherit')}</option>
              <option value="yes">{t('form.record.yes')}</option>
              <option value="no">{t('form.record.no')}</option>
              <option value="ondemand">{t('form.record.ondemand')}</option>
            </select>
          </Field>
          <Field name="cid_prefix" label={t('form.cid_prefix')} help={t('help.form.cid_prefix')}>
            <input
              value={form.cid_prefix}
              onChange={(e) => commit({ ...form, cid_prefix: e.target.value })}
            />
          </Field>
          <Field name="alert_info" label={t('form.alert_info')} help={t('help.form.alert_info')}>
            <input
              value={form.alert_info}
              onChange={(e) => commit({ ...form, alert_info: e.target.value })}
            />
          </Field>
          <Field name="direct_dial" label={t('form.direct_dial')} help={t('help.form.direct_dial')}>
            <Toggle checked={form.direct_dial} onChange={(v) => commit({ ...form, direct_dial: v })} />
          </Field>
        </FormSection>
      </RecordForm>
    </>
  );
}
