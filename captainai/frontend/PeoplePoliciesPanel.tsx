import { useEffect, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Button, HelpTip, useToast } from '@captaincore/ui';

export type PersonPolicy = {
  user_id: string;
  display_name: string;
  login: string;
  call_inbound: boolean;
  call_outbound: boolean;
  call_internal: boolean;
  call_external: boolean;
  voicemail: boolean;
};

type FlagKey = 'call_inbound' | 'call_outbound' | 'call_internal' | 'call_external' | 'voicemail';

const FLAGS: FlagKey[] = ['call_inbound', 'call_outbound', 'call_internal', 'call_external', 'voicemail'];
const PAGE_SIZES = [50, 100, 200] as const;

type Preset = { id: string; labelKey: string; patch: Partial<Record<FlagKey, boolean>> };

const PRESETS: Preset[] = [
  {
    id: 'all_on',
    labelKey: 'bulk.preset_all_on',
    patch: {
      call_inbound: true,
      call_outbound: true,
      call_internal: true,
      call_external: true,
      voicemail: true,
    },
  },
  {
    id: 'external_calls',
    labelKey: 'bulk.preset_external_calls',
    patch: {
      call_inbound: true,
      call_outbound: true,
      call_internal: false,
      call_external: true,
      voicemail: false,
    },
  },
  {
    id: 'inbound_only',
    labelKey: 'bulk.preset_inbound',
    patch: {
      call_inbound: true,
      call_outbound: false,
      call_internal: false,
      call_external: false,
      voicemail: false,
    },
  },
  {
    id: 'vm_only',
    labelKey: 'bulk.preset_vm',
    patch: {
      call_inbound: false,
      call_outbound: false,
      call_internal: false,
      call_external: false,
      voicemail: true,
    },
  },
  {
    id: 'all_off',
    labelKey: 'bulk.preset_all_off',
    patch: {
      call_inbound: false,
      call_outbound: false,
      call_internal: false,
      call_external: false,
      voicemail: false,
    },
  },
];

function initials(name: string, login: string): string {
  const base = (name || login || '?').trim();
  const parts = base.split(/\s+/).filter(Boolean);
  if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
  return base.slice(0, 2).toUpperCase();
}

function Switch({
  checked,
  label,
  onChange,
  disabled,
}: {
  checked: boolean;
  label: string;
  onChange: (next: boolean) => void;
  disabled?: boolean;
}) {
  return (
    <button
      type="button"
      className={`cai-switch${checked ? ' is-on' : ''}`}
      role="switch"
      aria-checked={checked}
      aria-label={label}
      title={label}
      disabled={disabled}
      onClick={() => onChange(!checked)}
    >
      <span className="cai-switch__thumb" />
    </button>
  );
}

function enabledCount(p: PersonPolicy): number {
  return FLAGS.reduce((n, k) => n + (p[k] ? 1 : 0), 0);
}

type PageMeta = {
  total: number;
  matched: number;
  enabled: number;
  page: number;
  per_page: number;
  pages: number;
};

