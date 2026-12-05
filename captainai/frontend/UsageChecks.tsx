import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Badge, ColHelp, Panel, Table } from '@captaincore/ui';

type Check = { driver: string; day: string; feature: string; ours: number; theirs: number; status: string };

/** Yesterday's numbers next to the vendor's own report. */
export function UsageChecks({ features }: { features: string[] }) {
  const t = useT('captainai');
  const [checks, setChecks] = useState<Check[]>([]);

  useEffect(() => {
    void api('GET', '/api/v1/captainai/platform/usage/checks').then((res) => {
      if (res.ok) setChecks((res.data as { checks: Check[] }).checks ?? []);
    });
  }, []);

  const shown = checks.filter((c) => features.includes(c.feature));

  const amount = (n: number, feature: string): string =>
    feature === 'speech' ? t('usage.characters', { n: n.toLocaleString() }) : t('usage.minutes', { n: (n / 60).toFixed(1) });

  return (
    <Panel title={t('check.title')}>
      <p className="cai-hint">{t('check.hint')}</p>
      <Table
        columns={[
          { key: 'day', header: <ColHelp label={t('check.day')} help={t('help.check.day')} /> },
          { key: 'vendor', header: <ColHelp label={t('usage.vendor')} help={t('help.usage.vendor')} /> },
          { key: 'feature', header: <ColHelp label={t('usage.feature')} help={t('help.usage.feature')} /> },
          { key: 'ours', header: <ColHelp label={t('check.ours')} help={t('help.check.ours')} /> },
          { key: 'theirs', header: <ColHelp label={t('check.theirs')} help={t('help.check.theirs')} /> },
          { key: 'status', header: <ColHelp label={t('usage.result')} help={t('help.check.status')} /> },
        ]}
        rows={shown.map((c) => {
          const known = c.status === 'ok' || c.status === 'different';
          return {
            key: `${c.driver}${c.day}${c.feature}`,
            day: c.day,
            vendor: c.driver,
            feature: t(`usage.feature.${c.feature}`),
            ours: amount(c.ours, c.feature),
            theirs: known ? amount(c.theirs, c.feature) : '—',
            status: <Badge tone={c.status === 'ok' ? 'ok' : known ? 'warn' : 'muted'}>{t(`check.status.${c.status}`)}</Badge>,
          };
        })}
        empty={shown.length === 0 ? t('check.empty') : undefined}
      />
    </Panel>
  );
}
