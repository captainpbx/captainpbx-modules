import { useEffect, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  DestinationPicker,
  Field,
  Fields,
  Toggle,
  type DestinationValue,
} from '@captaincore/ui';
import type { IvrGraph } from './IvrBuilder';
import { formToGraph, graphToForm, type DigitRoute, type IvrFormState } from './ivrFormModel';

const DIGIT_CHOICES = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'] as const;

type Props = {
  graph: IvrGraph;
  onChange: (graph: IvrGraph) => void;
  onSave: () => void;
  onPublish: () => void;
  busy?: boolean;
  status?: string;
};

type MediaOption = { id: string; name: string };

function destSummary(destination: DestinationValue): string {
  const type = destination.type || 'not set';
  return type.replace(/_/g, ' ');
}

function PromptSelect({
  value,
  options,
  onChange,
  emptyLabel = 'None / silence',
}: {
  value: string;
  options: MediaOption[];
  onChange: (id: string) => void;
  emptyLabel?: string;
}) {
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">{emptyLabel}</option>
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
  help,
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
  help: string;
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
    <section className="ivr-form__dest">
      <header className="ivr-form__dest-head">
        {badge ? <span className="ivr-form__dest-badge">{badge}</span> : null}
        <div>
          <h4>{title}</h4>
          <p className="ivr-form__help">{help}</p>
        </div>
      </header>
      {ai ? (
        <p className="ivr-props-note">{t('help.talk_with_ai_set_on_canvas')}</p>
      ) : (
        <Fields>
          <Field name="dest_picker" label="Send the caller to">
            <DestinationPicker value={destination} onChange={onDest} />
          </Field>
        </Fields>
      )}
      <details className="ivr-more">
        <summary>Name, return, and music</summary>
        <Fields>
          <Field name="dest_label" label="Name on canvas">
            <input value={label} onChange={(e) => onLabel(e.target.value)} />
          </Field>
          <Field name="return_ivr" label="Return to this IVR after">
            <Toggle checked={returnToIvr} onChange={onReturn} />
          </Field>
          <Field name="dest_moh" label="Music on Hold (optional)">
            <select value={mohClassId} onChange={(e) => onMoh(e.target.value)}>
              <option value="">Tenant default</option>
              {mohOptions.map((row) => (
                <option key={row.id} value={row.id}>
                  {row.name}
                </option>
              ))}
            </select>
          </Field>
        </Fields>
      </details>
      {onRemove ? (
        <button type="button" className="ivr-form__link-btn" onClick={onRemove}>
          Remove this key
        </button>
      ) : null}
    </section>
  );
}

