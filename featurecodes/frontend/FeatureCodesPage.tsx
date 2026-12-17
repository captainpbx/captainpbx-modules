import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import {
  Alert,
  Badge,
  Button,
  CellSub,
  CellTitle,
  DataTable,
  HelpTip,
  Page,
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
  help?: string;
};

export function FeatureCodesPage() {
  const t = useT('featurecodes');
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
      toast.success(t('msg.saved'), 'Use Sync & Apply in the header when ready');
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
      toast.success(t('msg.reset_to_default'), 'Use Sync & Apply in the header when ready');
      notifyApplyStateChanged();
      await reload();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'reset_failed');
    } finally {
      setBusyId(null);
    }
  }

  return (
    <Page title={t('page.title')} lede={t('lede.short_codes_people_dial_to_use_a_feature_fro')} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {incall.length > 0 ? (
        <>
          <DataTable
            title={t('title.during_a_call')}
            label={t('title.during_a_call')}
            rows={incall}
            rowKey={(code) => code.id}
            columns={[
              { key: 'feature', label: t('label.feature'), render: (code) => <Feature code={code} /> },
              { key: 'module', label: t('label.module'), render: (code) => code.module },
              { key: 'digits', label: t('label.digits'), render: (code) => <code>{code.pattern}</code> },
            ]}
          />
        </>
      ) : null}
      <DataTable
        title={t('title.from_an_idle_phone')}
        label={t('title.from_an_idle_phone')}
        loading={loading}
        rows={codes}
        rowKey={(code) => code.id}
        empty={<p>{t('text.installed_modules_have_not_registered_any_fe')}</p>}
        columns={[
          { key: 'feature', label: t('label.feature'), render: (code) => <Feature code={code} /> },
          { key: 'module', label: t('label.module'), render: (code) => code.module },
          {
            key: 'digits',
            label: t('label.digits'),
            render: (code) => (
              <div className="fc-digits">
                <input
                  value={drafts[code.id] ?? code.pattern}
                  disabled={busyId === code.id}
                  onChange={(e) => setDrafts((d) => ({ ...d, [code.id]: e.target.value }))}
                  aria-label={t('aria_label.digits_for', { label: String(code.label) })}
                />
                {(drafts[code.id] ?? code.pattern) !== code.pattern ? (
                  <Button variant="primary" disabled={busyId === code.id} onClick={() => void save(code, { pattern: drafts[code.id] })}>
                    {t('text.save')}
                  </Button>
                ) : code.is_default ? null : (
                  <Button variant="ghost" disabled={busyId === code.id} onClick={() => void reset(code)}>
                    {t('text.use_the_default')}
                  </Button>
                )}
              </div>
            ),
          },
          {
            key: 'enabled',
            label: t('label.status'),
            render: (code) => (
              <Toggle
                checked={code.enabled}
                disabled={busyId === code.id}
                onChange={(on) => void save(code, { enabled: on })}
                onLabel={t('onlabel.on')}
                offLabel={t('offlabel.off')}
              />
            ),
          },
        ]}
      />
    </Page>
  );
}

function Feature({ code }: { code: InCallCode & Partial<Pick<FeatureCode, 'is_default' | 'prefix'>> }) {
  const t = useT('featurecodes');
  return (
    <>
      <div className="fc-feature">
        <CellTitle>{code.label}</CellTitle>
        {code.help ? <HelpTip float label={code.label} help={code.help} /> : null}
        {code.is_default === false ? <Badge>{t('text.custom')}</Badge> : null}
      </div>
      {code.prefix ? <CellSub>{t('text.dial_the_code_then_the_extension')}</CellSub> : null}
    </>
  );
}