export function PeoplePoliciesPanel() {
  const t = useT('captainai');
  const toast = useToast();
  const [q, setQ] = useState('');
  const [qDebounced, setQDebounced] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState<number>(50);
  const [view, setView] = useState<'all' | 'on' | 'off'>('all');
  const [people, setPeople] = useState<PersonPolicy[]>([]);
  const [meta, setMeta] = useState<PageMeta>({
    total: 0,
    matched: 0,
    enabled: 0,
    page: 1,
    per_page: 50,
    pages: 1,
  });
  const [selected, setSelected] = useState<Record<string, boolean>>({});
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [presetId, setPresetId] = useState('external_calls');
  const [jumpDraft, setJumpDraft] = useState('1');
  const loadSeq = useRef(0);

  const flagTitle = (key: FlagKey): string => {
    switch (key) {
      case 'call_inbound':
        return t('flag.inbound_full');
      case 'call_outbound':
        return t('flag.outbound_full');
      case 'call_internal':
        return t('flag.internal_full');
      case 'call_external':
        return t('flag.external_full');
      case 'voicemail':
        return t('flag.voicemail_full');
    }
  };

  useEffect(() => {
    const id = window.setTimeout(() => setQDebounced(q.trim()), 250);
    return () => window.clearTimeout(id);
  }, [q]);

  useEffect(() => {
    setPage(1);
  }, [qDebounced, view, perPage]);

  async function loadPage(nextPage = page, nextPer = perPage, nextQ = qDebounced, nextView = view) {
    const seq = ++loadSeq.current;
    setLoading(true);
    const params = new URLSearchParams({
      page: String(nextPage),
      per_page: String(nextPer),
      view: nextView,
    });
    if (nextQ) params.set('q', nextQ);
    const res = await api('GET', `/api/v1/captainai/tenant/people?${params}`);
    if (seq !== loadSeq.current) return;
    setLoading(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('toast.people_failed')));
      return;
    }
    const data = res.data as PageMeta & { people: PersonPolicy[] };
    setPeople(data.people ?? []);
    const pages = Math.max(1, data.pages ?? 1);
    const safePage = Math.min(Math.max(1, data.page ?? 1), pages);
    setMeta({
      total: data.total ?? 0,
      matched: data.matched ?? 0,
      enabled: data.enabled ?? 0,
      page: safePage,
      per_page: data.per_page ?? nextPer,
      pages,
    });
    setJumpDraft(String(safePage));
  }

  useEffect(() => {
    void loadPage(page, perPage, qDebounced, view);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- intentional page/filter drivers
  }, [page, perPage, qDebounced, view]);

  const selectedIds = Object.keys(selected).filter((id) => selected[id]);
  const selectedCount = selectedIds.length;
  const pageAllSelected = people.length > 0 && people.every((p) => selected[p.user_id]);
  const rangeFrom = meta.matched === 0 ? 0 : (meta.page - 1) * meta.per_page + 1;
  const rangeTo = Math.min(meta.matched, meta.page * meta.per_page);

  function toggleSelect(id: string, on: boolean) {
    setSelected((prev) => ({ ...prev, [id]: on }));
  }

  function selectPage(on: boolean) {
    setSelected((prev) => {
      const next = { ...prev };
      for (const p of people) next[p.user_id] = on;
      return next;
    });
  }

  function clearSelection() {
    setSelected({});
  }

  function patchLocal(userId: string, patch: Partial<Record<FlagKey, boolean>>) {
    setPeople((rows) => rows.map((p) => (p.user_id === userId ? { ...p, ...patch } : p)));
  }

  async function saveOne(userId: string, key: FlagKey, next: boolean) {
    const person = people.find((p) => p.user_id === userId);
    if (!person) return;
    const before = { ...person };
    const wasOn = enabledCount(before) > 0;
    patchLocal(userId, { [key]: next });
    const optimistic = { ...before, [key]: next };
    const nowOn = enabledCount(optimistic) > 0;
    if (wasOn !== nowOn) {
      setMeta((m) => ({ ...m, enabled: Math.max(0, m.enabled + (nowOn ? 1 : -1)) }));
    }
    const body = {
      call_inbound: key === 'call_inbound' ? next : person.call_inbound,
      call_outbound: key === 'call_outbound' ? next : person.call_outbound,
      call_internal: key === 'call_internal' ? next : person.call_internal,
      call_external: key === 'call_external' ? next : person.call_external,
      voicemail: key === 'voicemail' ? next : person.voicemail,
    };
    const res = await api('PUT', `/api/v1/captainai/tenant/people/${userId}`, body);
    if (!res.ok) {
      patchLocal(userId, before);
      if (wasOn !== nowOn) {
        setMeta((m) => ({ ...m, enabled: Math.max(0, m.enabled + (wasOn ? 1 : -1)) }));
      }
      toast.error(formatApiError(res.data, t('toast.people_failed')));
      return;
    }
    const saved = (res.data as { person?: PersonPolicy }).person;
    if (saved) patchLocal(userId, saved);
  }

  async function runBulk(
    patch: Partial<Record<FlagKey, boolean>>,
    mode: 'selected' | 'matching' | 'all',
  ) {
    if (mode === 'selected' && selectedCount === 0) {
      toast.error(t('bulk.need_selection'));
      return;
    }
    if (mode === 'all' && !(await askFirst(t('bulk.confirm_all', { count: meta.total }), { danger: false }))) {
      return;
    }
    if (mode === 'matching' && !(await askFirst(t('bulk.confirm_matching', { count: meta.matched }), { danger: false }))) {
      return;
    }
    setBusy(true);
    const body: Record<string, unknown> = { patch };
    if (mode === 'all') body.apply_all = true;
    else if (mode === 'matching') {
      body.apply_matching = true;
      body.q = qDebounced;
      body.view = view;
    } else body.user_ids = selectedIds;

    const res = await api('PUT', '/api/v1/captainai/tenant/people/bulk', body);
    setBusy(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('toast.people_failed')));
      return;
    }
    const data = res.data as { updated: number };
    toast.success(t('bulk.updated', { count: data.updated ?? 0 }));
    clearSelection();
    await loadPage(meta.page, meta.per_page, qDebounced, view);
  }

  function chosenPreset(): Preset {
    return PRESETS.find((p) => p.id === presetId) ?? PRESETS[0];
  }

  function goPage(next: number) {
    const clamped = Math.min(Math.max(1, next), meta.pages);
    setPage(clamped);
    setJumpDraft(String(clamped));
  }

  return (
    <div className={`cai-people${busy ? ' is-busy' : ''}${loading ? ' is-loading' : ''}`}>
      <header className="cai-people-head">
        <div>
          <p className="cai-people-head__lede">{t('hint.people')}</p>
          <div className="cai-people-stats">
            <span>
              <strong>{meta.total}</strong> {t('people.stat_total')}
            </span>
            <span className="cai-people-stats__dot" />
            <span>
              <strong>{meta.enabled}</strong> {t('people.stat_enabled')}
            </span>
            {meta.matched !== meta.total ? (
              <>
                <span className="cai-people-stats__dot" />
                <span>
                  <strong>{meta.matched}</strong> {t('people.stat_matched')}
                </span>
              </>
            ) : null}
          </div>
        </div>
        <div className="cai-people-head__tools">
          <div className="cai-view-seg" role="group" aria-label={t('people.view')}>
            {(
              [
                ['all', t('people.view_all')],
                ['on', t('people.view_on')],
                ['off', t('people.view_off')],
              ] as const
            ).map(([id, label]) => (
              <button
                key={id}
                type="button"
                className={`cai-view-seg__btn${view === id ? ' is-active' : ''}`}
                onClick={() => setView(id)}
              >
                {label}
              </button>
            ))}
          </div>
          <label className="cai-people-search-wrap">
            <span className="cai-people-search-wrap__icon" aria-hidden>
              ⌕
            </span>
            <input
              className="cai-people-search"
              type="search"
              value={q}
              placeholder={t('people.search')}
              onChange={(e) => setQ(e.target.value)}
            />
          </label>
        </div>
      </header>

      <div className="cai-toolbar" role="region" aria-label={t('bulk.bar')}>
        <div className="cai-toolbar__row">
          <label className="cai-preset">
            <span>{t('bulk.apply_template')}</span>
            <select value={presetId} onChange={(e) => setPresetId(e.target.value)}>
              {PRESETS.map((preset) => (
                <option key={preset.id} value={preset.id}>
                  {t(preset.labelKey)}
                </option>
              ))}
            </select>
          </label>
          <Button
            variant="primary"
            disabled={busy || selectedCount === 0}
            onClick={() => void runBulk(chosenPreset().patch, 'selected')}
          >
            {t('bulk.apply_selected', { count: selectedCount })}
          </Button>
          <Button
            variant="ghost"
            disabled={busy || meta.matched === 0}
            onClick={() => void runBulk(chosenPreset().patch, 'matching')}
          >
            {t('bulk.apply_matching', { count: meta.matched })}
          </Button>
          <Button
            variant="ghost"
            disabled={busy || meta.total === 0}
            onClick={() => void runBulk(chosenPreset().patch, 'all')}
          >
            {t('bulk.apply_all', { count: meta.total })}
          </Button>
        </div>
        <div className="cai-toolbar__row cai-toolbar__row--meta">
          <span>
            {selectedCount > 0
              ? t('bulk.selected', { count: selectedCount })
              : t('bulk.tip_top')}
          </span>
          {selectedCount > 0 ? (
            <button type="button" className="cai-linkish" onClick={clearSelection}>
              {t('bulk.clear')}
            </button>
          ) : null}
          <HelpTip float label={t('bulk.bar')} help={t('help.bulk.bar')} />
        </div>
      </div>

      {meta.total === 0 && !loading ? (
        <Alert tone="warning">{t('empty.people')}</Alert>
      ) : meta.matched === 0 && !loading ? (
        <Alert tone="warning">{t('people.none_match')}</Alert>
      ) : (
        <div className="cai-people-sheet">
          <div className="cai-people-sheet__scroll">
            <table className="cai-people-table">
              <thead>
                <tr>
                  <th scope="col" className="cai-people-table__check">
                    <input
                      type="checkbox"
                      checked={pageAllSelected}
                      onChange={(e) => selectPage(e.target.checked)}
                      aria-label={t('bulk.select_page')}
                    />
                  </th>
                  <th scope="col">{t('col.person')}</th>
                  {FLAGS.map((key) => (
                    <th key={key} scope="col" className="cai-people-table__flag">
                      <span className="cai-th">
                        {flagTitle(key)}
                        <HelpTip float label={flagTitle(key)} help={t(`help.flag.${key}`)} />
                      </span>
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {people.map((p) => {
                  const n = enabledCount(p);
                  return (
                    <tr key={p.user_id} className={selected[p.user_id] ? 'is-selected' : undefined}>
                      <td>
                        <input
                          type="checkbox"
                          checked={!!selected[p.user_id]}
                          onChange={(e) => toggleSelect(p.user_id, e.target.checked)}
                          aria-label={p.display_name}
                        />
                      </td>
                      <td>
                        <div className="cai-person">
                          <span className={`cai-avatar${n > 0 ? ' is-on' : ''}`} aria-hidden>
                            {initials(p.display_name, p.login)}
                          </span>
                          <span className="cai-person__text">
                            <span className="cai-person__name">{p.display_name}</span>
                            <span className="cai-person__login">{p.login || '—'}</span>
                          </span>
                          {n > 0 ? (
                            <span className="cai-person__badge">{t('people.active_n', { count: n })}</span>
                          ) : null}
                        </div>
                      </td>
                      {FLAGS.map((key) => (
                        <td key={key} className="cai-people-table__flag">
                          <Switch
                            checked={p[key]}
                            label={`${p.display_name}: ${flagTitle(key)}`}
                            disabled={busy}
                            onChange={(next) => void saveOne(p.user_id, key, next)}
                          />
                        </td>
                      ))}
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>

          <footer className="cai-people-foot">
            <span className="cai-people-foot__meta">
              {t('people.range', { from: rangeFrom, to: rangeTo, matched: meta.matched, total: meta.total })}
            </span>
            <div className="cai-people-pager">
              <label className="cai-per-page">
                <span>{t('people.per_page')}</span>
                <select
                  value={perPage}
                  onChange={(e) => setPerPage(Number(e.target.value))}
                >
                  {PAGE_SIZES.map((n) => (
                    <option key={n} value={n}>
                      {n}
                    </option>
                  ))}
                </select>
              </label>
              <Button variant="ghost" disabled={meta.page <= 1} onClick={() => goPage(meta.page - 1)}>
                {t('people.prev')}
              </Button>
              <label className="cai-jump">
                <span className="visually-hidden">{t('people.jump')}</span>
                <input
                  type="number"
                  min={1}
                  max={meta.pages}
                  value={jumpDraft}
                  onChange={(e) => setJumpDraft(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter') goPage(Number(jumpDraft) || 1);
                  }}
                  onBlur={() => goPage(Number(jumpDraft) || 1)}
                />
                <span>/ {meta.pages}</span>
              </label>
              <Button
                variant="ghost"
                disabled={meta.page >= meta.pages}
                onClick={() => goPage(meta.page + 1)}
              >
                {t('people.next')}
              </Button>
            </div>
          </footer>
        </div>
      )}
    </div>
  );
}
