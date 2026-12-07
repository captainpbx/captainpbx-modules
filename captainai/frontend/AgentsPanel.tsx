import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, Confirm, EmptyState, Field, Modal, Panel, Spinner, Table, Toggle, useToast } from '@captaincore/ui';
import { AgentEditor, AgentWizard, saveAgent } from './AgentWizard';
import type { Agent, Category, Options } from './agentTypes';

const BASE = '/api/v1/captainai/tenant/agents';

export function AgentsPanel() {
  const t = useT('captainai');
  const toast = useToast();
  const [agents, setAgents] = useState<Agent[] | null>(null);
  const [options, setOptions] = useState<Options | null>(null);
  const [error, setError] = useState('');
  const [wizard, setWizard] = useState(false);
  const [editing, setEditing] = useState<Agent | null>(null);
  const [deleting, setDeleting] = useState<Agent | null>(null);
  const [testing, setTesting] = useState<Agent | null>(null);
  const [extension, setExtension] = useState('');
  const [busy, setBusy] = useState(false);

  async function load(): Promise<void> {
    const [list, tpl, dest] = await Promise.all([
      api('GET', BASE),
      api('GET', `${BASE}/templates`),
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

  function saved(): void {
    setWizard(false);
    setEditing(null);
    toast.success(t('agent.saved'));
    notifyApplyStateChanged();
    void load();
  }

  async function toggle(a: Agent): Promise<void> {
    const res = await saveAgent({ ...a, enabled: !a.enabled });
    if (!res.ok) toast.error(formatApiError(res.data, t('agent.save_failed')));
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
    const res = await api('POST', `${BASE}/${testing.id}/test`, { extension_id: extension });
    setBusy(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('agent.test_failed')));
      return;
    }
    toast.success(t('agent.test_started'));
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
          <EmptyState title={t('agent.empty')} action={<Button variant="primary" onClick={() => setWizard(true)}>{t('agent.new')}</Button>}>
            {t('agent.empty_hint')}
          </EmptyState>
        ) : (
          <>
            <div className="cai-list-tools">
              <Button variant="primary" onClick={() => setWizard(true)}>
                {t('agent.new')}
              </Button>
            </div>
            <Table
              columns={[
                { key: 'name', header: <ColHelp label={t('agent.name')} help={t('help.agent.name')} /> },
                { key: 'on', header: <ColHelp label={t('agent.on')} help={t('help.agent.on')} /> },
                { key: 'fallback', header: <ColHelp label={t('agent.fallback')} help={t('help.agent.fallback')} /> },
                { key: 'prot', header: <ColHelp label={t('prot.preset')} help={t('help.prot.preset')} /> },
                { key: 'actions', header: '' },
              ]}
              rows={agents.map((a) => ({
                key: a.id ?? '',
                name: a.name,
                on: <Toggle checked={a.enabled} onChange={() => void toggle(a)} />,
                fallback: targetName(a),
                prot: t(`prot.preset.${a.protection.preset}`),
                actions: (
                  <div className="cai-row-actions cai-agent-actions">
                    <Button variant="ghost" viewOk onClick={() => setEditing(a)}>
                      {t('action.edit')}
                    </Button>
                    <Button
                      variant="ghost"
                      onClick={() => {
                        setExtension(extensions[0]?.id ?? '');
                        setTesting(a);
                      }}
                    >
                      {t('agent.test')}
                    </Button>
                    <Button variant="ghost" onClick={() => setDeleting(a)}>
                      {t('agent.delete')}
                    </Button>
                  </div>
                ),
              }))}
            />
          </>
        )}
      </Panel>

      {wizard ? <AgentWizard options={options} onClose={() => setWizard(false)} onSaved={saved} /> : null}
      {editing ? <AgentEditor agent={editing} options={options} onClose={() => setEditing(null)} onSaved={saved} /> : null}
      {deleting ? (
        <Confirm title={t('agent.delete')} body={t('agent.delete_body', { name: deleting.name })} confirmLabel={t('agent.delete')} danger onCancel={() => setDeleting(null)} onConfirm={() => void remove(deleting)} />
      ) : null}
      {testing ? (
        <Modal
          title={t('agent.test_title', { name: testing.name })}
          size="sm"
          onClose={() => setTesting(null)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setTesting(null)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" busy={busy} disabled={extension === ''} onClick={() => void test()}>
                {t('agent.test')}
              </Button>
            </>
          }
        >
          <p className="cai-hint">{t('agent.test_hint')}</p>
          <Field name="test_extension" label={t('agent.test_extension')} help={t('help.agent.test_extension')}>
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
