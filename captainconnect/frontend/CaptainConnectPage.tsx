import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, EmptyState, Page, Table, Tabs, useViewOnly } from '@captaincore/ui';
import './captainconnect.css';
import { AppWizard, blankApp, CredentialsDialog, draftOf } from './AppWizard';
import { ActivityPanel, appStatus, FlowsPanel, ReferencePanel, SettingsPanel } from './Panels';
import { call, when, type App, type Credentials, type Options } from './connectTypes';

const TABS = ['apps', 'activity', 'flows', 'settings', 'reference'] as const;

export function CaptainConnectPage() {
  const t = useT('captainconnect');
  const viewOnly = useViewOnly();
  const [tab, setTab] = useState<string>('apps');
  const [options, setOptions] = useState<Options | null>(null);
  const [apps, setApps] = useState<App[]>([]);
  const [error, setError] = useState('');

  async function load(): Promise<void> {
    try {
      const [o, a] = await Promise.all([call<Options>('GET', '/api/v1/connect/options'), call<{ apps: App[] }>('GET', '/api/v1/connect/apps')]);
      if (viewOnly) {
        o.can = { write: false };
      }
      setOptions(o);
      setApps(a.apps);
      setError('');
    } catch (e) {
      setError((e as Error).message);
    }
  }

  useEffect(() => {
    void load();
  }, []);

  if (!options) {
    return (
      <Page title={t('page.title')} lede={t('page.lede')} loading={!error}>
        {error ? <Alert tone="danger">{error}</Alert> : null}
      </Page>
    );
  }

  return (
    <Page className="cx-page" title={t('page.title')} lede={t('page.lede')}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!options.can.write ? <Alert tone="info">{t('banner.read_only')}</Alert> : null}
      <Tabs tabs={TABS.map((x) => ({ id: x, label: t(`tab.${x}`) }))} current={tab} onChange={setTab} fullWidth />
      {tab === 'apps' ? <AppsPanel options={options} apps={apps} onChanged={() => void load()} /> : null}
      {tab === 'activity' ? <ActivityPanel options={options} apps={apps} /> : null}
      {tab === 'flows' ? <FlowsPanel options={options} apps={apps} /> : null}
      {tab === 'settings' ? <SettingsPanel options={options} onSaved={() => void load()} /> : null}
      {tab === 'reference' ? <ReferencePanel options={options} /> : null}
    </Page>
  );
}

function AppsPanel({ options, apps, onChanged }: { options: Options; apps: App[]; onChanged: () => void }) {
  const t = useT('captainconnect');
  const [wizard, setWizard] = useState<ReturnType<typeof blankApp> | null>(null);
  const [shown, setShown] = useState<{ app: App; credentials: Credentials } | null>(null);
  const [confirm, setConfirm] = useState<{ kind: 'delete' | 'rotate' | 'secret'; app: App } | null>(null);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');
  const can = options.can.write;

  async function toggle(a: App): Promise<void> {
    setBusy(a.id);
    try {
      await call('PUT', `/api/v1/connect/apps/${a.id}/enabled`, { enabled: !a.enabled });
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  async function confirmed(): Promise<void> {
    if (!confirm) return;
    const { kind, app } = confirm;
    setConfirm(null);
    setError('');
    try {
      if (kind === 'delete') {
        await call('DELETE', `/api/v1/connect/apps/${app.id}`);
      } else {
        const r = await call<{ app: App; credentials: Credentials }>('POST', `/api/v1/connect/apps/${app.id}/rotate`, { signing_secret: kind === 'secret' });
        setShown(r);
      }
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  const newButton = can ? (
    <Button type="button" variant="primary" onClick={() => setWizard(blankApp())}>
      {t('action.connect_app')}
    </Button>
  ) : undefined;

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {notice ? <Alert tone="info">{notice}</Alert> : null}
      {apps.length === 0 ? (
        <EmptyState title={t('apps.empty_title')} action={newButton}>
          {t('apps.empty_body')}
        </EmptyState>
      ) : (
        <>
          <div className="cx-inline cx-gap">{newButton}</div>
          <Table
            columns={[
              { key: 'name', header: t('col.app') },
              { key: 'can', header: t('col.can') },
              { key: 'webhook', header: t('col.webhook') },
              { key: 'status', header: t('col.status') },
              { key: 'actions', header: '' },
            ]}
            rows={apps.map((a) => ({
              key: a.id,
              name: (
                <span>
                  <strong>{a.name}</strong>
                  <br />
                  <span className="cx-muted">{t(`purpose.${a.purpose}`)}</span>
                </span>
              ),
              can: (
                <span className="cx-chips">
                  {a.abilities.map((x) => (
                    <Badge key={x}>{t(`ability_short.${x}`)}</Badge>
                  ))}
                </span>
              ),
              webhook: a.webhook_url ? (
                <span>
                  <code className="cx-url">{a.webhook_url}</code>
                  <br />
                  <span className="cx-muted">{a.last_success_at ? t('apps.last_ok', { at: when(a.last_success_at) }) : t('apps.no_delivery')}</span>
                  {a.last_error ? <div className="cx-bad">{a.last_error}</div> : null}
                </span>
              ) : (
                <span className="cx-muted">{t('apps.no_webhook')}</span>
              ),
              status: appStatus(a, t),
              actions: (
                <span className="cx-inline">
                  <Button type="button" variant="secondary" viewOk onClick={() => setWizard(draftOf(a))}>
                    {can ? t('action.edit') : t('action.view')}
                  </Button>
                  {can ? (
                    <>
                      <Button type="button" variant="ghost" busy={busy === a.id} onClick={() => void toggle(a)}>
                        {a.enabled ? t('action.turn_off') : t('action.turn_on')}
                      </Button>
                      <Button type="button" variant="ghost" onClick={() => setConfirm({ kind: 'rotate', app: a })}>
                        {t('action.new_key')}
                      </Button>
                      <Button type="button" variant="ghost" onClick={() => setConfirm({ kind: 'secret', app: a })}>
                        {t('action.new_secret')}
                      </Button>
                      <Button type="button" variant="ghost" onClick={() => setConfirm({ kind: 'delete', app: a })}>
                        {t('action.delete')}
                      </Button>
                    </>
                  ) : null}
                </span>
              ),
            }))}
          />
        </>
      )}
      {wizard ? (
        <AppWizard
          options={options}
          initial={wizard}
          onClose={() => setWizard(null)}
          onSaved={(app, credentials, changed) => {
            setWizard(null);
            if (credentials) setShown({ app, credentials });
            setNotice(changed ? t('apps.abilities_changed') : '');
            onChanged();
          }}
        />
      ) : null}
      {shown ? <CredentialsDialog app={shown.app} credentials={shown.credentials} baseUrl={options.base_url} onClose={() => setShown(null)} /> : null}
      {confirm ? (
        <Confirm
          title={t(`confirm.${confirm.kind}_title`, { name: confirm.app.name })}
          body={t(`confirm.${confirm.kind}_body`)}
          confirmLabel={t(`confirm.${confirm.kind}_ok`)}
          danger={confirm.kind === 'delete'}
          onCancel={() => setConfirm(null)}
          onConfirm={() => void confirmed()}
        />
      ) : null}
    </div>
  );
}
