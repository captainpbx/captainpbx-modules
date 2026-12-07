import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, useToast, useViewOnly } from '@captaincore/ui';
import { PreviewTable } from './PreviewTable';

type Item = {
  id: string;
  kind: string;
  natural_key: string;
  status: string;
};

type Job = {
  id: string;
  current_step: string | null;
};

export function IdentityStep({
  job,
  step,
  onMapped,
}: {
  job: Job;
  step: 'teams' | 'people' | 'desks';
  onMapped: () => Promise<void>;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [items, setItems] = useState<Item[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    void api<{ items: Item[] }>(`/api/v1/captainimport/jobs/${job.id}/items?step=${step}`).then((res) => {
      setItems(res.items ?? []);
    });
  }, [job.id, step, job.current_step]);

  async function map(): Promise<void> {
    setBusy(true);
    try {
      await api(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/map`, { method: 'POST', json: {} });
      toast(t('toast.mapped'), 'ok');
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="captainimport-identity">
      <h2>{t(`step.${step}`)}</h2>
      <p className="captainimport-lede">{t(`map.lede.${step}`)}</p>
      <PreviewTable items={items} kindLabel={(kind) => (kind === 'empty' ? t('preview.empty') : t(`kind.${kind}`, { kind }))} />
      <Button variant="primary" disabled={viewOnly || busy} onClick={() => void map()}>
        {t('action.map')}
      </Button>
    </section>
  );
}
