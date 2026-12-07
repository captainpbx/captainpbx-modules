import { useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Modal, Stepper, TabPanel, Tabs } from '@captaincore/ui';
import { AskField, BasicFields, FaqFields, MemoryCalls, MemoryFields, MemoryScope, PresetField, ProtectionFields, RouteFields } from './AgentFields';
import { LANGUAGES, blanks, fillBlanks, isBusinessName, type Agent, type Options, type Protection, type Template } from './agentTypes';

/** Choices without a destination are dropped: the agent must not offer what it cannot do. */
export async function saveAgent(agent: Agent) {
  const body = { ...agent, transfers: agent.transfers.filter((x) => x.type !== ''), faqs: agent.faqs.filter((x) => x.q.trim() && x.a.trim()) };
  return agent.id
    ? api('PUT', `/api/v1/captainai/tenant/agents/${agent.id}`, body)
    : api('POST', '/api/v1/captainai/tenant/agents', body);
}

type Props = { options: Options; onClose: () => void; onSaved: (agent: Agent) => void };

/** Template, answers, routing, done. Everything else keeps safe defaults. */
export function AgentWizard({ options, onClose, onSaved }: Props) {
  const t = useT('captainai');
  const [step, setStep] = useState(0);
  const [group, setGroup] = useState('');
  const [tpl, setTpl] = useState<Template | null>(null);
  const [agent, setAgent] = useState<Agent | null>(null);
  const [answers, setAnswers] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  // The ready-made sentences exist in the language of the screens.
  const own = LANGUAGES.includes(document.documentElement.lang) ? document.documentElement.lang : 'en';
  const groups = [...new Set(options.templates.map((x) => x.group))];
  const all = tpl ? blanks(tpl.greeting, tpl.prompt, ...tpl.faqs.map((f) => f.a)) : [];
  // Templates name the business in several ways; ask once.
  const business = all.filter(isBusinessName);
  const open = all.filter((b) => !isBusinessName(b) || b === business[0]);

  function pick(x: Template): void {
    const first: Record<string, string> = {};
    for (const b of blanks(x.greeting, x.prompt)) if (isBusinessName(b)) first[b] = options.business;
    setTpl(x);
    setAnswers(first);
    setAgent({
      name: t(`tpl.${x.id}`),
      enabled: true,
      language: own,
      voice: '',
      greeting: fillBlanks(x.greeting, first, ''),
      prompt: x.prompt,
      notify_email: '',
      template: x.id,
      max_seconds: x.max_seconds,
      silence_seconds: 20,
      fallback: { type: '', id: null },
      transfers: x.transfers.map((y) => ({ ...y, type: '', id: null })),
      memory: { scope: 'agent', calls: 5, days: 90, greeting: '', transcript: true, ask: x.ask },
      faqs: [],
      protection: {
        topics: '',
        spam_text: '',
        hangup_text: '',
        words: [],
        warning: t('prot.warning_default'),
        wrap_text: t('prot.wrap_default'),
        block_numbers: [],
        allow_numbers: [],
        ...options.presets.balanced,
        preset: 'balanced',
      } as Protection,
    });
    setStep(1);
  }

  function answer(key: string, value: string): void {
    const next = { ...answers, [key]: value };
    if (isBusinessName(key)) for (const b of business) next[b] = value;
    setAnswers(next);
    if (tpl && agent && blanks(tpl.greeting).includes(key)) {
      setAgent({ ...agent, greeting: fillBlanks(tpl.greeting, next, '') });
    }
  }

  function changeBasics(next: Agent): void {
    if (agent && next.language !== agent.language) {
      const match = next.language === own;
      next = { ...next, protection: { ...next.protection, warning: match ? t('prot.warning_default') : '', wrap_text: match ? t('prot.wrap_default') : '' } };
    }
    setAgent(next);
  }

  async function save(): Promise<void> {
    if (!agent || !tpl) return;
    setBusy(true);
    setError('');
    // A ready answer with a blank nobody filled in would be no answer.
    const faqs = tpl.faqs.filter((f) => blanks(f.a).every((b) => answers[b]?.trim())).map((f) => ({ q: f.q, a: fillBlanks(f.a, answers, '') }));
    const res = await saveAgent({ ...agent, faqs, prompt: fillBlanks(tpl.prompt, answers, '(not known, the team will confirm)') });
    setBusy(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('agent.save_failed')));
      return;
    }
    onSaved((res.data as { agent: Agent }).agent);
  }

  const steps = ['template', 'details', 'routing', 'review'].map((id) => ({ id, title: t(`wizard.${id}`) }));
  const blocked = step === 1 ? !agent?.name.trim() : step === 2 ? agent?.fallback.type === '' : false;
  const skipped = agent?.transfers.filter((x) => x.type === '') ?? [];
  const missing = open.filter((b) => !answers[b]?.trim());

  return (
    <Modal
      title={t('wizard.title')}
      size="xl"
      onClose={onClose}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            {t('action.cancel')}
          </Button>
          {step > 0 ? (
            <Button variant="secondary" onClick={() => setStep(step - 1)}>
              {t('action.back')}
            </Button>
          ) : null}
          {step > 0 && step < 3 ? (
            <Button variant="primary" disabled={blocked} onClick={() => setStep(step + 1)}>
              {t('action.next')}
            </Button>
          ) : null}
          {step === 3 ? (
            <Button variant="primary" busy={busy} onClick={() => void save()}>
              {t('agent.create')}
            </Button>
          ) : null}
        </>
      }
    >
      <Stepper steps={steps} current={step} />
      {error ? <Alert tone="danger">{error}</Alert> : null}

      {step === 0 ? (
        <>
          <div className="cai-groups" role="group" aria-label={t('wizard.template')}>
            <Button variant={group === '' ? 'primary' : 'secondary'} viewOk onClick={() => setGroup('')}>
              {t('usage.all')}
            </Button>
            {groups.map((g) => (
              <Button key={g} variant={group === g ? 'primary' : 'secondary'} viewOk onClick={() => setGroup(g)}>
                {t(`tplgroup.${g}`)}
              </Button>
            ))}
          </div>
          <div className="cai-templates">
            {options.templates
              .filter((x) => group === '' || x.group === group)
              .map((x) => (
                <button key={x.id} type="button" className="cai-template" onClick={() => pick(x)}>
                  <strong>{t(`tpl.${x.id}`)}</strong>
                  <span>{t(`tpl.${x.id}.about`)}</span>
                </button>
              ))}
          </div>
        </>
      ) : null}

      {step === 1 && agent && tpl ? (
        <>
          {agent.language !== 'en' ? <Alert tone="info">{t('wizard.translate')}</Alert> : null}
          {open.length > 0 ? (
            <>
              <h3>{t('wizard.blanks')}</h3>
              <p className="cai-hint">{t('wizard.blanks_hint')}</p>
              <Fields>
                {open.map((b) => (
                  <Field key={b} name={`blank_${b}`} label={isBusinessName(b) ? t('wizard.business') : b} help={t('help.wizard.blank')}>
                    <textarea rows={b.length > 24 ? 4 : 1} value={answers[b] ?? ''} maxLength={4000} onChange={(e) => answer(b, e.target.value)} />
                  </Field>
                ))}
              </Fields>
            </>
          ) : null}
          <h3>{t('wizard.details')}</h3>
          <BasicFields agent={agent} options={options} onChange={changeBasics} showPrompt={false} />
        </>
      ) : null}

      {step === 2 && agent ? (
        <>
          <RouteFields agent={agent} options={options} onChange={setAgent} />
          <h3>{t('tab.protection')}</h3>
          <PresetField agent={agent} options={options} onChange={setAgent} />
          <h3>{t('tab.memory')}</h3>
          <AskField agent={agent} options={options} onChange={setAgent} />
          <MemoryScope agent={agent} options={options} onChange={setAgent} />
          {agent.memory.scope !== 'off' ? <MemoryCalls agent={agent} options={options} onChange={setAgent} /> : null}
        </>
      ) : null}

      {step === 3 && agent && tpl ? (
        <>
          <p>
            <strong>{agent.name}</strong>: {t(`tpl.${tpl.id}.about`)}
          </p>
          <p>{agent.greeting}</p>
          {missing.length > 0 ? <Alert tone="info">{t('wizard.missing', { list: missing.map((b) => (isBusinessName(b) ? t('wizard.business') : b)).join(', ') })}</Alert> : null}
          {skipped.length > 0 ? <Alert tone="info">{t('wizard.skipped', { list: skipped.map((x) => x.name).join(', ') })}</Alert> : null}
          <Alert tone="info">{t('wizard.after')}</Alert>
        </>
      ) : null}
    </Modal>
  );
}

