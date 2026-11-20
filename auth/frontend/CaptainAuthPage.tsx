import { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  EmptyState,
  Field,
  Fields,
  Page,
  Panel,
  Table,
  Tabs,
  Toggle,
  Toolbar,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import './captain-auth.css';

export const routePath = '/captain-auth';

type Mode = 'off' | 'optional' | 'required';
type FilterId = 'all' | 'on' | 'missing';

type TenantOpt = { id: string; slug: string; name: string };

type RosterUser = {
  user_id: string;
  display_name: string;
  username: string;
  email: string | null;
  roles: string[];
  extension: { number: string | null; name: string | null } | null;
  mfa_enabled: boolean;
  last_mfa_login_at: string | null;
  tenant_id?: string;
  tenant_slug?: string;
  tenant_name?: string;
};

type Kpis = { users: number; mfa_on: number; missing: number };

function rowKey(row: RosterUser): string {
  return `${row.tenant_id ?? ''}:${row.user_id}`;
}

export function CaptainAuthPage() {
  const t = useT('auth');
  const toast = useToast();
  const [mode, setMode] = useState<Mode>('off');
  const [policyTenantId, setPolicyTenantId] = useState('');
  const [tenants, setTenants] = useState<TenantOpt[]>([]);
  const [kpis, setKpis] = useState<Kpis>({ users: 0, mfa_on: 0, missing: 0 });
  const [users, setUsers] = useState<RosterUser[]>([]);
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<FilterId>('all');
  const [saving, setSaving] = useState(false);
  const [resetTarget, setResetTarget] = useState<RosterUser | null>(null);
  const [selected, setSelected] = useState<Record<string, boolean>>({});
  const [bulkReset, setBulkReset] = useState(false);
  const [busyIds, setBusyIds] = useState<Record<string, boolean>>({});
  const [loadError, setLoadError] = useState<string | null>(null);
  const [loading, finishLoading] = usePageLoading();

  const load = useCallback(async () => {
    setLoadError(null);
    try {
      const [tenant, roster] = await Promise.all([
        api('GET', '/api/v1/auth/mfa/tenant'),
        api('GET', '/api/v1/auth/mfa/users'),
      ]);
      if (!tenant.ok && !roster.ok) {
        setLoadError(typeof tenant.data.message === 'string' ? tenant.data.message : t('mfa.admin.load_failed'));
        return;
      }
      if (tenant.ok) {
        setMode((tenant.data.mode as Mode) || 'off');
        if (typeof tenant.data.tenant_id === 'string') {
          setPolicyTenantId(tenant.data.tenant_id);
        }
        if (Array.isArray(tenant.data.tenants)) {
          setTenants(tenant.data.tenants as TenantOpt[]);
        }
        if (tenant.data.kpis && typeof tenant.data.kpis === 'object') {
          setKpis(tenant.data.kpis as Kpis);
        }
      }
      if (roster.ok) {
        if (Array.isArray(roster.data.users)) {
          setUsers(roster.data.users as RosterUser[]);
        } else {
          setUsers([]);
        }
        if (roster.data.kpis && typeof roster.data.kpis === 'object') {
          setKpis(roster.data.kpis as Kpis);
        }
      } else {
        setLoadError(typeof roster.data.message === 'string' ? roster.data.message : t('mfa.admin.load_failed'));
      }
    } finally {
      finishLoading();
    }
  }, [finishLoading, t]);

  useEffect(() => {
    void load();
  }, [load]);

  const loadPolicyForTenant = useCallback(
    async (tenantId: string) => {
      if (tenantId === '') {
        return;
      }
      const res = await api('GET', `/api/v1/auth/mfa/tenant?tenant_id=${encodeURIComponent(tenantId)}`);
      if (!res.ok) {
        toast.error(t('mfa.admin.load_failed'));
        return;
      }
      setPolicyTenantId(typeof res.data.tenant_id === 'string' ? res.data.tenant_id : tenantId);
      setMode((res.data.mode as Mode) || 'off');
    },
    [t, toast],
  );

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    return users.filter((row) => {
      if (filter === 'on' && !row.mfa_enabled) {
        return false;
      }
      if (filter === 'missing' && row.mfa_enabled) {
        return false;
      }
      if (q === '') {
        return true;
      }
      const hay = [
        row.display_name,
        row.username,
        row.email ?? '',
        row.extension?.number ?? '',
        row.extension?.name ?? '',
        row.tenant_slug ?? '',
        row.tenant_name ?? '',
        ...(row.roles ?? []),
      ]
        .join(' ')
        .toLowerCase();
      return hay.includes(q);
    });
  }, [users, query, filter]);

  const selectedRows = useMemo(
    () => filtered.filter((row) => selected[rowKey(row)] === true),
    [filtered, selected],
  );
  const selectedOn = selectedRows.filter((row) => row.mfa_enabled);
  const allVisibleSelected = filtered.length > 0 && filtered.every((row) => selected[rowKey(row)] === true);

  function toggleAll(checked: boolean): void {
    setSelected((prev) => {
      const next = { ...prev };
      for (const row of filtered) {
        const key = rowKey(row);
        if (checked) {
          next[key] = true;
        } else {
          delete next[key];
        }
      }
      return next;
    });
  }

  async function savePolicy(): Promise<void> {
    if (policyTenantId === '') {
      toast.error(t('mfa.admin.tenant_required'));
      return;
    }
    setSaving(true);
    try {
      const res = await api('PUT', '/api/v1/auth/mfa/tenant', {
        tenant_id: policyTenantId,
        mode,
        surfaces: 'portal',
      });
      if (!res.ok) {
        toast.error(t('mfa.admin.save_failed'));
        return;
      }
      toast.success(t('mfa.admin.saved'));
      await load();
    } finally {
      setSaving(false);
    }
  }

  async function doReset(userId: string): Promise<void> {
    setBusyIds((prev) => ({ ...prev, [userId]: true }));
    try {
      const res = await api('POST', `/api/v1/auth/mfa/users/${userId}/reset`, {});
      if (!res.ok) {
        toast.error(t('mfa.admin.reset_failed'));
        return;
      }
      toast.success(t('mfa.admin.reset_ok'));
      await load();
    } finally {
      setBusyIds((prev) => {
        const next = { ...prev };
        delete next[userId];
        return next;
      });
      setResetTarget(null);
    }
  }

  async function doBulkReset(): Promise<void> {
    setBulkReset(false);
    const targets = selectedOn;
    if (targets.length === 0) {
      return;
    }
    let ok = 0;
    for (const row of targets) {
      const res = await api('POST', `/api/v1/auth/mfa/users/${row.user_id}/reset`, {});
      if (res.ok) {
        ok += 1;
      }
    }
    if (ok === targets.length) {
      toast.success(t('mfa.admin.bulk_reset_ok', { n: ok }));
    } else {
      toast.error(t('mfa.admin.bulk_reset_partial', { ok, total: targets.length }));
    }
    setSelected({});
    await load();
  }

  function onMfaToggle(row: RosterUser, next: boolean): void {
    if (next || next === row.mfa_enabled) {
      return;
    }
    setResetTarget(row);
  }

  function dash(value: string | null | undefined): string {
    return value && value.trim() !== '' ? value : '—';
  }

  return (
    <Page title={t('mfa.admin.title')} loading={loading}>
      <p className="captain-auth-page-lead">{t('mfa.admin.lead')}</p>
      {loadError ? <Alert tone="danger">{loadError}</Alert> : null}

      <div className="captain-auth-kpis" aria-label={t('mfa.admin.summary')}>
        <div className="captain-auth-kpi">
          <span className="captain-auth-kpi-label">{t('mfa.admin.kpi_users')}</span>
          <span className="captain-auth-kpi-value">{kpis.users}</span>
        </div>
        <div className="captain-auth-kpi" data-tone="ok">
          <span className="captain-auth-kpi-label">{t('mfa.admin.kpi_on')}</span>
          <span className="captain-auth-kpi-value">{kpis.mfa_on}</span>
        </div>
        <div className="captain-auth-kpi" data-tone={kpis.missing > 0 ? 'warn' : undefined}>
          <span className="captain-auth-kpi-label">{t('mfa.admin.kpi_missing')}</span>
          <span className="captain-auth-kpi-value">{kpis.missing}</span>
        </div>
      </div>

      <Panel title={t('mfa.admin.policy')}>
        <Fields>
          {tenants.length > 0 ? (
            <Field name="tenant" label={t('mfa.admin.tenant')} help={t('mfa.admin.tenant_help')}>
              <select
                value={policyTenantId}
                onChange={(e) => {
                  const next = e.target.value;
                  setPolicyTenantId(next);
                  void loadPolicyForTenant(next);
                }}
              >
                {tenants.map((row) => (
                  <option key={row.id} value={row.id}>
                    {row.name} ({row.slug})
                  </option>
                ))}
              </select>
            </Field>
          ) : null}
          <Field name="mode" label={t('mfa.admin.mode')} help={t('mfa.admin.mode_help')}>
            <select value={mode} onChange={(e) => setMode(e.target.value as Mode)}>
              <option value="off">{t('mfa.admin.mode_off')}</option>
              <option value="optional">{t('mfa.admin.mode_optional')}</option>
              <option value="required">{t('mfa.admin.mode_required')}</option>
            </select>
          </Field>
        </Fields>
        <div className="captain-auth-actions">
          <Button variant="primary" disabled={saving || policyTenantId === ''} onClick={() => void savePolicy()}>
            {saving ? t('mfa.working') : t('mfa.admin.save')}
          </Button>
        </div>
      </Panel>

      <Panel title={t('mfa.admin.roster')}>
        <p className="captain-auth-muted">{t('mfa.admin.roster_help')}</p>
        <div className="captain-auth-tabs">
          <Tabs
            current={filter}
            onChange={(id) => {
              setFilter(id as FilterId);
              setSelected({});
            }}
            size="sm"
            fullWidth={false}
            tabs={[
              { id: 'all', label: t('mfa.admin.filter_all'), badge: kpis.users || undefined },
              { id: 'on', label: t('mfa.admin.filter_on'), badge: kpis.mfa_on || undefined },
              { id: 'missing', label: t('mfa.admin.filter_missing'), badge: kpis.missing || undefined },
            ]}
          />
        </div>
        <Toolbar
          value={query}
          onChange={setQuery}
          label={t('mfa.admin.search')}
          placeholder={t('mfa.admin.search_ph')}
          count={`${filtered.length} / ${users.length}`}
        />

        {selectedRows.length > 0 ? (
          <div className="captain-auth-bulk">
            <span>{t('mfa.admin.selected', { n: selectedRows.length })}</span>
            {selectedOn.length > 0 ? (
              <Button variant="danger" onClick={() => setBulkReset(true)}>
                {t('mfa.admin.bulk_disable', { n: selectedOn.length })}
              </Button>
            ) : null}
          </div>
        ) : null}

        {filtered.length === 0 ? (
          <EmptyState title={t('mfa.admin.empty')}>{t('mfa.admin.empty_help')}</EmptyState>
        ) : (
          <Table className="ax-table-compact captain-auth-table">
            <thead>
              <tr>
                <th className="ax-col-check">
                  <input
                    type="checkbox"
                    checked={allVisibleSelected}
                    onChange={(e) => toggleAll(e.target.checked)}
                    aria-label={t('mfa.admin.select_all')}
                  />
                </th>
                <th>{t('mfa.admin.col_user')}</th>
                <th>{t('mfa.admin.col_username')}</th>
                <th>{t('mfa.admin.col_email')}</th>
                <th>{t('mfa.admin.col_ext')}</th>
                <th>{t('mfa.admin.col_tenant')}</th>
                <th>{t('mfa.admin.col_roles')}</th>
                <th>{t('mfa.admin.col_mfa')}</th>
                <th>{t('mfa.admin.col_last')}</th>
              </tr>
            </thead>
            <tbody>
              {filtered.map((row) => {
                const key = rowKey(row);
                const busy = busyIds[row.user_id] === true;
                return (
                  <tr key={key}>
                    <td className="ax-col-check">
                      <input
                        type="checkbox"
                        checked={selected[key] === true}
                        onChange={(e) =>
                          setSelected((prev) => {
                            const next = { ...prev };
                            if (e.target.checked) {
                              next[key] = true;
                            } else {
                              delete next[key];
                            }
                            return next;
                          })
                        }
                        aria-label={t('mfa.admin.select_user', { name: row.display_name || row.username })}
                      />
                    </td>
                    <td>
                      <CellTitle>{row.display_name || row.username}</CellTitle>
                      {row.mfa_enabled ? (
                        <Badge tone="ok">{t('mfa.admin.status_on')}</Badge>
                      ) : (
                        <Badge tone="muted">{t('mfa.admin.status_off')}</Badge>
                      )}
                    </td>
                    <td>{row.username}</td>
                    <td>{dash(row.email)}</td>
                    <td>
                      {row.extension?.number ? (
                        <>
                          <CellTitle>{row.extension.number}</CellTitle>
                          {row.extension.name ? <CellSub>{row.extension.name}</CellSub> : null}
                        </>
                      ) : (
                        '—'
                      )}
                    </td>
                    <td>{dash(row.tenant_name || row.tenant_slug)}</td>
                    <td>{row.roles?.length ? row.roles.join(', ') : '—'}</td>
                    <td className="captain-auth-mfa-cell">
                      <Toggle
                        checked={row.mfa_enabled}
                        disabled={busy || !row.mfa_enabled}
                        onLabel={t('mfa.admin.enable')}
                        offLabel={t('mfa.admin.disable')}
                        onChange={(next) => onMfaToggle(row, next)}
                      />
                    </td>
                    <td>{dash(row.last_mfa_login_at)}</td>
                  </tr>
                );
              })}
            </tbody>
          </Table>
        )}
      </Panel>

      {resetTarget !== null ? (
        <Confirm
          title={t('mfa.admin.reset_title')}
          body={t('mfa.admin.reset_body')}
          confirmLabel={t('mfa.admin.disable')}
          danger
          onCancel={() => setResetTarget(null)}
          onConfirm={() => {
            void doReset(resetTarget.user_id);
          }}
        />
      ) : null}

      {bulkReset ? (
        <Confirm
          title={t('mfa.admin.bulk_reset_title')}
          body={t('mfa.admin.bulk_reset_body', { n: selectedOn.length })}
          confirmLabel={t('mfa.admin.bulk_disable', { n: selectedOn.length })}
          danger
          onCancel={() => setBulkReset(false)}
          onConfirm={() => {
            void doBulkReset();
          }}
        />
      ) : null}
    </Page>
  );
}