export function IvrFormEditor({ graph, onChange, onSave, onPublish, busy, status }: Props) {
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

  function addDigitRow(): void {
    if (form.digits.some((d) => d.digit === addDigit)) return;
    commit({
      ...form,
      digits: [
        ...form.digits,
        {
          digit: addDigit,
          label: `Press ${addDigit}`,
          destination: { type: 'hangup', id: null, arg: null },
          return_to_ivr: false,
          moh_class_id: '',
        },
      ],
    });
  }

  const unusedDigits = DIGIT_CHOICES.filter((d) => !form.digits.some((row) => row.digit === d));

  return (
    <div className="ivr-form">
      <div className="ivr-form__toolbar">
        <p className="ivr-form__lede" style={{ margin: 0, flex: 1 }}>
          Three steps: what callers hear, which keys to offer, where each key sends the call. Same draft as Canvas.
        </p>
        <div className="ivr-form__toolbar-actions">
          <Button variant="secondary" disabled={busy} onClick={onSave}>
            Save draft
          </Button>
          <Button variant="primary" disabled={busy} onClick={onPublish}>
            Publish
          </Button>
        </div>
      </div>

      {form.complex ? (
        <Alert tone="warning">
          This flow has multiple menus. Form edits the primary Welcome → Menu path. Extra canvas steps stay when you
          switch back.
        </Alert>
      ) : null}

      <div className="ivr-form__preview" aria-label="Flow preview">
        <span className="ivr-form__preview-step">{form.welcome_prompt_id ? 'Welcome' : 'No welcome'}</span>
        <span aria-hidden>→</span>
        <span className="ivr-form__preview-step">Menu</span>
        {form.digits.map((row) => (
          <span key={row.digit} className="ivr-form__preview-key">
            {row.digit} {row.ai ? 'AI' : destSummary(row.destination)}
          </span>
        ))}
        <span className="ivr-form__preview-key">no key {form.timeout.ai ? 'AI' : destSummary(form.timeout.destination)}</span>
        <span className="ivr-form__preview-key">wrong {form.invalid.ai ? 'AI' : destSummary(form.invalid.destination)}</span>
      </div>

      <section className="ivr-form__section">
        <header className="ivr-form__section-head">
          <span className="ivr-form__num">1</span>
          <div>
            <h3>What callers hear</h3>
            <p className="ivr-form__help">Welcome plays once. The menu prompt repeats while waiting for a key.</p>
          </div>
        </header>
        <Fields>
          <Field name="welcome" label="Welcome message">
            <PromptSelect
              value={form.welcome_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, welcome_prompt_id: id })}
              emptyLabel="None (skip / silence)"
            />
          </Field>
          <Field name="menu_prompt" label="Menu prompt">
            <PromptSelect
              value={form.menu_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, menu_prompt_id: id })}
            />
          </Field>
        </Fields>
      </section>

      <section className="ivr-form__section">
        <header className="ivr-form__section-head">
          <span className="ivr-form__num">2</span>
          <div>
            <h3>Menu keys</h3>
            <p className="ivr-form__help">Turn keys on for this menu. Then tell each key where to send the caller.</p>
          </div>
          <div className="ivr-form__add-digit">
            <select value={addDigit} onChange={(e) => setAddDigit(e.target.value)} disabled={unusedDigits.length === 0}>
              {(unusedDigits.length > 0 ? unusedDigits : DIGIT_CHOICES).map((d) => (
                <option key={d} value={d}>
                  {d}
                </option>
              ))}
            </select>
            <Button variant="secondary" disabled={unusedDigits.length === 0} onClick={addDigitRow}>
              Add a key
            </Button>
          </div>
        </header>
        <Fields>
          <Field name="timeout_seconds" label="Wait for a key (seconds)">
            <input
              type="number"
              min={1}
              max={60}
              value={form.timeout_seconds}
              onChange={(e) => commit({ ...form, timeout_seconds: Number(e.target.value) || 10 })}
            />
          </Field>
        </Fields>
      </section>

      <section className="ivr-form__section">
        <header className="ivr-form__section-head">
          <span className="ivr-form__num">3</span>
          <div>
            <h3>Where each key goes</h3>
            <p className="ivr-form__help">Pick an extension, queue, hangup, or another IVR — no wiring required.</p>
          </div>
        </header>
        {form.digits.map((row, index) => (
          <DestBlock
            key={row.digit}
            badge={row.digit}
            title={`If caller presses ${row.digit}`}
            help={`Send the call when ${row.digit} is pressed.`}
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
      </section>

      <section className="ivr-form__section">
        <header className="ivr-form__section-head">
          <span className="ivr-form__num">?</span>
          <div>
            <h3>If they don’t press a valid key</h3>
            <p className="ivr-form__help">No key = timeout. Wrong key = invalid. Used after retries run out.</p>
          </div>
        </header>
        <DestBlock
          title="No key pressed"
          help="After the wait time and retries."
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
          title="Wrong key"
          help="After a key that is not on this menu, and retries."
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
      </section>

      <details className="ivr-more">
        <summary>Advanced (retries, recording, caller display)</summary>
        <Fields>
          <Field name="timeout_prompt" label="Timeout retry message">
            <PromptSelect
              value={form.timeout_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, timeout_prompt_id: id })}
              emptyLabel="None (replay menu prompt)"
            />
          </Field>
          <Field name="invalid_prompt" label="Wrong-key retry message">
            <PromptSelect
              value={form.invalid_prompt_id}
              options={promptOptions}
              onChange={(id) => commit({ ...form, invalid_prompt_id: id })}
              emptyLabel="None (replay menu prompt)"
            />
          </Field>
          <Field name="timeout_retries" label="Replay if no key (times)">
            <input
              type="number"
              min={0}
              max={9}
              value={form.timeout_retries}
              onChange={(e) => commit({ ...form, timeout_retries: Number(e.target.value) || 0 })}
            />
          </Field>
          <Field name="invalid_retries" label="Replay if wrong key (times)">
            <input
              type="number"
              min={0}
              max={9}
              value={form.invalid_retries}
              onChange={(e) => commit({ ...form, invalid_retries: Number(e.target.value) || 0 })}
            />
          </Field>
          <Field name="direct_dial" label="Allow dialing an extension">
            <Toggle checked={form.direct_dial} onChange={(v) => commit({ ...form, direct_dial: v })} />
          </Field>
          <Field name="record" label="Call recording">
            <select value={form.record} onChange={(e) => commit({ ...form, record: e.target.value })}>
              <option value="inherit">Same as inbound</option>
              <option value="yes">Always record</option>
              <option value="no">Never record</option>
              <option value="ondemand">On demand</option>
            </select>
          </Field>
          <Field name="cid_prefix" label="Caller name prefix">
            <input
              value={form.cid_prefix}
              placeholder="Optional"
              onChange={(e) => commit({ ...form, cid_prefix: e.target.value })}
            />
          </Field>
          <Field name="alert_info" label="Distinctive ring (Alert-Info)">
            <input
              value={form.alert_info}
              placeholder="Optional"
              onChange={(e) => commit({ ...form, alert_info: e.target.value })}
            />
          </Field>
        </Fields>
      </details>

      <div className="ivr-form__footer">
        <span className="ivr-form__status">{status ?? 'Draft'}</span>
        <div className="ivr-form__toolbar-actions">
          <Button variant="secondary" disabled={busy} onClick={onSave}>
            Save draft
          </Button>
          <Button variant="primary" disabled={busy} onClick={onPublish}>
            Publish
          </Button>
        </div>
      </div>
    </div>
  );
}
