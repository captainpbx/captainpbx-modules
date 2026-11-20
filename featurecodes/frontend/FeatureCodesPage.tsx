import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import {
  Alert,
  Badge,
  Button,
  CellSub,
  CellTitle,
  EmptyState,
  HelpTip,
  Page,
  Table,
  Toggle,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import './featurecodes.css';

export const routePath = '/feature-codes';

type FeatureCode = {
  id: string;
  module: string;
  label: string;
  default_pattern: string;
  pattern: string;
  enabled: boolean;
  enabled_by_default: boolean;
  pattern_overridden: boolean;
  enabled_overridden: boolean;
  is_default: boolean;
  prefix?: boolean;
  help?: string;
};

type InCallCode = {
  id: string;
  module: string;
  label: string;
  pattern: string;
  help: string;
};

export function FeatureCodesPage() {
  const toast = useToast();
  const [codes, setCodes] = useState<FeatureCode[]>([]);
  const [incall, setIncall] = useState<InCallCode[]>([]);
  const [error, setError] = useState('');
  const [drafts, setDrafts] = useState<Record<string, string>>({});
  const [busyId, setBusyId] = useState<string | null>(null);
  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
      const res = await api('GET', '/api/v1/featurecodes');
      if (!res.ok) {
        throw new Error(String(res.data.error ?? 'load_failed'));
      }
      const list = Array.isArray(res.data.codes) ? (res.data.codes as FeatureCode[]) : [];
      setCodes(list);
      setIncall(Array.isArray(res.data.incall) ? (res.data.incall as InCallCode[]) : []);
      const next: Record<string, string> = {};
      for (const c of list) {
        next[c.id] = c.pattern;
      }
      setDrafts(next);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  async function save(code: FeatureCode, patch: { pattern?: string; enabled?: boolean }): Promise<void> {
    setBusyId(code.id);
    setError('');
    try {
      const res = await api('PATCH', `/api/v1/featurecodes/${encodeURIComponent(code.id)}`, patch);
      if (!res.ok) {
        const fields = res.data.fields as Record<string, string[]> | undefined;
        const collision = fields?.pattern?.[0]?.startsWith('collision:');
        throw new Error(
          collision
            ? 'That code collides with another enabled feature'
            : String(res.data.message ?? res.data.error ?? 'save_failed'),
        );
      }
      toast.success('Saved', 'Use Sync & Apply in the header when ready');
      notifyApplyStateChanged();
      await reload();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'save_failed');
    } finally {
      setBusyId(null);
    }
  }

  async function reset(code: FeatureCode): Promise<void> {
    setBusyId(code.id);
    setError('');
    try {
      const res = await api('POST', `/api/v1/featurecodes/${encodeURIComponent(code.id)}/reset`);
      if (!res.ok) {
        throw new Error(String(res.data.message ?? res.data.error ?? 'reset_failed'));
      }
      toast.success('Reset to default', 'Use Sync & Apply in the header when ready');
      notifyApplyStateChanged();
      await reload();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'reset_failed');
    } finally {
      setBusyId(null);
    }
  }

  return (
    <Page title="Feature Codes" loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {incall.length > 0 ? (
        <>
          <h2 className="fc-section">During a call</h2>
          <Table>
            <thead>
              <tr>
                <th>Feature</th>
                <th>Module</th>
                <th>Digits</th>
              </tr>
            </thead>
            <tbody>
              {incall.map((code) => (
                <tr key={code.id}>
                  <td>
                    <div className="fc-feature">
                      <CellTitle>{code.label}</CellTitle>
                      {code.help ? <HelpTip float label={code.label} help={code.help} /> : null}
                    </div>
                  </td>
                  <td>{code.module}</td>
                  <td>
                    <code>{code.pattern}</code>
                  </td>
                </tr>
              ))}
            </tbody>
          </Table>
        </>
      ) : null}
      <h2 className="fc-section">Idle dial</h2>
      {codes.length === 0 && !loading ? (
        <EmptyState title="No feature codes">
          Installed modules have not registered any feature codes yet.
        </EmptyState>
      ) : (
        <Table empty={!loading && codes.length === 0 ? 'No feature codes.' : undefined}>
          <thead>
            <tr>
              <th>Feature</th>
              <th>Module</th>
              <th>Digits</th>
              <th>Enabled</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {codes.map((code) => (
              <tr key={code.id}>
                <td>
                  <div className="fc-feature">
                    <CellTitle>{code.label}</CellTitle>
                    {code.help ? <HelpTip float label={code.label} help={code.help} /> : null}
                    {!code.is_default ? <Badge tone="warn">Custom</Badge> : null}
                  </div>
                  <CellSub>
                    {code.id}
                    {code.prefix ? ' · plus extension' : ''}
                  </CellSub>
                </td>
                <td>{code.module}</td>
                <td>
                  <div className="fc-digits">
                    <input
                      value={drafts[code.id] ?? code.pattern}
                      disabled={busyId === code.id}
                      onChange={(e) => setDrafts((d) => ({ ...d, [code.id]: e.target.value }))}
                      aria-label={`Digits for ${code.label}`}
                    />
                    <Button
                      variant="secondary"
                      disabled={busyId === code.id || (drafts[code.id] ?? '') === code.pattern}
                      onClick={() => void save(code, { pattern: drafts[code.id] })}
                    >
                      Save
                    </Button>
                  </div>
                </td>
                <td>
                  <Toggle
                    checked={code.enabled}
                    disabled={busyId === code.id}
                    onChange={(on) => void save(code, { enabled: on })}
                    onLabel="On"
                    offLabel="Off"
                  />
                </td>
                <td>
                  <Button
                    variant="secondary"
                    disabled={busyId === code.id || code.is_default}
                    onClick={() => void reset(code)}
                  >
                    Reset
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </Table>
      )}
    </Page>
  );
}
