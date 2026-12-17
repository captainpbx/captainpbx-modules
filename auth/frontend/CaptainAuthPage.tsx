import { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  DataTable,
  EmptyState,
  Field,
  Fields,
  FilterBar,
  FilterSelect,
  Metric,
  Page,
  Panel,
  SearchBox,
  Toggle,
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
    <Page title={t('mfa.admin.title')} lede={t('mfa.admin.lead')} loading={loading}>
      {loadError ? <Alert tone="danger">{loadError}</Alert> : null}

      <div className="ax-metrics" role="group" aria-label={t('mfa.admin.summary')}>
        <Metric label={t('mfa.admin.kpi_users')} value={kpis.users} />
        <Metric label={t('mfa.admin.kpi_on')} value={kpis.mfa_on ?? 0} />
        <Metric label={t('mfa.admin.kpi_missing')} value={kpis.missing} tone={kpis.missing > 0 ? 'warning' : 'neutral'} />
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
                    {row.slug ? `${row.name} (${row.slug})` : row.name}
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

      <FilterBar
        search={
          <SearchBox live label={t('mfa.admin.search')} placeholder={t('mfa.admin.search_ph')} value={query} onSearch={setQuery} />
        }
        count={`${filtered.length} / ${users.length}`}
        action={
          selectedOn.length > 0 ? (
            <Button variant="danger" onClick={() => setBulkReset(true)}>
              {t('mfa.admin.bulk_disable', { n: selectedOn.length })}
            </Button>
          ) : null
        }
      >
        <FilterSelect
          label={t('mfa.admin.col_mfa')}
          value={filter}
          base="all"
          onChange={(id) => {
            setFilter(id as FilterId);
            setSelected({});
          }}
          options={[
            { value: 'all', label: t('mfa.admin.filter_all') },
            { value: 'on', label: t('mfa.admin.filter_on') },
            { value: 'missing', label: t('mfa.admin.filter_missing') },
          ]}
        />
      </FilterBar>
      <DataTable
        label={t('mfa.admin.roster')}
        rows={filtered}
        rowKey={rowKey}
        empty={<EmptyState title={t('mfa.admin.empty')}>{t('mfa.admin.empty_help')}</EmptyState>}
        columns={[
          {
            key: 'pick',
            label: t('mfa.admin.select_all'),
            className: 'ax-col-check',
            head: (
              <input
                type="checkbox"
                checked={allVisibleSelected}
                onChange={(e) => toggleAll(e.target.checked)}
                aria-label={t('mfa.admin.select_all')}
              />
            ),
            render: (row) => (
              <input
                type="checkbox"
                checked={selected[rowKey(row)] === true}
                onChange={(e) =>
                  setSelected((prev) => {
                    const next = { ...prev };
                    if (e.target.checked) {
                      next[rowKey(row)] = true;
                    } else {
                      delete next[rowKey(row)];
                    }
                    return next;
                  })
                }
                aria-label={t('mfa.admin.select_user', { name: row.display_name || row.username })}
              />
            ),
          },
          {
            key: 'user',
            label: t('mfa.admin.col_user'),
            render: (row) => (
              <>
                <CellTitle>{row.display_name || row.username}</CellTitle>
                <CellSub>{[row.username, row.email].filter(Boolean).join(', ')}</CellSub>
              </>
            ),
          },
          {
            key: 'ext',
            label: t('mfa.admin.col_ext'),
            render: (row) => [row.extension?.number, row.extension?.name].filter(Boolean).join(' ') || '—',
          },
          { key: 'tenant', label: t('mfa.admin.col_tenant'), render: (row) => dash(row.tenant_name || row.tenant_slug) },
          { key: 'roles', label: t('mfa.admin.col_roles'), render: (row) => row.roles?.map((role) => role.replace(/_/g, ' ')).join(', ') || '—' },
          { key: 'last', label: t('mfa.admin.col_last'), render: (row) => when(row.last_mfa_login_at) },
          {
            key: 'mfa',
            label: t('mfa.admin.col_mfa'),
            help: t('mfa.admin.roster_help'),
            render: (row) => (
              <Toggle
                checked={row.mfa_enabled}
                disabled={busyIds[row.user_id] === true || !row.mfa_enabled}
                onChange={(next) => onMfaToggle(row, next)}
              />
            ),
          },
        ]}
      />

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

function when(raw?: string | null): string {
  const d = raw ? new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z') : null;
  return d && !Number.isNaN(d.getTime()) ? d.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—';
}
