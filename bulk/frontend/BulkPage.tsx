import { useEffect, useMemo, useRef, useState } from 'react';
import { api, postMultipart } from '@captaincore/api';
import {
  Alert,
  Button,
  Field,
  Modal,
  Page,
  Panel,
  TabPanel,
  Tabs,
  usePageLoading,
  useToast,
  useViewOnly,
} from '@captaincore/ui';
import './bulk.css';

export const routePath = '/captain-bulk';

type BulkFieldMeta = {
  key: string;
  label: string;
  required: boolean;
  record_types?: string[];
  help?: string;
};

type BulkSheetMeta = {
  pack_id: string;
  label: string;
  help?: string;
  fields: BulkFieldMeta[];
  record_types: Array<{ id: string; label: string; table: string }>;
};

type Pack = {
  id: string;
  label: string;
  priority: number;
  capabilities?: string[];
  sheet?: BulkSheetMeta;
};

type Tenant = { id: string; name: string; slug: string };

type PreviewRow = {
  record_type: string;
  table: string;
  values: Record<string, unknown>;
  errors: string[];
};

type Preview = {
  pack_id: string;
  tenant_id: string;
  sheet: BulkSheetMeta;
  columns: Array<{ key: string; label: string; required: boolean }>;
  rows: PreviewRow[];
  row_count: number;
  error_count: number;
  ok: boolean;
};

type ModuleCard = {
  packId: string;
  title: string;
  group: string;
  blurb: string;
};

const CATEGORY_ORDER = ['Identity', 'Voice', 'Policy', 'Other'] as const;

const MODULE_CARDS: ModuleCard[] = [
  {
    packId: 'workforce',
    title: 'People, teams & extensions',
    group: 'Identity',
    blurb: 'People, teams, extensions, and devices',
  },
  { packId: 'directory', title: 'Contacts', group: 'Voice', blurb: 'Directory contacts and lists' },
  { packId: 'trunks', title: 'Trunks', group: 'Voice', blurb: 'Trunk settings (no auth secrets)' },
  { packId: 'inbound', title: 'Inbound routes', group: 'Voice', blurb: 'DID and caller-ID routing' },
  { packId: 'outbound', title: 'Outbound routes', group: 'Voice', blurb: 'Outbound dial patterns' },
  { packId: 'ivr', title: 'IVR', group: 'Voice', blurb: 'Menus, options, and destinations' },
  { packId: 'ringgroups', title: 'Ring groups', group: 'Voice', blurb: 'Simultaneous and sequential rings' },
  { packId: 'queues', title: 'Queues', group: 'Voice', blurb: 'Queues, agents, and wait settings' },
  { packId: 'parking', title: 'Parking', group: 'Voice', blurb: 'Call parking lots' },
  { packId: 'conferences', title: 'Conferences', group: 'Voice', blurb: 'Conference bridges' },
  { packId: 'paging', title: 'Paging', group: 'Voice', blurb: 'Paging and intercom groups' },
  { packId: 'businesshours', title: 'Business hours', group: 'Voice', blurb: 'Open/closed schedules' },
  { packId: 'callingpolicy', title: 'Calling policy', group: 'Policy', blurb: 'Dial permissions and PIN lists' },
  { packId: 'featurecodes', title: 'Feature codes', group: 'Policy', blurb: 'Star-code overrides' },
];

const BULK_HIDDEN_PACKS = new Set([
  'moh',
  'sounds',
  'voicemail',
  'recordings',
  'users',
  'groups',
  'extensions',
  'cdr',
  'cel',
]);

function groupSlug(group: string): string {
  return group.toLowerCase().replace(/[^a-z0-9]+/g, '-');
}

