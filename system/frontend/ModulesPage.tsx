import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Badge,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  EmptyState,
  Field,
  Modal,
  Page,
  Panel,
  Spinner,
  Table,
  Tabs,
  Toggle,
  Toolbar,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import { OsManagementPanel } from './OsManagementPanel';
import './updatecenter.css';

export const routePath = '/system/modules';

type SectionId = 'modules' | 'os';

type ModuleRow = {
  id: string;
  name: string;
  description: string;
  package_version: string;
  installed_version: string | null;
  status: string;
  depends: string[];
  pending_migrations: number;
  enabled?: boolean;
  always_on?: boolean;
  core?: boolean;
  can_install: boolean;
  can_upgrade: boolean;
  can_enable: boolean;
  can_disable: boolean;
  can_uninstall: boolean;
  schema: { version: string; name: string; applied: boolean }[];
  channel_version?: string | null;
  channel_previous_version?: string | null;
  channel_update_available?: boolean;
  channel_ready?: boolean;
  channel_changelog?: {
    summary?: string;
    added?: string[];
    fixed?: string[];
    breaking?: string[];
  } | null;
  can_channel_download?: boolean;
  can_channel_apply?: boolean;
  can_channel_rollback?: boolean;
  stored_previous_version?: string | null;
  menu_category?: string;
};

type MenuCategory = { id: string; label: string; order: number };

/** A module published on the channel that this appliance does not have yet. */
type NewModule = {
  id: string;
  name: string;
  description: string;
  version: string;
  min_core_version: string;
  core_version: string;
  depends: string[];
  missing_dependencies: string[];
  changelog?: { summary?: string; added?: string[] } | null;
  can_install: boolean;
  blocked_reason: 'core_too_old' | 'missing_dependencies' | null;
};

type FilterId = 'all' | 'updates' | 'pending' | 'disabled';

type Action = 'install' | 'upgrade' | 'enable' | 'disable' | 'uninstall';

function isChannelWork(row: ModuleRow): boolean {
  return Boolean(row.channel_update_available || row.can_channel_download || row.can_channel_apply);
}

function isLocalUpgrade(row: ModuleRow): boolean {
  return Boolean(row.can_upgrade && !isChannelWork(row));
}

function isUpgradable(row: ModuleRow): boolean {
  return isChannelWork(row) || isLocalUpgrade(row);
}

type ProgressLine = {
  id: string;
  name: string;
  state: 'wait' | 'run' | 'ok' | 'fail';
  log: string[];
};

function shortError(raw: string): string {
  const text = raw.replace(/\s+/g, ' ').trim();
  if (text.includes('rollback/module-tree')) {
    return 'Could not snapshot the previous package';
  }
  if (text.length <= 240) {
    return text;
  }
  return text.slice(0, 237) + '…';
}

function canDisableRow(row: ModuleRow): boolean {
  if (row.always_on || row.core) {
    return false;
  }
  return Boolean(row.can_disable || row.enabled || row.status === 'installed' || row.status === 'enabled');
}

function canUninstallRow(row: ModuleRow): boolean {
  if (row.always_on || row.core) {
    return false;
  }
  return Boolean(row.can_uninstall);
}

function canRollbackRow(row: ModuleRow): boolean {
  return Boolean(row.can_channel_rollback && row.stored_previous_version);
}

function statusTone(status: string): 'ok' | 'warn' | 'muted' {
  if (status === 'enabled' || status === 'installed') {
    return 'ok';
  }
  if (status === 'disabled') {
    return 'warn';
  }
  return 'muted';
}

function statusLabel(status: string, t: (key: string) => string): string {
  if (status === 'enabled' || status === 'installed') {
    return t('status.enabled');
  }
  if (status === 'disabled') {
    return t('status.disabled');
  }
  if (status === 'available' || status === 'not_installed') {
    return t('status.available');
  }
  return status || t('status.unknown');
}

