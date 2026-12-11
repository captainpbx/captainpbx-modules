import { useEffect, useMemo, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button } from '@captaincore/ui';
import { FilterTabs, SearchBox, type FilterTab } from './grid';

type Status = 'imported' | 'partial' | 'not_supported' | 'not_needed' | 'empty';

type PlanModule = {
  id: string;
  name: string;
  area: string;
  status: Status;
  reason: string | null;
  known: boolean;
  steps: string[];
  rows: number | null;
  left_behind: Record<string, number | null>;
  options_left: number;
};

export type Plan = {
  version: string | null;
  areas: { key: string; count: number | null; step: string }[];
  summary: Record<Status, number>;
  modules: PlanModule[];
  detail: boolean;
  custom: { files: number; dialplan: number };
};

const TONE: Record<Status, FilterTab['tone']> = {
  partial: 'warn',
  not_supported: 'bad',
  imported: 'ok',
  not_needed: 'muted',
  empty: 'muted',
};

const PILL: Record<Status, string> = {
  imported: 'ready',
  partial: 'check',
  not_supported: 'blocked',
  not_needed: 'skipped',
  empty: 'skipped',
};

/** "tables.broadcast_campaigns" → "broadcast campaigns" */
function keyLabel(key: string): string {
  return key.replace(/^(?:usermantables|tables)\./i, '').replace(/[_.]+/g, ' ').trim();
}

function moduleLabel(t: ReturnType<typeof useT>, mod: PlanModule): string {
  if (mod.known) {
    const label = t(`coverage.module.${mod.id}`);
    if (label !== `coverage.module.${mod.id}`) {
      return label;
    }
  }
  return mod.name.charAt(0).toUpperCase() + mod.name.slice(1);
}

/**
 * Import plan: everything in the backup, by area, and what happens to each old-system module.
 * Read-only. Nothing is written until Go live.
 */
