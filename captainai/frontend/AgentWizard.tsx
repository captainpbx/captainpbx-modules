import { useEffect, useRef, useState } from 'react';
import { formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Modal, Stepper } from '@captaincore/ui';
import { EmailField, FactFields, FallbackField, FaqFields, HandoffFields, MemoryFields, PromptField, ProtectionFields, TransferFields, VoiceFields } from './AgentFields';
import { newAgent, saveAgent, usualTeams } from './agentNew';
import { LINES, inLanguage, textsIn, voicesFor, type Agent, type Options } from './agentTypes';

const STEPS = ['voice', 'facts', 'people', 'answers', 'memory', 'protection'];
/** From this step on a new agent has all it needs; the steps after it are already filled in. */
const ENOUGH = STEPS.indexOf('people');

type Props = { agent?: Agent; options: Options; onClose: () => void; onSaved: (agent: Agent) => void };

/** Shows the words callers hear now, also where the organization wrote none, a voice that exists, and the usual teams. */
function filled(agent: Agent, options: Options, t: (key: string) => string): Agent {
  const ours = textsIn(options, agent.language).lines;
  return {
    ...agent,
    transfers: agent.transfers.length > 0 ? agent.transfers : usualTeams(t),
    voice: agent.voice || (voicesFor(options.voices, agent.language)[0]?.id ?? ''),
    handoff: { ...agent.handoff, lines: Object.fromEntries(LINES.map((k) => [k, agent.handoff.lines[k] || (ours[k] ?? '')])) },
  };
}

/** Every setting of an agent, in the same steps for a new agent and for an existing one. */
export function AgentWizard({ agent: existing, options, onClose, onSaved }: Props) {
  const t = useT('captainai');
  const [step, setStep] = useState(0);
  const [agent, setAgent] = useState<Agent>(() => filled(existing ?? newAgent(options, t), options, t));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const top = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const dialog = top.current?.closest('.ax-modal');
    if (dialog) dialog.scrollTop = 0;
  }, [step, error]);

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    const res = await saveAgent(agent, options);
    setBusy(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('agent.save_failed')));
      return;
    }
    onSaved((res.data as { agent: Agent }).agent);
  }

  const edit = { agent, options, onChange: (next: Agent) => setAgent(next.language === agent.language ? next : inLanguage(next, options, next.language)) };
  const id = STEPS[step];
  const last = step === STEPS.length - 1;
  const incomplete = agent.name.trim() === '' || agent.fallback.type === '';
  return (
    <Modal
      title={existing ? t('modal.edit', { name: existing.name }) : t('agent.add_title')}
      size="xl"
      onClose={onClose}
      footer={
        <>
          <Button variant="secondary" viewOk onClick={() => (step === 0 ? onClose() : setStep(step - 1))}>
            {t(step === 0 ? 'action.cancel' : 'action.back')}
          </Button>
          {last ? null : (
            <Button variant={existing ? 'secondary' : 'primary'} viewOk onClick={() => setStep(step + 1)}>
              {t('action.next')}
            </Button>
          )}
          {existing || step >= ENOUGH ? (
            <Button variant={existing || last ? 'primary' : 'secondary'} busy={busy} disabled={incomplete} onClick={() => void save()}>
              {t(existing ? 'agent.save' : 'agent.create')}
            </Button>
          ) : null}
        </>
      }
    >
      <div ref={top} className="cai-wizard-top">
        <Stepper steps={STEPS.map((s) => ({ id: s, title: t(`wiz.${s}`) }))} current={step} onSelect={setStep} />
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {incomplete && step >= ENOUGH ? <Alert tone="warning">{t('wiz.incomplete')}</Alert> : null}
      <p className="cai-hint">{t(`wiz.${id}_about`)}</p>
      {!existing && step === ENOUGH ? <Alert tone="info">{t('wiz.enough')}</Alert> : null}
      {id === 'voice' ? <VoiceFields {...edit} /> : null}
      {id === 'facts' ? <FactFields {...edit} /> : null}
      {id === 'people' ? (
        <>
          <FallbackField {...edit} />
          <h3>{t('wiz.teams')}</h3>
          <p className="cai-hint">{t('wiz.teams_about')}</p>
          <TransferFields {...edit} />
          <h3>{t('wiz.takeover')}</h3>
          <HandoffFields {...edit} />
        </>
      ) : null}
      {id === 'answers' ? (
        <>
          <PromptField {...edit} />
          <h3>{t('wiz.ready_answers')}</h3>
          <FaqFields {...edit} />
        </>
      ) : null}
      {id === 'memory' ? (
        <>
          <EmailField {...edit} />
          <h3>{t('wiz.earlier_calls')}</h3>
          <MemoryFields {...edit} />
        </>
      ) : null}
      {id === 'protection' ? <ProtectionFields {...edit} /> : null}
    </Modal>
  );
}
