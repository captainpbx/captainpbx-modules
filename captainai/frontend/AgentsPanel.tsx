import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Confirm, EmptyState, Field, Modal, Panel, Spinner, Toggle, useToast } from '@captaincore/ui';
import { AgentWizard } from './AgentWizard';
import { saveAgent } from './agentNew';
import { languageName, type Agent, type Category, type Options } from './agentTypes';
import { Fact } from './CallDetails';
import { Avatar } from './CallRows';
import { TestCall, type StartedTest } from './TestCall';

const BASE = '/api/v1/captainai/tenant/agents';

export function AgentsPanel({ onCalls }: { onCalls: (agent: string) => void }) {
  const t = useT('captainai');
  const toast = useToast();
  const [agents, setAgents] = useState<Agent[] | null>(null);
  const [options, setOptions] = useState<Options | null>(null);
  const [error, setError] = useState('');
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<Agent | null>(null);
  const [deleting, setDeleting] = useState<Agent | null>(null);
  const [testing, setTesting] = useState<Agent | null>(null);
  const [started, setStarted] = useState<StartedTest | null>(null);
  const [fresh, setFresh] = useState(false);
  const [extension, setExtension] = useState('');
  const [busy, setBusy] = useState(false);

  async function load(): Promise<void> {
    const [list, tpl, dest] = await Promise.all([
      api('GET', BASE),
      api('GET', `${BASE}/options`),
      api('GET', '/api/v1/destinations/catalog'),
    ]);
    if (!list.ok || !tpl.ok || !dest.ok) {
      setError(t('agent.load_failed'));
      return;
    }
    setError('');
    setAgents((list.data as { agents: Agent[] }).agents);
    setOptions({ ...(tpl.data as Omit<Options, 'categories'>), categories: (dest.data as { categories: Category[] }).categories ?? [] });
  }

  useEffect(() => {
    void load();
  }, []);

  function saved(created?: Agent): void {
    setEditing(null);
    setAdding(false);
    if (created) {
      setExtension(extensions[0]?.id ?? '');
      setFresh(true);
      setTesting(created);
    } else toast.success(t('agent.saved'));
    notifyApplyStateChanged();
    void load();
  }

  async function toggle(a: Agent): Promise<void> {
    const res = options && (await saveAgent({ ...a, enabled: !a.enabled }, options));
    if (res && !res.ok) toast.error(formatApiError(res.data, t('agent.save_failed')));
    await load();
  }

  async function remove(a: Agent): Promise<void> {
    setDeleting(null);
    const res = await api('DELETE', `${BASE}/${a.id}`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('agent.delete_failed')));
      return;
    }
    toast.success(t('agent.deleted'));
    notifyApplyStateChanged();
    await load();
  }

  async function test(): Promise<void> {
    if (!testing) return;
    setBusy(true);
    if (fresh) {
      // A new agent can not take a call before the phone system knows it.
      const applied = await api('POST', '/api/v1/asterisk/apply', {});
      notifyApplyStateChanged();
      if (!applied.ok || applied.data.needs_apply === true) {
        setBusy(false);
        toast.error(formatApiError(applied.data, t('agent.apply_failed')));
        return;
      }
      setFresh(false);
    }
    const res = await api('POST', `${BASE}/${testing.id}/test`, { extension_id: extension });
    setBusy(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('agent.test_failed')));
      return;
    }
    const { number, since } = res.data as { number: string; since: number };
    setStarted({ agent: testing.id, name: testing.name, number, since });
    setTesting(null);
  }

  if (!agents || !options) return error ? <Alert tone="danger">{error}</Alert> : <Spinner block />;

  const extensions = options.categories.find((c) => c.type === 'extension')?.targets ?? [];
  const targetName = (a: Agent): string => {
    const c = options.categories.find((x) => x.type === a.fallback.type);
    return c?.requires_target ? c.targets.find((x) => x.id === a.fallback.id)?.label ?? t('agent.target_missing') : c?.label ?? t('agent.target_missing');
  };
  return (
    <>
      <Panel title={t('tab.agent_setup')}>
        <p className="cai-hint">{t('agent.hint')}</p>
        {!options.ready ? <Alert tone="info">{t('agent.not_ready')}</Alert> : null}
        {agents.length === 0 ? (
          <EmptyState title={t('agent.empty')} action={<Button variant="primary" onClick={() => setAdding(true)}>{t('agent.add')}</Button>}>
            {t('agent.start_steps')}
          </EmptyState>
        ) : (
          <>
            <div className="cai-list-tools">
              <Button variant="primary" onClick={() => setAdding(true)}>
                {t('agent.add')}
              </Button>
            </div>
            <ul className="cai-agents">
              {agents.map((a) => (
                <li key={a.id} className={a.enabled ? undefined : 'is-off'}>
                  <header>
                    <Avatar name={a.name} />
                    <div className="cai-agents__name">
                      <strong>{a.name}</strong>
                      <span>{[languageName(a.language), options.voices.find((v) => v.id === a.voice)?.label].filter(Boolean).join(' · ')}</span>
                    </div>
                    <span title={t('help.agent.on')}>
                      <Toggle checked={a.enabled} onChange={() => void toggle(a)} />
                    </span>
                  </header>
                  <p className="cai-agents__greeting">{a.greeting}</p>
                  <dl className="cai-call__facts">
                    <Fact label={t('agent.sends_to')}>{a.transfers.length > 0 ? a.transfers.map((x) => x.name).join(', ') : t('agent.sends_nobody')}</Fact>
                    <Fact label={t('agent.fallback')}>{targetName(a)}</Fact>
                    <Fact label={t('prot.preset')}>{t(`prot.preset.${a.protection.preset}`)}</Fact>
                  </dl>
                  <footer>
                    <Button viewOk onClick={() => setEditing(a)}>
                      {t('action.edit')}
                    </Button>
                    <Button
                      variant="ghost"
                      onClick={() => {
                        setExtension(extensions[0]?.id ?? '');
                        setFresh(false);
                        setTesting(a);
                      }}
                    >
                      {t('agent.test')}
                    </Button>
                    <Button variant="ghost" viewOk onClick={() => onCalls(a.id ?? '')}>
                      {t('agent.see_calls')}
                    </Button>
                    <Button variant="danger" onClick={() => setDeleting(a)}>
                      {t('agent.delete')}
                    </Button>
                  </footer>
                </li>
              ))}
            </ul>
          </>
        )}
      </Panel>

      {editing ? <AgentWizard agent={editing} options={options} onClose={() => setEditing(null)} onSaved={() => saved()} /> : null}
      {adding ? <AgentWizard options={options} onClose={() => setAdding(false)} onSaved={saved} /> : null}
      {deleting ? (
        <Confirm title={t('agent.delete')} body={t('agent.delete_body', { name: deleting.name })} confirmLabel={t('agent.delete')} danger onCancel={() => setDeleting(null)} onConfirm={() => void remove(deleting)} />
      ) : null}
      {started ? (
        <TestCall
          key={started.since}
          test={started}
          onClose={() => setStarted(null)}
          onAgain={() => {
            setTesting(agents.find((a) => a.id === started.agent) ?? null);
            setStarted(null);
          }}
        />
      ) : null}
      {testing ? (
        <Modal
          title={t(fresh ? 'agent.ready_title' : 'agent.test_title', { name: testing.name })}
          size="sm"
          onClose={() => setTesting(null)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setTesting(null)}>
                {t(fresh ? 'agent.later' : 'action.cancel')}
              </Button>
              <Button variant="primary" busy={busy} disabled={extension === '' || !options.ready} onClick={() => void test()}>
                {t(fresh ? 'agent.apply_test' : 'agent.test')}
              </Button>
            </>
          }
        >
          {!options.ready ? <Alert tone="info">{t('agent.test_off')}</Alert> : null}
          {fresh ? (
            <ol className="cai-steps">
              {['call', 'number'].map((k) => (
                <li key={k}>{t(`agent.next.${k}`)}</li>
              ))}
            </ol>
          ) : (
            <p className="cai-hint">{t('agent.test_about')}</p>
          )}
          <Field name="test_extension" label={t('agent.test_extension')} help={t('help.agent.test_phone')}>
            <select value={extension} onChange={(e) => setExtension(e.target.value)}>
              {extensions.map((x) => (
                <option key={x.id} value={x.id}>
                  {x.label}
                </option>
              ))}
            </select>
          </Field>
        </Modal>
      ) : null}
    </>
  );
}