export function PlanStep({
  jobId,
  position,
  seen,
  onContinue,
}: {
  jobId: string;
  position: { n: number; total: number };
  seen: boolean;
  onContinue: () => void;
}) {
  const t = useT('captainimport');
  const [plan, setPlan] = useState<Plan | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [filter, setFilter] = useState<'all' | Status>('all');
  const [q, setQ] = useState('');
  const [open, setOpen] = useState<string | null>(null);

  useEffect(() => {
    let stop = false;
    void api('GET', `/api/v1/captainimport/jobs/${jobId}/plan`).then((res) => {
      if (stop) {
        return;
      }
      if (!res.ok) {
        setError(formatApiError(res.data, t('plan.load_failed')));
        return;
      }
      setPlan(res.data as unknown as Plan);
    });
    return () => {
      stop = true;
    };
  }, [jobId, t]);

  const shown = useMemo(() => {
    if (!plan) {
      return [];
    }
    const needle = q.trim().toLowerCase();
    return plan.modules.filter(
      (m) =>
        (filter === 'all' || m.status === filter) &&
        (needle === '' || m.id.includes(needle) || moduleLabel(t, m).toLowerCase().includes(needle)),
    );
  }, [plan, filter, q, t]);

  if (error) {
    return <Alert tone="danger">{error}</Alert>;
  }

  const tabs: FilterTab[] = plan
    ? [
        { id: 'all', label: t('plan.filter.all'), count: plan.modules.length },
        ...(['partial', 'not_supported', 'imported', 'not_needed', 'empty'] as Status[])
          .filter((s) => (plan.summary[s] ?? 0) > 0)
          .map((s) => ({ id: s, label: t(`plan.status.${s}`), count: plan.summary[s] ?? 0, tone: TONE[s] })),
      ]
    : [];
  const gaps = plan ? (plan.summary.partial ?? 0) + (plan.summary.not_supported ?? 0) : 0;

  return (
    <section className="ci-step ci-plan">
      <header className="ci-step-head">
        <div className="ci-step-titles">
          <p className="ci-eyebrow">{t('wizard.here', { n: String(position.n), total: String(position.total) })}</p>
          <h2>{t('step.plan')}</h2>
          <p className="ci-lede">{t('plan.lede')}</p>
        </div>
        {plan?.version ? <span className="ci-step-state">{t('plan.version', { v: plan.version })}</span> : null}
      </header>

      {plan === null ? (
        <div className="ci-preparing">
          <div className="captainimport-bar is-large is-busy" role="progressbar">
            <span />
          </div>
        </div>
      ) : (
        <>
          <section className="ci-plan-section">
            <h3>{t('plan.areas_title')}</h3>
            {plan.areas.length === 0 ? (
              <p className="ci-dim">{t('plan.areas_none')}</p>
            ) : (
              <ul className="ci-plan-areas">
                {plan.areas.map((area) => (
                  <li key={area.key} className="ci-plan-area" title={t('plan.area_step', { step: t(`step.${area.step}`) })}>
                    <span className="ci-plan-area-count">{area.count === null ? '✓' : area.count.toLocaleString()}</span>
                    <span className="ci-plan-area-label">{t(`plan.area.${area.key}`)}</span>
                    <span className="ci-plan-area-step">{t(`step.${area.step}`)}</span>
                  </li>
                ))}
              </ul>
            )}
          </section>

          {plan.custom.files + plan.custom.dialplan > 0 ? (
            <div className="ci-banner is-info">
              <div className="ci-banner-text">
                <strong>{t('plan.custom_title')}</strong>
                <span>
                  {t('plan.custom_body', { files: plan.custom.files.toLocaleString(), dialplan: plan.custom.dialplan.toLocaleString() })}
                </span>
              </div>
            </div>
          ) : null}

          <section className="ci-plan-section">
            <div className="ci-plan-section-head">
              <div>
                <h3>{t('plan.modules_title', { n: String(plan.modules.length) })}</h3>
                <p className="ci-lede">{gaps > 0 ? t('plan.modules_gaps', { n: String(gaps) }) : t('plan.modules_ok')}</p>
              </div>
            </div>
            {!plan.detail ? <Alert tone="info">{t('plan.no_detail')}</Alert> : null}
            <FilterTabs tabs={tabs} current={filter} onChange={(id) => setFilter(id as 'all' | Status)} />
            <div className="ci-toolbar">
              <SearchBox value={q} placeholder={t('plan.search')} help={t('help.plan_search')} onSearch={setQ} />
            </div>
            <div className="ci-table-wrap">
              <table className="ci-table ci-plan-table">
                <thead>
                  <tr>
                    <th scope="col">{t('plan.col.module')}</th>
                    <th scope="col">{t('plan.col.result')}</th>
                    <th scope="col">{t('plan.col.left')}</th>
                    <th scope="col">{t('plan.col.why')}</th>
                  </tr>
                </thead>
                <tbody>
                  {shown.length === 0 ? (
                    <tr>
                      <td colSpan={4}>
                        <div className="ci-empty">{t('grid.none_filtered')}</div>
                      </td>
                    </tr>
                  ) : (
                    shown.map((m: PlanModule) => {
                      const left = Object.entries(m.left_behind);
                      const isOpen = open === m.id;
                      return (
                        <tr key={m.id} className={`ci-row is-plan-${m.status}`}>
                          <td className="ci-col-main">
                            <div className="ci-title">{moduleLabel(t, m)}</div>
                            <div className="ci-sub">{t(`plan.areaname.${m.area}`)}</div>
                          </td>
                          <td>
                            <span className={`ci-pill is-${PILL[m.status as Status]}`} title={t(`plan.status_help.${m.status}`)}>
                              <span className="ci-pill-dot" aria-hidden="true" />
                              {t(`plan.status.${m.status}`)}
                            </span>
                            {m.steps.length > 0 && (m.status === 'imported' || m.status === 'partial') ? (
                              <div className="ci-sub">{m.steps.map((s) => t(`step.${s}`)).join(', ')}</div>
                            ) : null}
                          </td>
                          <td className="ci-plan-left">
                            {left.length === 0 && m.options_left === 0 ? (
                              <span className="ci-dim">—</span>
                            ) : (
                              <>
                                {(isOpen ? left : left.slice(0, 3)).map(([key, n]) => (
                                  <span key={key} className="ci-plan-left-item">
                                    {keyLabel(key)}
                                    {typeof n === 'number' ? <span className="ci-dim"> · {n.toLocaleString()}</span> : null}
                                  </span>
                                ))}
                                {left.length > 3 ? (
                                  <button type="button" className="ci-link" onClick={() => setOpen(isOpen ? null : m.id)}>
                                    {isOpen ? t('plan.less') : t('plan.more', { n: String(left.length - 3) })}
                                  </button>
                                ) : null}
                                {m.options_left > 0 ? (
                                  <span className="ci-plan-left-item ci-dim">{t('plan.options_left', { n: m.options_left.toLocaleString() })}</span>
                                ) : null}
                              </>
                            )}
                          </td>
                          <td className="ci-plan-why">
                            {m.reason ? t(`coverage.reason.${m.reason}`) : m.known ? '' : m.status === 'empty' ? '' : t('coverage.reason.unknown')}
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </section>
        </>
      )}

      <footer className="ci-actionbar">
        <div className="ci-actionbar-status">{t('plan.bar')}</div>
        <div className="ci-actionbar-buttons">
          <Button variant="primary" disabled={plan === null} onClick={onContinue}>
            {seen ? t('plan.back_to_review') : t('plan.start')} →
          </Button>
        </div>
      </footer>
    </section>
  );
}