export function ModulesPage() {
  const t = useT('system');
  const tCore = useT('core');
  const toast = useToast();
  const [rows, setRows] = useState<ModuleRow[]>([]);
  const [newModules, setNewModules] = useState<NewModule[]>([]);
  const [installRow, setInstallRow] = useState<NewModule | null>(null);
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<FilterId>('all');
  const [busyId, setBusyId] = useState<string | null>(null);
  const [uninstallId, setUninstallId] = useState<string | null>(null);
  const [section, setSection] = useState<SectionId>('modules');
  const [loading, finishLoading] = usePageLoading();
  const [checking, setChecking] = useState(false);
  const [autoRollback, setAutoRollback] = useState(true);
  const [changelogRow, setChangelogRow] = useState<ModuleRow | null>(null);
  const [applyRow, setApplyRow] = useState<ModuleRow | null>(null);
  const [applyAllOpen, setApplyAllOpen] = useState(false);
  const [progress, setProgress] = useState<{
    action: 'download' | 'apply';
    done: boolean;
    lines: ProgressLine[];
  } | null>(null);
  const progressLogRef = useRef<HTMLDivElement | null>(null);

  const load = useCallback(async () => {
    try {
      const res = await api('GET', '/api/v1/system/modules');
      if (res.ok && Array.isArray(res.data.modules)) {
        setRows(res.data.modules as ModuleRow[]);
      }
      if (res.ok && Array.isArray(res.data.new_modules)) {
        setNewModules(res.data.new_modules as NewModule[]);
      }
      if (res.ok && Array.isArray(res.data.categories)) {
        setCategories(res.data.categories as MenuCategory[]);
      }
    } finally {
      finishLoading();
    }
  }, [finishLoading]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const log = progressLogRef.current;
    if (!log) {
      return;
    }
    log.scrollTop = log.scrollHeight;
  }, [progress]);

  const summary = useMemo(() => {
    let enabled = 0;
    let updates = 0;
    let pending = 0;
    let notEnabled = 0;
    for (const row of rows) {
      if (row.status === 'enabled' || row.status === 'installed') {
        enabled += 1;
      } else {
        notEnabled += 1;
      }
      if (isUpgradable(row)) {
        updates += 1;
      }
      if (row.pending_migrations > 0) {
        pending += 1;
      }
    }
    return { enabled, updates, pending, available: notEnabled };
  }, [rows]);

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return rows.filter((row) => {
      if (filter === 'updates' && !isUpgradable(row)) {
        return false;
      }
      if (filter === 'pending' && row.pending_migrations <= 0) {
        return false;
      }
      if (filter === 'disabled' && row.status === 'enabled') {
        return false;
      }
      if (q === '') {
        return true;
      }
      return (
        row.id.toLowerCase().includes(q) ||
        row.name.toLowerCase().includes(q) ||
        row.description.toLowerCase().includes(q)
      );
    });
  }, [rows, query, filter]);

  const grouped = useMemo(() => {
    const byCat = new Map<string, ModuleRow[]>();
    for (const row of filtered) {
      const id = row.menu_category && row.menu_category !== '' ? row.menu_category : 'other';
      const list = byCat.get(id) ?? [];
      list.push(row);
      byCat.set(id, list);
    }
    const known = [...categories].sort((a, b) => a.order - b.order);
    if (!known.some((cat) => cat.id === 'other')) {
      known.push({ id: 'other', label: t('label.other'), order: 999 });
    }
    for (const id of byCat.keys()) {
      if (!known.some((cat) => cat.id === id)) {
        known.push({ id, label: id, order: 800 });
      }
    }
    return known
      .map((cat) => ({
        ...cat,
        rows: byCat.get(cat.id) ?? [],
      }))
      .filter((cat) => cat.rows.length > 0);
  }, [filtered, categories, t]);

  async function act(id: string, action: Action): Promise<void> {
    setBusyId(id);
    const res = await api('POST', '/api/v1/system/modules/' + id + '/' + action, {});
    setBusyId(null);
    if (res.ok) {
      toast.success(t(`toast.${action}_ok`, { id }));
    } else {
      toast.error(String(res.data.message ?? res.data.error ?? t('toast.action_failed', { action, id })));
    }
    await load();
  }

  async function checkChannel(): Promise<void> {
    setChecking(true);
    try {
      const res = await api('POST', '/api/v1/system/modules/channel/check', {});
      if (res.ok) {
        toast.success(t('toast.channel_checked', { count: String(res.data.updates ?? 0) }));
        setFilter('updates');
        if (Array.isArray(res.data.categories)) {
          setCategories(res.data.categories as MenuCategory[]);
        }
        if (Array.isArray(res.data.new_modules)) {
          setNewModules(res.data.new_modules as NewModule[]);
        }
        if (Array.isArray(res.data.modules)) {
          setRows(res.data.modules as ModuleRow[]);
          return;
        }
      } else {
        toast.error(String(res.data.message ?? res.data.error ?? t('toast.channel_failed')));
      }
      await load();
    } finally {
      setChecking(false);
    }
  }

  async function installNew(mod: NewModule): Promise<void> {
    setInstallRow(null);
    setBusyId(mod.id);
    const res = await api('POST', '/api/v1/system/modules/' + mod.id + '/channel/install', {});
    setBusyId(null);
    if (!res.ok) {
      toast.error(shortError(formatApiError(res.data, t('toast.action_failed', { action: 'install', id: mod.id }))));
      await load();
      return;
    }
    toast.success(t('toast.new_installed', { name: mod.name }), t('toast.new_installed_body'), { sticky: true });
    // PHP and event ingest restart right after this response; reload so the new menu and screens load.
    window.setTimeout(() => window.location.reload(), 6000);
  }

  async function channelAct(id: string, action: 'download' | 'apply' | 'rollback'): Promise<void> {
    setBusyId(id);
    const path = '/api/v1/system/modules/' + id + '/channel/' + action;
    const res = await api('POST', path, action === 'apply' ? { auto_rollback: autoRollback } : {});
    setBusyId(null);
    if (res.ok) {
      toast.success(t(`toast.channel_${action}_ok`, { id }));
    } else {
      toast.error(shortError(formatApiError(res.data, t('toast.action_failed', { action, id }))));
    }
    await load();
  }

  async function channelBulk(action: 'download' | 'apply'): Promise<void> {
    const targets = rows.filter((row) => (action === 'download' ? row.can_channel_download : row.can_channel_apply));
    if (targets.length === 0) {
      return;
    }
    setBusyId('*');
    setProgress({
      action,
      done: false,
      lines: targets.map((row) => ({ id: row.id, name: row.name, state: 'wait', log: [t('status.progress_wait')] })),
    });
    try {
      for (const row of targets) {
        const version = row.channel_version ?? row.package_version;
        setProgress((prev) =>
          prev
            ? {
                ...prev,
                lines: prev.lines.map((line) =>
                  line.id === row.id
                    ? {
                        ...line,
                        state: 'run',
                        log: [
                          ...line.log,
                          t(action === 'apply' ? 'progress.applying' : 'progress.downloading', { version }),
                        ],
                      }
                    : line,
                ),
              }
            : prev,
        );
        const path = '/api/v1/system/modules/' + row.id + '/channel/' + action;
        const res = await api('POST', path, action === 'apply' ? { auto_rollback: autoRollback } : {});
        const from = String(res.data.from ?? row.installed_version ?? row.package_version);
        const to = String(res.data.to ?? res.data.version ?? version);
        const note = res.ok
          ? t(action === 'apply' ? 'progress.applied' : 'progress.downloaded', { from, to, version: to })
          : shortError(formatApiError(res.data, t('toast.action_failed', { action, id: row.id })));
        setProgress((prev) =>
          prev
            ? {
                ...prev,
                lines: prev.lines.map((line) =>
                  line.id === row.id
                    ? { ...line, state: res.ok ? 'ok' : 'fail', log: [...line.log, note] }
                    : line,
                ),
              }
            : prev,
        );
      }
    } finally {
      setProgress((prev) => (prev ? { ...prev, done: true } : prev));
      setBusyId(null);
      await load();
    }
  }

  const downloadable = rows.filter((row) => row.can_channel_download).length;
  const applicable = rows.filter((row) => row.can_channel_apply).length;
  const bulkBusy = busyId === '*';

  const sectionTabs = [
    { id: 'modules', label: t('tab.modules'), badge: newModules.length || undefined },
    { id: 'os', label: t('tab.os') },
  ];
  const filterTabs = [
    { id: 'all', label: t('filter.all'), badge: rows.length },
    { id: 'updates', label: t('filter.updates'), badge: summary.updates || undefined },
    { id: 'pending', label: t('filter.pending'), badge: summary.pending || undefined },
    { id: 'disabled', label: t('filter.disabled'), badge: summary.available || undefined },
  ];

  function categoryLabel(cat: MenuCategory): string {
    const key = 'nav.category.' + cat.id;
    const translated = tCore(key);
    return translated !== key ? translated : cat.label || t('label.other');
  }

  function rowActions(row: ModuleRow) {
    const busy = busyId === row.id || bulkBusy;
    return (
      <div className="updatecenter-actions">
        {filter === 'updates' ? (
          <>
            {row.channel_changelog && (row.channel_update_available || row.channel_ready) ? (
              <Button variant="secondary" disabled={busy} onClick={() => setChangelogRow(row)}>
                {t('action.changelog')}
              </Button>
            ) : null}
            {row.can_channel_download && !row.channel_ready ? (
              <Button variant="secondary" busy={busy} onClick={() => void channelAct(row.id, 'download')}>
                {t('action.download')}
              </Button>
            ) : null}
            {row.can_channel_apply ? (
              <Button variant="primary" disabled={busy} onClick={() => setApplyRow(row)}>
                {t('action.apply_channel')}
              </Button>
            ) : null}
            {isLocalUpgrade(row) ? (
              <Button variant="primary" busy={busy} onClick={() => void act(row.id, 'upgrade')}>
                {t('action.upgrade')}
              </Button>
            ) : null}
          </>
        ) : row.can_install ? (
          <Button variant="primary" busy={busy} onClick={() => void act(row.id, 'install')}>
            {t('action.install')}
          </Button>
        ) : null}
        {row.can_enable ? (
          <Button variant="secondary" disabled={busy} onClick={() => void act(row.id, 'enable')}>
            {t('action.enable')}
          </Button>
        ) : null}
        {canDisableRow(row) ? (
          <Button variant="secondary" disabled={busy} onClick={() => void act(row.id, 'disable')}>
            {t('action.disable')}
          </Button>
        ) : null}
        {canRollbackRow(row) ? (
          <Button variant="secondary" busy={busy} onClick={() => void channelAct(row.id, 'rollback')}>
            {t('action.rollback')}
          </Button>
        ) : null}
        {canUninstallRow(row) ? (
          <Button variant="danger" disabled={busy} onClick={() => setUninstallId(row.id)}>
            {t('action.uninstall')}
          </Button>
        ) : null}
      </div>
    );
  }

  const tableColumns = [
    { key: 'module', header: t('label.module') },
    { key: 'description', header: t('label.description') },
    { key: 'version', header: t('label.version') },
    { key: 'status', header: t('label.status') },
    { key: 'actions', header: t('label.actions'), className: 'updatecenter-actions-cell' },
  ];

  return (
    <Page
      className="updatecenter-shell"
      title={t('page.title')}
      lede={section === 'modules' && filter === 'updates' ? t('page.lede_upgradable') : t('page.lede')}
      loading={loading}
      actions={
        section === 'modules' ? (
          <>
            {filter === 'updates' && downloadable > 0 ? (
              <Button
                variant="secondary"
                busy={bulkBusy}
                disabled={busyId !== null && !bulkBusy}
                onClick={() => void channelBulk('download')}
              >
                {t('action.download_all')}
              </Button>
            ) : null}
            {filter === 'updates' && applicable > 0 ? (
              <Button
                variant="primary"
                busy={bulkBusy}
                disabled={busyId !== null && !bulkBusy}
                onClick={() => setApplyAllOpen(true)}
              >
                {t('action.apply_all')}
              </Button>
            ) : null}
            {filter === 'updates' ? (
              <Button variant="secondary" viewOk disabled={busyId !== null || checking} onClick={() => setFilter('all')}>
                {t('action.back_to_list')}
              </Button>
            ) : null}
            <Button
              variant="secondary"
              onClick={() => void checkChannel()}
              busy={checking}
              disabled={busyId !== null}
            >
              {t('action.check_channel')}
            </Button>
            {filter !== 'updates' ? (
              <Button variant="secondary" onClick={() => void load()} disabled={busyId !== null || checking}>
                {t('action.refresh')}
              </Button>
            ) : null}
          </>
        ) : null
      }
    >
      <Tabs tabs={sectionTabs} current={section} onChange={(id) => setSection(id as SectionId)} />

      {section === 'os' ? <OsManagementPanel /> : null}

      {section === 'modules' ? (
      <>
      {newModules.length > 0 ? (
        <Panel title={t('page.new_modules')}>
          <p className="updatecenter-row-desc">{t('help.new_modules')}</p>
          <div className="updatecenter-new">
            {newModules.map((mod) => (
              <article key={mod.id} className="updatecenter-new-card">
                <header className="updatecenter-new-head">
                  <strong>{mod.name}</strong>
                  <Badge tone="ok">{t('label.new')}</Badge>
                </header>
                <span className="updatecenter-new-meta">
                  {mod.id} · {t('label.version')} {mod.version}
                </span>
                {mod.description ? <p className="updatecenter-row-desc">{mod.description}</p> : null}
                {mod.changelog?.summary ? <p className="updatecenter-new-meta">{mod.changelog.summary}</p> : null}
                {mod.depends.length ? (
                  <span className="updatecenter-new-meta">{t('label.needs', { list: mod.depends.join(', ') })}</span>
                ) : null}
                {mod.blocked_reason === 'core_too_old' ? (
                  <p className="updatecenter-new-blocked">{t('help.new_core_too_old', { need: mod.min_core_version, have: mod.core_version })}</p>
                ) : mod.blocked_reason === 'missing_dependencies' ? (
                  <p className="updatecenter-new-blocked">{t('help.new_missing_deps', { list: mod.missing_dependencies.join(', ') })}</p>
                ) : null}
                <div className="updatecenter-new-actions">
                  <Button
                    variant="primary"
                    busy={busyId === mod.id}
                    disabled={!mod.can_install || (busyId !== null && busyId !== mod.id)}
                    onClick={() => setInstallRow(mod)}
                  >
                    {t('action.install_new')}
                  </Button>
                </div>
              </article>
            ))}
          </div>
        </Panel>
      ) : null}
      <Panel
        title={
          filter === 'updates'
            ? t('page.upgradable')
            : filter === 'pending'
              ? t('filter.pending')
              : filter === 'disabled'
                ? t('filter.disabled')
                : t('page.inventory')
        }
      >
        {filter === 'updates' ? (
          applicable > 0 ? (
            <div className="updatecenter-autorollback">
              <Field name="auto_rollback" label={t('action.auto_rollback')} help={t('help.auto_rollback')}>
                <Toggle
                  checked={autoRollback}
                  onChange={setAutoRollback}
                  disabled={busyId !== null || checking}
                  onLabel={t('action.enable')}
                  offLabel={t('action.disable')}
                />
              </Field>
            </div>
          ) : null
        ) : (
          <Tabs
            tabs={filterTabs}
            current={filter}
            onChange={(id) => setFilter(id as FilterId)}
            size="sm"
          />
        )}
        <div className="updatecenter-toolbar">
          <Toolbar
            value={query}
            onChange={setQuery}
            label={t('label.module')}
            placeholder="Search by name or id…"
            count={`${filtered.length} / ${rows.length}`}
          />
        </div>

        {filtered.length === 0 ? (
          <EmptyState title={filter === 'updates' ? t('help.no_upgradable') : t('help.no_modules')} />
        ) : (
          <div className="updatecenter-cats">
            {grouped.map((group) => (
              <section key={group.id} className="updatecenter-cat">
                <h2 className="updatecenter-cat-title">{categoryLabel(group)}</h2>
                <Table
                  className="ax-table-compact"
                  columns={tableColumns}
                  rows={group.rows.map((row) => ({
                    key: row.id,
                    module: (
                      <>
                        <CellTitle>{row.name}</CellTitle>
                        <CellSub>{row.id}</CellSub>
                      </>
                    ),
                    description: row.description || '—',
                    version: (
                      <>
                        <CellTitle>{row.package_version}</CellTitle>
                        <CellSub>
                          {row.installed_version
                            ? t('help.installed_version', { version: row.installed_version })
                            : t('status.available')}
                          {row.channel_version
                            ? ` · ${t('help.channel_version', { version: row.channel_version })}`
                            : ''}
                        </CellSub>
                      </>
                    ),
                    status: (
                      <div className="updatecenter-status">
                        <Badge tone={statusTone(row.status)}>{statusLabel(row.status, t)}</Badge>
                        {filter !== 'updates' && isUpgradable(row) ? (
                          <Badge tone="warn">{t('filter.updates')}</Badge>
                        ) : null}
                        {row.channel_ready ? <Badge tone="ok">{t('status.ready')}</Badge> : null}
                        {row.pending_migrations > 0 ? (
                          <Badge tone="warn">{`${row.pending_migrations} SQL`}</Badge>
                        ) : null}
                      </div>
                    ),
                    actions: rowActions(row),
                  }))}
                />
              </section>
            ))}
          </div>
        )}
      </Panel>

      {installRow ? (
        <Confirm
          title={t('confirm.install_new.title', { name: installRow.name })}
          body={t('confirm.install_new.body', { name: installRow.name, version: installRow.version })}
          confirmLabel={t('action.install_new')}
          onCancel={() => setInstallRow(null)}
          onConfirm={() => void installNew(installRow)}
        />
      ) : null}

      {changelogRow ? (
        <Modal
          title={t('page.changelog', { id: changelogRow.id })}
          size="md"
          onClose={() => setChangelogRow(null)}
        >
          <p className="updatecenter-row-desc">{changelogRow.channel_changelog?.summary || t('help.no_changelog')}</p>
          {(changelogRow.channel_changelog?.added ?? []).length > 0 ? (
            <p>{t('label.added')}: {(changelogRow.channel_changelog?.added ?? []).join(', ')}</p>
          ) : null}
          {(changelogRow.channel_changelog?.fixed ?? []).length > 0 ? (
            <p>{t('label.fixed')}: {(changelogRow.channel_changelog?.fixed ?? []).join(', ')}</p>
          ) : null}
          {(changelogRow.channel_changelog?.breaking ?? []).length > 0 ? (
            <p>{t('label.breaking')}: {(changelogRow.channel_changelog?.breaking ?? []).join(', ')}</p>
          ) : null}
        </Modal>
      ) : null}

      {applyAllOpen ? (
        <Confirm
          title={t('page.apply_all_title')}
          body={t('help.apply_all_body', { count: String(applicable) })}
          confirmLabel={t('action.apply_all')}
          onCancel={() => setApplyAllOpen(false)}
          onConfirm={() => {
            setApplyAllOpen(false);
            void channelBulk('apply');
          }}
        />
      ) : null}

      {progress ? (
        <Modal
          title={progress.action === 'apply' ? t('page.progress_apply') : t('page.progress_download')}
          size="md"
          onClose={() => {
            if (progress.done) {
              setProgress(null);
            }
          }}
          footer={
            <Button variant="secondary" disabled={!progress.done} onClick={() => setProgress(null)}>
              {t('action.done')}
            </Button>
          }
        >
          <p className="updatecenter-row-desc">
            {progress.done
              ? t('help.progress_done', {
                  ok: String(progress.lines.filter((line) => line.state === 'ok').length),
                  fail: String(progress.lines.filter((line) => line.state === 'fail').length),
                })
              : t('help.progress_run')}
          </p>
          <div className="updatecenter-progress" ref={progressLogRef} role="log" aria-live="polite">
            {progress.lines.map((line) => (
              <div key={line.id} className="updatecenter-progress-row" data-state={line.state}>
                <div className="updatecenter-progress-copy">
                  <strong>{line.name}</strong>
                  <span className="updatecenter-row-id">{line.id}</span>
                  <ol className="updatecenter-progress-log">
                    {line.log.map((entry, index) => (
                      <li key={index}>{entry}</li>
                    ))}
                  </ol>
                </div>
                <div className="updatecenter-progress-state">
                  {line.state === 'run' ? <Spinner /> : null}
                  {line.state === 'wait' ? <Badge tone="muted">{t('status.progress_wait')}</Badge> : null}
                  {line.state === 'run' ? <Badge tone="muted">{t('status.progress_run')}</Badge> : null}
                  {line.state === 'ok' ? <Badge tone="ok">{t('status.progress_ok')}</Badge> : null}
                  {line.state === 'fail' ? <Badge tone="warn">{t('status.progress_fail')}</Badge> : null}
                </div>
              </div>
            ))}
          </div>
        </Modal>
      ) : null}

      {applyRow ? (
        <Confirm
          title={t('page.apply_title')}
          body={t('help.apply_body', {
            id: applyRow.id,
            version: applyRow.channel_version ?? '',
            from: applyRow.installed_version ?? applyRow.package_version,
          })}
          confirmLabel={t('action.apply_channel')}
          onCancel={() => setApplyRow(null)}
          onConfirm={() => {
            const id = applyRow.id;
            setApplyRow(null);
            void channelAct(id, 'apply');
          }}
        />
      ) : null}

      {uninstallId ? (
        <Confirm
          title={t('page.title_2')}
          body={t('help.uninstall_body', { id: uninstallId })}
          confirmLabel={t('action.uninstall')}
          danger
          onCancel={() => setUninstallId(null)}
          onConfirm={() => {
            const id = uninstallId;
            setUninstallId(null);
            void act(id, 'uninstall');
          }}
        />
      ) : null}
      </>
      ) : null}
    </Page>
  );
}
