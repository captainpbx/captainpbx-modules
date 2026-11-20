import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Page, Tabs, useViewOnly } from '@captaincore/ui';
import './captaincode.css';
import { CodeEditor } from './CodeEditor';
import { ActiveIncidents } from './Incidents';
import { ActivateDialog, CodesPanel, LocationsPanel, SettingsPanel } from './Panels';
import { call, type Code, type Draft, type Location, type Options } from './codeTypes';

const TABS = ['active', 'codes', 'locations', 'settings'] as const;

export function CaptainCodePage() {
  const t = useT('captaincode');
  const viewOnly = useViewOnly();
  const [tab, setTab] = useState<string>('active');
  const [options, setOptions] = useState<Options | null>(null);
  const [codes, setCodes] = useState<Code[]>([]);
  const [locations, setLocations] = useState<Location[]>([]);
  const [editing, setEditing] = useState<Draft | null>(null);
  const [activating, setActivating] = useState(false);
  const [error, setError] = useState('');

  async function load(): Promise<void> {
    try {
      const [o, c, l] = await Promise.all([
        call<Options>('GET', '/api/v1/captaincode/options'),
        call<{ codes: Code[] }>('GET', '/api/v1/captaincode/codes'),
        call<{ locations: Location[] }>('GET', '/api/v1/captaincode/locations'),
      ]);
      if (viewOnly) {
        o.can = { write: false, respond: false, activate: false, record: false };
      }
      setOptions(o);
      setCodes(c.codes);
      setLocations(l.locations);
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
  const readOnly = !options.can.write && !options.can.respond && !options.can.activate;

  return (
    <Page
      className="cc-page"
      title={t('page.title')}
      lede={t('page.lede')}
      actions={
        options.can.activate ? (
          <Button type="button" variant="danger" onClick={() => setActivating(true)}>
            {t('action.call_code')}
          </Button>
        ) : undefined
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {readOnly ? (
        <div className="cc-banner">
          <Alert tone="info">{t('banner.read_only')}</Alert>
        </div>
      ) : null}
      {!options.voice_available ? (
        <div className="cc-banner">
          <Alert tone="warning">{t('banner.no_voice')}</Alert>
        </div>
      ) : null}
      <Tabs className="cc-tabs" tabs={TABS.map((x) => ({ id: x, label: t(`tab.${x}`) }))} current={tab} onChange={setTab} fullWidth />
      {tab === 'active' ? <ActiveIncidents options={options} /> : null}
      {tab === 'codes' ? (
        <CodesPanel
          options={options}
          codes={codes}
          onEdit={setEditing}
          onChanged={() => void load()}
          onIncidents={(id) => {
            window.history.pushState({}, '', `/captain-code-reports?code_id=${encodeURIComponent(id)}`);
            window.dispatchEvent(new PopStateEvent('popstate'));
          }}
        />
      ) : null}
      {tab === 'locations' ? <LocationsPanel options={options} locations={locations} onChanged={() => void load()} /> : null}
      {tab === 'settings' ? <SettingsPanel options={options} onSaved={() => void load()} /> : null}
      {editing ? (
        <CodeEditor
          options={options}
          initial={editing}
          onClose={() => setEditing(null)}
          onSaved={() => void load()}
          onDeleted={() => {
            setEditing(null);
            void load();
          }}
        />
      ) : null}
      {activating ? (
        <ActivateDialog
          options={options}
          codes={codes}
          onClose={() => setActivating(false)}
          onDone={() => {
            setActivating(false);
            setTab('active');
          }}
        />
      ) : null}
    </Page>
  );
}
