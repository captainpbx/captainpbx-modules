import { useT } from '@captaincore/i18n';

export type RailStep = {
  key: string;
  title: string;
  state: 'done' | 'errors' | 'current' | 'working' | 'upcoming';
  count: number | null;
  canOpen: boolean;
};

/** The import's steps down the side: where you are, what is saved, and a way back to any saved step. */
export function StepRail({ steps, open, onOpen }: { steps: RailStep[]; open: string; onOpen: (key: string) => void }) {
  const t = useT('captainimport');
  const saved = steps.filter((s) => s.state === 'done' || s.state === 'errors').length;
  const pct = Math.round((saved / Math.max(1, steps.length)) * 100);
  return (
    <nav className="ci-rail" aria-label={t('rail.label')}>
      <div className="ci-rail-head">
        <span>{t('rail.title')}</span>
        <span className="ci-rail-pct">{t('rail.saved', { n: String(saved), total: String(steps.length) })}</span>
      </div>
      <div className="ci-rail-bar" aria-hidden="true">
        <span style={{ width: `${pct}%` }} />
      </div>
      <ol className="ci-rail-list">
        {steps.map((step, i) => (
          <li key={step.key}>
            <button
              type="button"
              className={`ci-rail-step is-${step.state}${step.key === open ? ' is-open' : ''}`}
              disabled={!step.canOpen}
              aria-current={step.key === open ? 'step' : undefined}
              title={t(`rail.state.${step.state}`)}
              onClick={() => onOpen(step.key)}
            >
              <span className="ci-rail-mark" aria-hidden="true">
                {step.state === 'done' ? '✓' : step.state === 'errors' ? '!' : i + 1}
              </span>
              <span className="ci-rail-text">
                <span className="ci-rail-name">{step.title}</span>
                <span className="ci-rail-meta">
                  {step.state === 'working'
                    ? t('rail.state.working')
                    : step.count !== null && step.count > 0
                      ? t('rail.items', { n: step.count.toLocaleString() })
                      : t(`rail.state.${step.state}`)}
                </span>
              </span>
            </button>
          </li>
        ))}
      </ol>
    </nav>
  );
}
