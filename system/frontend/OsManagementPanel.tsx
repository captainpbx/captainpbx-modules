import { useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Panel, Spinner, useToast } from '@captaincore/ui';

type PkgChange = {
  name?: string;
  from?: string;
  to?: string;
};

type UpdatesState = {
  held?: string[];
  safe?: PkgChange[];
  timers_masked?: boolean;
  agent?: { available?: boolean; ok?: boolean; message?: string };
  apply?: { applied?: boolean; message?: string };
};

type HeldFamily = { id: string; label: string; packages: string[] };

const FAMILY_ORDER = ['PHP', 'Node', 'MariaDB', 'Nginx', 'Redis', 'Mail', 'Held'] as const;

function packageFamily(name: string): (typeof FAMILY_ORDER)[number] {
  const n = name.toLowerCase();
  if (n.startsWith('php')) {
    return 'PHP';
  }
  if (n === 'npm' || n.startsWith('node') || n.startsWith('libnode')) {
    return 'Node';
  }
  if (n.startsWith('mariadb')) {
    return 'MariaDB';
  }
  if (n.startsWith('nginx') || n.startsWith('libnginx')) {
    return 'Nginx';
  }
  if (n.startsWith('redis')) {
    return 'Redis';
  }
  if (n.startsWith('postfix') || n.startsWith('libsasl')) {
    return 'Mail';
  }
  return 'Held';
}

function groupHeld(held: string[]): HeldFamily[] {
  const buckets = new Map<string, string[]>();
  for (const name of held) {
    const family = packageFamily(name);
    const list = buckets.get(family) ?? [];
    list.push(name);
    buckets.set(family, list);
  }
  return FAMILY_ORDER.filter((id) => buckets.has(id)).map((id) => ({
    id,
    label: id,
    packages: (buckets.get(id) ?? []).slice().sort(),
  }));
}

export function OsManagementPanel() {
  const t = useT('system');
  const toast = useToast();
  const [updates, setUpdates] = useState<UpdatesState | null>(null);
  const [busy, setBusy] = useState(false);
  const [busyAction, setBusyAction] = useState<'check' | 'apply' | null>(null);

  async function load(): Promise<void> {
    const res = await api('GET', '/api/v1/captainsystem/updates');
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string'
          ? res.data.message
          : typeof res.data.error === 'string'
            ? res.data.error
            : t('os.toast.failed');
      toast.error(msg);
      return;
    }
    setUpdates((res.data.updates as UpdatesState | undefined) ?? null);
  }

  useEffect(() => {
    void load();
  }, []);

  async function onAction(action: 'check' | 'apply'): Promise<void> {
    setBusy(true);
    setBusyAction(action);
    const body: Record<string, unknown> = { action };
    if (action === 'apply') {
      body.scope = 'safe';
    }
    try {
      const res = await api('POST', '/api/v1/captainsystem/updates', body);
      if (!res.ok) {
        const msg =
          typeof res.data.message === 'string'
            ? res.data.message
            : typeof res.data.error === 'string'
              ? res.data.error
              : t('os.toast.failed');
        toast.error(msg);
        return;
      }
      const next = res.data.updates as UpdatesState | undefined;
      if (next) {
        setUpdates(next);
      }
      const apply = next?.apply;
      if (apply?.applied === false && apply.message) {
        toast.error(apply.message);
        return;
      }
      if (action === 'check') {
        toast.success(apply?.message || t('os.toast.checked'));
        return;
      }
      toast.success(apply?.message || t('os.toast.applied'));
    } finally {
      setBusy(false);
      setBusyAction(null);
    }
  }

  const held = updates?.held ?? [];
  const safe = updates?.safe ?? [];
  const heldFamilies = useMemo(() => groupHeld(held), [held]);

  return (
    <Panel title={t('os.panel_title')}>
      <div className={`updatecenter-os${busy ? ' is-busy' : ''}`}>
        {busy ? (
          <div className="updatecenter-os-busy" role="status" aria-live="polite">
            <Spinner block />
            <p>
              {busyAction === 'apply' ? t('os.busy.apply') : t('os.busy.check')}
            </p>
          </div>
        ) : null}
        <Alert tone="warning">{t('os.stack_frozen')}</Alert>
        {updates?.agent?.available === false ? (
          <Alert tone="warning">{updates.agent.message || t('os.toast.failed')}</Alert>
        ) : null}
        {heldFamilies.length > 0 ? (
          <details className="updatecenter-os-held">
            <summary>
              <span className="updatecenter-os-held-title">{t('os.label.held')}</span>
              <span className="updatecenter-os-held-count">
                {held.length} · {t('os.label.held_forever')}
              </span>
            </summary>
            <div className="updatecenter-os-held-body">
              {heldFamilies.map((family) => (
                <details key={family.id} className="updatecenter-os-held-family" open={family.packages.length <= 8}>
                  <summary>
                    <span>{family.label}</span>
                    <span className="updatecenter-os-held-count">{family.packages.length}</span>
                  </summary>
                  <ul className="updatecenter-os-held-list">
                    {family.packages.map((name) => (
                      <li key={name}>
                        <code>{name}</code>
                      </li>
                    ))}
                  </ul>
                </details>
              ))}
            </div>
          </details>
        ) : null}
        {safe.length > 0 ? (
          <div className="updatecenter-os-tiles">
            {safe.map((row: PkgChange) => (
              <article key={row.name || 'pkg'} className="updatecenter-os-tile" data-tone="safe">
                <span className="updatecenter-os-tile-family">{t('os.label.safe')}</span>
                <strong className="updatecenter-os-tile-name">{row.name}</strong>
                <span className="updatecenter-os-tile-meta">
                  {row.from || '?'} → {row.to || '?'}
                </span>
              </article>
            ))}
          </div>
        ) : (
          <p className="ax-help-text">{t('os.help.no_safe')}</p>
        )}
        <div className="ax-actions">
          <Button
            type="button"
            variant="primary"
            busy={busyAction === 'check'}
            disabled={busy}
            onClick={() => void onAction('check')}
          >
            {t('os.action.check')}
          </Button>
          <Button
            type="button"
            busy={busyAction === 'apply'}
            disabled={busy || safe.length === 0}
            onClick={() => void onAction('apply')}
          >
            {t('os.action.apply_safe')}
          </Button>
        </div>
      </div>
    </Panel>
  );
}