export function BulkPage() {
  const viewOnly = useViewOnly();
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState('identity');
  const [packs, setPacks] = useState<Pack[]>([]);
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [tenantId, setTenantId] = useState('');
  const [busyPack, setBusyPack] = useState<string | null>(null);
  const [statusNote, setStatusNote] = useState<string | null>(null);
  const [jobLogs, setJobLogs] = useState<string[]>([]);
  const [importMode, setImportMode] = useState<'merge' | 'replace'>('merge');
  const [preview, setPreview] = useState<Preview | null>(null);
  const [previewRows, setPreviewRows] = useState<PreviewRow[]>([]);
  const [previewBusy, setPreviewBusy] = useState(false);
  const fileRefs = useRef<Record<string, HTMLInputElement | null>>({});

  const tenantReady = tenantId !== '';

  function logsFromJob(job: unknown): string[] {
    const j = job as { logs?: Array<{ t?: string; msg?: string; phase?: string }> } | null;
    if (!j?.logs?.length) return [];
    return j.logs.map((line) => {
      const phase = line.phase ? `[${line.phase}] ` : '';
      return `${phase}${line.msg ?? ''}`;
    });
  }

  const packMap = useMemo(() => new Map(packs.map((p) => [p.id, p])), [packs]);

  const cards = useMemo(() => {
    const known = new Set(MODULE_CARDS.map((c) => c.packId));
    const extras = packs
      .filter((p) => !known.has(p.id) && !BULK_HIDDEN_PACKS.has(p.id))
      .map((p) => ({
        packId: p.id,
        title: p.label,
        group: 'Other',
        blurb: p.sheet?.help || `DataPack ${p.id}`,
      }));
    return [...MODULE_CARDS, ...extras];
  }, [packs]);

  const cardsByGroup = useMemo(() => {
    const map = new Map<string, ModuleCard[]>();
    for (const card of cards) {
      if (!map.has(card.group)) map.set(card.group, []);
      map.get(card.group)!.push(card);
    }
    return CATEGORY_ORDER.filter((group) => (map.get(group)?.length ?? 0) > 0).map((group) => ({
      group,
      id: groupSlug(group),
      items: map.get(group)!,
    }));
  }, [cards]);

  useEffect(() => {
    if (!cardsByGroup.some((g) => g.id === tab) && cardsByGroup[0]) {
      setTab(cardsByGroup[0].id);
    }
  }, [cardsByGroup, tab]);

  async function reload() {
    setError(null);
    const [p, t] = await Promise.all([
      api('GET', '/api/v1/bulk/packs'),
      api('GET', '/api/v1/bulk/tenants'),
    ]);
    if (!p.ok || !t.ok) {
      setError('Unable to load Captain Bulk');
      return;
    }
    const nextPacks = (p.data as { packs: Pack[] }).packs ?? [];
    const nextTenants = (t.data as { tenants: Tenant[] }).tenants ?? [];
    setPacks(nextPacks);
    setTenants(nextTenants);
    setTenantId((prev) => {
      if (prev && nextTenants.some((x) => x.id === prev)) return prev;
      return nextTenants[0]?.id ?? '';
    });
  }

  useEffect(() => {
    void reload().finally(finishLoading);
  }, []);

  async function exportModule(packId: string) {
    if (!tenantReady) {
      toast.error('Choose a tenant first');
      return;
    }
    setBusyPack(packId);
    setJobLogs([]);
    setStatusNote(`Exporting ${packId} for selected tenant…`);
    const res = await api('POST', '/api/v1/bulk/export', {
      packs: [packId],
      tenant_id: tenantId,
    });
    setBusyPack(null);
    if (!res.ok) {
      const failed = res.data as { job?: unknown };
      setJobLogs(logsFromJob(failed.job));
      setStatusNote(`Export failed for ${packId}`);
      toast.error(`Export failed for ${packId}`);
      return;
    }
    const data = res.data as { download_url?: string; job?: unknown };
    setJobLogs(logsFromJob(data.job));
    setStatusNote(`Export ready for ${packId}`);
    toast.success(`${packId} export ready`);
    if (data.download_url) {
      window.location.href = data.download_url;
    }
  }

  function openImportPicker(packId: string) {
    if (viewOnly) {
      return;
    }
    if (!tenantReady) {
      toast.error('Choose a tenant first');
      return;
    }
    setStatusNote(`Choose a .csv to preview for ${packId}.`);
    fileRefs.current[packId]?.click();
  }

  async function onFileChosen(packId: string, file: File | null) {
    if (viewOnly || !file) return;
    if (!tenantReady) {
      toast.error('Choose a tenant first');
      return;
    }
    setBusyPack(packId);
    setJobLogs([]);
    setStatusNote(`Reading ${packId} CSV…`);
    const body = new FormData();
    body.append('file', file);
    body.append('tenant_id', tenantId);
    body.append('packs', JSON.stringify([packId]));
    try {
      const data = await postMultipart('/api/v1/bulk/preview', body);
      const next = (data as { preview?: Preview }).preview;
      if (!next) throw new Error('No preview');
      setPreview(next);
      setPreviewRows(next.rows.map((r) => ({ ...r, values: { ...r.values }, errors: [...r.errors] })));
      setStatusNote(`Review ${next.row_count} row(s) before importing ${packId}.`);
    } catch {
      setStatusNote(`Could not preview ${packId}`);
      toast.error(`Could not preview ${packId}`);
    }
    setBusyPack(null);
  }

  function updatePreviewCell(rowIndex: number, key: string, value: string) {
    setPreviewRows((prev) =>
      prev.map((row, i) => {
        if (i !== rowIndex) return row;
        const values = { ...row.values, [key]: value };
        return { ...row, values, errors: [] };
      }),
    );
  }

  function closePreview() {
    setPreview(null);
    setPreviewRows([]);
    setPreviewBusy(false);
  }

  async function confirmImport() {
    if (viewOnly || !preview) return;
    setPreviewBusy(true);
    const res = await api('POST', '/api/v1/bulk/import', {
      tenant_id: preview.tenant_id,
      pack: preview.pack_id,
      mode: importMode,
      rows: previewRows.map((r) => ({
        record_type: r.record_type,
        table: r.table,
        values: r.values,
      })),
    });
    setPreviewBusy(false);
    if (!res.ok) {
      const failed = res.data as { job?: unknown };
      setJobLogs(logsFromJob(failed.job));
      setStatusNote(`Import failed for ${preview.pack_id}`);
      toast.error(`Import failed for ${preview.pack_id}`);
      return;
    }
    const data = res.data as { job?: unknown };
    setJobLogs(logsFromJob(data.job));
    setStatusNote(`Import finished for ${preview.pack_id}`);
    toast.success(`${preview.pack_id} import finished`);
    closePreview();
  }

  const activeGroup = cardsByGroup.find((g) => g.id === tab) ?? cardsByGroup[0];
  const previewColumns = preview?.columns ?? [];

  return (
    <Page title="Captain Bulk" lede="Tenant CSV import & export — module by module" loading={loading}>
      <div className="bulk-page">
        {error ? <Alert tone="danger">{error}</Alert> : null}

        <Panel title="Tenant">
          <p className="bulk-hint">
            Captain Bulk is tenant-only. Choose the tenant first, then export or import one module at a time.
            Columns use friendly names; required fields are marked on each card. Whole-appliance disaster recovery
            stays in Captain Vault.
          </p>
          <div className="bulk-toolbar">
            <Field label="Tenant" help="Required for every export and import">
              <select value={tenantId} onChange={(e) => setTenantId(e.target.value)}>
                {tenants.length === 0 ? <option value="">No tenants available</option> : null}
                {tenants.map((t) => (
                  <option key={t.id} value={t.id}>
                    {t.name}
                    {t.slug ? ` (${t.slug})` : ''}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Import mode">
              <select
                value={importMode}
                onChange={(e) => setImportMode(e.target.value as 'merge' | 'replace')}
              >
                <option value="merge">Merge</option>
                <option value="replace">Replace</option>
              </select>
            </Field>
          </div>
        </Panel>

        <Tabs
          aria-label="Captain Bulk categories"
          variant="bar"
          current={tab}
          onChange={setTab}
          tabs={cardsByGroup.map((g) => ({
            id: g.id,
            label: g.group,
            badge: g.items.length || undefined,
          }))}
        />

        {cardsByGroup.map((section) => (
          <TabPanel key={section.id} id={section.id} current={tab}>
            <Panel title={`${section.group} import / export`}>
              {statusNote ? (
                <div className={`bulk-status-banner${busyPack ? ' is-busy' : ''}`}>
                  {busyPack ? <span className="ax-spinner" aria-hidden="true" /> : null}
                  <span>{statusNote}</span>
                </div>
              ) : null}

              {jobLogs.length > 0 ? (
                <pre className="bulk-job-logs" aria-label="Job logs">
                  {jobLogs.join('\n')}
                </pre>
              ) : null}

              <div className="bulk-module-grid">
                {section.items.map((card) => {
                  const pack = packMap.get(card.packId);
                  const available = !!pack;
                  const busy = busyPack === card.packId;
                  const sheet = pack?.sheet;
                  const required = (sheet?.fields ?? []).filter((f) => f.required);
                  const optional = (sheet?.fields ?? []).filter((f) => !f.required);
                  return (
                    <article
                      key={card.packId}
                      className={`bulk-module-card${available ? '' : ' is-off'}`}
                    >
                      <div className="bulk-module-card__head">
                        <h3 className="bulk-module-card__title">{card.title}</h3>
                        <span className="bulk-module-card__group">{card.packId}</span>
                      </div>
                      <p className="bulk-module-card__blurb">{sheet?.help || card.blurb}</p>
                      {sheet ? (
                        <div className="bulk-field-legend">
                          {required.length > 0 ? (
                            <p>
                              <strong>Required:</strong>{' '}
                              {required.map((f) => f.label).join(', ')}
                            </p>
                          ) : null}
                          {optional.length > 0 ? (
                            <p>
                              <strong>Optional:</strong>{' '}
                              {optional.map((f) => f.label).join(', ')}
                            </p>
                          ) : null}
                        </div>
                      ) : null}
                      <div className="bulk-module-card__actions">
                        <Button
                          variant="primary"
                          disabled={!available || !tenantReady || busyPack !== null}
                          busy={busy}
                          onClick={() => void exportModule(card.packId)}
                        >
                          Export
                        </Button>
                        <Button
                          variant="secondary"
                          disabled={viewOnly || !available || !tenantReady || busyPack !== null}
                          busy={busy}
                          onClick={() => openImportPicker(card.packId)}
                        >
                          Import
                        </Button>
                        <input
                          ref={(el) => {
                            fileRefs.current[card.packId] = el;
                          }}
                          className="bulk-module-card__file"
                          type="file"
                          accept=".csv,text/csv"
                          tabIndex={-1}
                          disabled={viewOnly}
                          onChange={(e) => {
                            const f = e.target.files?.[0] ?? null;
                            e.target.value = '';
                            void onFileChosen(card.packId, f);
                          }}
                        />
                      </div>
                      {!available ? (
                        <span className="bulk-module-card__blurb">Not available on this appliance</span>
                      ) : null}
                    </article>
                  );
                })}
              </div>
            </Panel>
          </TabPanel>
        ))}

        {!activeGroup ? (
          <Panel title="Captain Bulk">
            <p className="bulk-hint">No import/export modules are available on this appliance yet.</p>
          </Panel>
        ) : null}
      </div>

      {preview ? (
        <Modal
          title={`Import preview — ${preview.pack_id}`}
          eyebrow={importMode === 'replace' ? 'Replace mode' : 'Merge mode'}
          hint="Edit values below, then confirm. Nothing is written until you confirm."
          size="xl"
          onClose={closePreview}
          footer={
            <>
              <Button variant="secondary" onClick={closePreview} disabled={previewBusy}>
                Cancel
              </Button>
              <Button
                variant="primary"
                busy={previewBusy}
                disabled={viewOnly || previewRows.some((r) => r.errors.length > 0)}
                onClick={() => void confirmImport()}
              >
                Confirm import
              </Button>
            </>
          }
        >
          <div className="bulk-preview">
            {!preview.ok || previewRows.some((r) => r.errors.length > 0) ? (
              <Alert tone="warning">
                Fix highlighted required fields before confirming ({preview.error_count || 'validation'} issue
                mark(s)).
              </Alert>
            ) : (
              <Alert tone="info">
                {preview.row_count} row(s) ready for tenant {preview.tenant_id}.
              </Alert>
            )}
            <div className="bulk-preview-scroll">
              <table className="bulk-preview-table">
                <thead>
                  <tr>
                    <th>Record type</th>
                    {previewColumns.map((c) => (
                      <th key={c.key}>
                        {c.label}
                        {c.required ? ' *' : ''}
                      </th>
                    ))}
                    <th>Issues</th>
                  </tr>
                </thead>
                <tbody>
                  {previewRows.map((row, idx) => (
                    <tr key={`${row.record_type}-${idx}`} className={row.errors.length ? 'has-error' : undefined}>
                      <td>{row.record_type}</td>
                      {previewColumns.map((c) => (
                        <td key={c.key}>
                          <input
                            value={String(row.values[c.key] ?? '')}
                            onChange={(e) => updatePreviewCell(idx, c.key, e.target.value)}
                            aria-label={`${c.label} row ${idx + 1}`}
                          />
                        </td>
                      ))}
                      <td className="bulk-preview-errors">{row.errors.join('; ') || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </Modal>
      ) : null}
    </Page>
  );
}