export function AgentEditor({ agent: initial, options, onClose, onSaved }: Props & { agent: Agent }) {
  const t = useT('captainai');
  const [agent, setAgent] = useState(initial);
  const [tab, setTab] = useState('basics');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    const res = await saveAgent(agent);
    setBusy(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('agent.save_failed')));
      return;
    }
    onSaved((res.data as { agent: Agent }).agent);
  }

  const edit = { agent, options, onChange: setAgent };
  return (
    <Modal
      title={t('modal.edit', { name: initial.name })}
      size="xl"
      onClose={onClose}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            {t('action.cancel')}
          </Button>
          <Button variant="primary" busy={busy} onClick={() => void save()}>
            {t('agent.save')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Tabs
        aria-label={initial.name}
        current={tab}
        onChange={setTab}
        tabs={['basics', 'answers', 'routing', 'memory', 'protection'].map((id) => ({ id, label: t(`tab.${id}`) }))}
      />
      <TabPanel id="basics" current={tab}>
        <BasicFields {...edit} />
      </TabPanel>
      <TabPanel id="answers" current={tab}>
        <FaqFields {...edit} />
      </TabPanel>
      <TabPanel id="memory" current={tab}>
        <MemoryFields {...edit} />
      </TabPanel>
      <TabPanel id="routing" current={tab}>
        <RouteFields {...edit} />
      </TabPanel>
      <TabPanel id="protection" current={tab}>
        <ProtectionFields {...edit} />
      </TabPanel>
    </Modal>
  );
}
