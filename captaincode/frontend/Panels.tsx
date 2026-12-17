import { useState } from 'react';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, EmptyState, Field, FilterBar, SearchBox, Fields, Modal, Panel, Table } from '@captaincore/ui';
import { CodeChip } from './Incidents';
import { blankDraft, call, fromTemplate, when, type Code, type Draft, type Location, type Options, type Settings } from './codeTypes';

export function CodesPanel({ options, codes, onEdit, onChanged, onIncidents }: {
  options: Options;
  codes: Code[];
  onEdit: (d: Draft) => void;
  onChanged: () => void;
  onIncidents: (codeId: string) => void;
}) {
  const t = useT('captaincode');
  const [picking, setPicking] = useState(false);
  const [set, setSet] = useState(options.templates[0]?.key ?? '');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');
  const can = options.can.write;
  const used = new Set(codes.map((c) => c.dial_number));
  const chosen = options.templates.find((s) => s.key === set);

  async function toggle(c: Code): Promise<void> {
    setBusy(c.id);
    setError('');
    try {
      await call('POST', `/api/v1/captaincode/codes/${c.id}/enabled`, { enabled: !c.enabled });
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {can ? (
        <div className="cc-bar">
          <Button variant="primary" type="button" onClick={() => setPicking(true)}>
            {t('action.new_code')}
          </Button>
        </div>
      ) : null}
      {codes.length === 0 ? (
        <EmptyState title={t('codes.empty_title')} action={can ? <Button variant="primary" type="button" onClick={() => setPicking(true)}>{t('action.new_code')}</Button> : undefined}>
          {t('codes.empty_body')}
        </EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'code', header: t('col.code') },
            { key: 'number', header: t('col.number') },
            { key: 'alerted', header: t('col.alerted') },
            { key: 'status', header: t('col.status') },
            { key: 'updated', header: t('col.updated') },
            { key: 'actions', header: '' },
          ]}
          rows={codes.map((c) => {
            const pages = c.targets.filter((x) => x.kind === 'page');
            const others = c.targets.filter((x) => x.kind !== 'page');
            const missing = c.targets.some((x) => x.missing);
            return {
              key: c.id,
              code: (
                <span>
                  <CodeChip code={c} />
                  <br />
                  <span className="cc-muted">{c.description || t(`priority.${c.priority}`)}</span>
                </span>
              ),
              number: c.dial_number,
              alerted: (
                <span>
                  {t('codes.overhead', { n: pages.length })} · {t('codes.callouts', { n: others.length })}
                  {missing ? (
                    <>
                      <br />
                      <Badge tone="bad">{t('codes.missing_target')}</Badge>
                    </>
                  ) : null}
                </span>
              ),
              status: !c.enabled ? <Badge>{t('codes.off')}</Badge> : c.live ? <Badge tone="ok">{t('codes.live')}</Badge> : <Badge tone="warn">{t('codes.testing')}</Badge>,
              updated: (
                <span className="cc-muted">
                  {when(c.updated_at)}
                  {c.updated_by ? ` · ${c.updated_by}` : ''}
                </span>
              ),
              actions: (
                <span className="ax-row-actions">
                  <Button type="button" variant="ghost" viewOk onClick={() => onEdit({ ...c })}>
                    {can ? t('action.edit') : t('action.view')}
                  </Button>
                  {can ? (
                    <Button type="button" variant="ghost" busy={busy === c.id} onClick={() => void toggle(c)}>
                      {c.enabled ? t('action.turn_off') : t('action.turn_on')}
                    </Button>
                  ) : null}
                  <Button type="button" variant="ghost" viewOk onClick={() => onIncidents(c.id)}>
                    {t('action.view_incidents')}
                  </Button>
                </span>
              ),
            };
          })}
        />
      )}
      {picking ? (
        <Modal
          title={t('templates.title')}
          hint={t('templates.hint')}
          size="lg"
          onClose={() => setPicking(false)}
          footer={
            <>
              <Button type="button" variant="secondary" onClick={() => setPicking(false)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" type="button" onClick={() => { setPicking(false); onEdit(blankDraft(options)); }}>
                {t('templates.blank')}
              </Button>
            </>
          }
        >
          <Fields>
            <Field name="template_set" label={t('templates.set')} help={t('help.template_set')}>
              <select value={set} onChange={(e) => setSet(e.target.value)}>
                {options.templates.map((s) => (
                  <option key={s.key} value={s.key}>
                    {s.label}
                  </option>
                ))}
              </select>
            </Field>
          </Fields>
          {chosen ? <p className="cc-muted">{chosen.note}</p> : null}
          <ul className="cc-templates">
            {(chosen?.codes ?? []).map((c) => (
              <li key={String(c.name)}>
                <button
                  type="button"
                  className="cc-template"
                  onClick={() => {
                    setPicking(false);
                    const d = fromTemplate(options, c);
                    if (used.has(d.dial_number)) {
                      d.dial_number = '';
                    }
                    onEdit(d);
                  }}
                >
                  <span className={`cc-codechip cc-code-${String(c.color)}`}>
                    <span className="cc-dot" aria-hidden="true" />
                    {String(c.name)}
                  </span>
                  <span className="cc-muted">
                    {String(c.description)} · {t(`priority.${String(c.priority)}`)} · {String(c.dial_number)}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </Modal>
      ) : null}
    </div>
  );
}

export function LocationsPanel({ options, locations, onChanged }: { options: Options; locations: Location[]; onChanged: () => void }) {
  const t = useT('captaincode');
  const [editing, setEditing] = useState<Partial<Location> | null>(null);
  const [deleting, setDeleting] = useState<Location | null>(null);
  const [error, setError] = useState('');
  const [importResult, setImportResult] = useState<{ created: number; updated: number; errors: { row: number; message: string }[] } | null>(null);
  const [pending, setPending] = useState<Record<string, string>[] | null>(null);
  const [q, setQ] = useState('');
  const can = options.can.write;
  const shown = locations.filter((l) => q === '' || `${l.number} ${l.name} ${l.department}`.toLowerCase().includes(q.toLowerCase()));

  async function save(): Promise<void> {
    if (!editing) {
      return;
    }
    setError('');
    try {
      await call(editing.id ? 'PATCH' : 'POST', `/api/v1/captaincode/locations${editing.id ? `/${editing.id}` : ''}`, editing as Record<string, unknown>);
      setEditing(null);
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  async function remove(l: Location): Promise<void> {
    setDeleting(null);
    try {
      await call('DELETE', `/api/v1/captaincode/locations/${l.id}`);
      onChanged();
    } catch (e) {
      setError((e as Error).message);
    }
  }

  function parse(text: string): Record<string, string>[] {
    const lines = text.split(/\r?\n/).filter((l) => l.trim() !== '');
    const split = (l: string) => (l.match(/("([^"]|"")*"|[^,]*)(,|$)/g) ?? []).map((c) => c.replace(/,$/, '').replace(/^"|"$/g, '').replace(/""/g, '"').trim()).slice(0, -1);
    const head = split(lines[0] ?? '').map((h) => h.toLowerCase());
    const hasHead = head.includes('number') && head.includes('name');
    const cols = hasHead ? head : ['number', 'name', 'department', 'building', 'floor'];
    return (hasHead ? lines.slice(1) : lines).map((l) => {
      const v = split(l);
      const row: Record<string, string> = {};
      cols.forEach((c, i) => (row[c] = v[i] ?? ''));
      return row;
    });
  }

  async function runImport(rows: Record<string, string>[], dry: boolean): Promise<void> {
    setError('');
    try {
      const res = await call<{ created: number; updated: number; errors: { row: number; message: string }[] }>('POST', '/api/v1/captaincode/locations/import', { rows, dry_run: dry });
      setImportResult(res);
      if (!dry) {
        setPending(null);
        onChanged();
      }
    } catch (e) {
      setError((e as Error).message);
    }
  }

  async function exportCsv(): Promise<void> {
    const res = await axFetch('/api/v1/captaincode/locations/export');
    if (!res.ok) {
      setError(t('error.export'));
      return;
    }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = 'locations.csv';
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <p className="cc-muted">{t('locations.lede')}</p>
      <FilterBar
        action={
          <>
        {can ? (
          <Button variant="primary" type="button" onClick={() => setEditing({ number: '', name: '', department: '', building: '', floor: '', enabled: true })}>
            {t('action.add_location')}
          </Button>
        ) : null}
        {can ? (
          <label className="cc-file">
            <span className="ax-btn ax-btn-secondary">{t('action.import_csv')}</span>
            <input
              type="file"
              accept=".csv,text/csv"
              onChange={(e) => {
                const f = e.target.files?.[0];
                if (f) {
                  void f.text().then((txt) => {
                    const rows = parse(txt);
                    setPending(rows);
                    void runImport(rows, true);
                  });
                }
                e.target.value = '';
              }}
            />
          </label>
        ) : null}
        <Button type="button" variant="secondary" viewOk onClick={() => void exportCsv()}>
          {t('action.export_csv')}
        </Button>
          </>
        }
      >
        <SearchBox live label={t('placeholder.search')} placeholder={t('placeholder.search')} value={q} onSearch={setQ} />
      </FilterBar>
      {importResult ? (
        <Alert tone={importResult.errors.length ? 'warning' : 'success'}>
          {pending ? t('locations.check_result', { created: importResult.created, updated: importResult.updated, errors: importResult.errors.length }) : t('locations.import_result', { created: importResult.created, updated: importResult.updated })}
          {importResult.errors.slice(0, 8).map((er) => (
            <div key={er.row}>{t('locations.row_error', { row: er.row, message: er.message })}</div>
          ))}
          {pending && importResult.created + importResult.updated > 0 ? (
            <div className="cc-gap">
              <Button variant="primary" type="button" onClick={() => void runImport(pending, false)}>
                {t('action.import_now', { n: importResult.created + importResult.updated })}
              </Button>
            </div>
          ) : null}
        </Alert>
      ) : null}
      <Table
        empty={shown.length === 0 ? t('locations.empty') : undefined}
        columns={[
          { key: 'number', header: t('col.location_number') },
          { key: 'name', header: t('col.name') },
          { key: 'department', header: t('col.department') },
          { key: 'where', header: t('col.building_floor') },
          { key: 'actions', header: '' },
        ]}
        rows={shown.map((l) => ({
          key: l.id,
          number: l.number,
          name: l.name,
          department: l.department || '—',
          where: [l.building, l.floor].filter(Boolean).join(' · ') || '—',
          actions: can ? (
            <span className="ax-row-actions">
              <Button type="button" variant="ghost" onClick={() => setEditing({ ...l })}>
                {t('action.edit')}
              </Button>
              <Button type="button" variant="danger" onClick={() => setDeleting(l)}>
                {t('action.delete')}
              </Button>
            </span>
          ) : null,
        }))}
      />
      {editing ? (
        <Modal
          title={editing.id ? t('locations.edit_title') : t('locations.new_title')}
          size="md"
          onClose={() => setEditing(null)}
          footer={
            <>
              <Button type="button" variant="secondary" onClick={() => setEditing(null)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" type="button" onClick={() => void save()}>
                {t('action.save')}
              </Button>
            </>
          }
        >
          <Fields>
            <Field name="loc_number" label={t('field.location_number')} help={t('help.location_number')}>
              <input value={editing.number ?? ''} inputMode="numeric" maxLength={8} onChange={(e) => setEditing({ ...editing, number: e.target.value.replace(/\D/g, '') })} />
            </Field>
            <Field name="loc_name" label={t('field.location_name')} help={t('help.location_name')}>
              <input value={editing.name ?? ''} maxLength={128} placeholder={t('placeholder.location_name')} onChange={(e) => setEditing({ ...editing, name: e.target.value })} />
            </Field>
            <Field name="loc_department" label={t('field.department')} help={t('help.department')}>
              <input value={editing.department ?? ''} maxLength={128} onChange={(e) => setEditing({ ...editing, department: e.target.value })} />
            </Field>
            <Field name="loc_building" label={t('field.building')} help={t('help.building')}>
              <input value={editing.building ?? ''} maxLength={64} onChange={(e) => setEditing({ ...editing, building: e.target.value })} />
            </Field>
            <Field name="loc_floor" label={t('field.floor')} help={t('help.floor')}>
              <input value={editing.floor ?? ''} maxLength={32} onChange={(e) => setEditing({ ...editing, floor: e.target.value })} />
            </Field>
            <Field name="loc_prompt" label={t('field.location_recording')} help={t('help.location_recording')}>
              <select value={editing.prompt_id ?? ''} onChange={(e) => setEditing({ ...editing, prompt_id: e.target.value || null })}>
                <option value="">{t('locations.no_recording')}</option>
                {options.prompts.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}
                  </option>
                ))}
              </select>
            </Field>
          </Fields>
        </Modal>
      ) : null}
      {deleting ? (
        <Confirm
          title={t('confirm.delete_location.title')}
          body={t('confirm.delete_location.body', { name: deleting.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setDeleting(null)}
          onConfirm={() => void remove(deleting)}
        />
      ) : null}
    </div>
  );
}

export function SettingsPanel({ options, onSaved }: { options: Options; onSaved: () => void }) {
  const t = useT('captaincode');
  const [s, setS] = useState<Settings>(options.settings);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [ok, setOk] = useState(false);
  const readOnly = !options.can.write;

  async function save(): Promise<void> {
    setBusy(true);
    setError('');
    setOk(false);
    try {
      const res = await call<{ settings: Settings }>('PUT', '/api/v1/captaincode/settings', s);
      setS(res.settings);
      setOk(true);
      onSaved();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {ok ? <Alert tone="success">{t('settings.saved')}</Alert> : null}
      {readOnly ? <Alert tone="info">{t('settings.read_only')}</Alert> : null}
      <fieldset className="cc-lock" disabled={readOnly}>
        <Panel title={t('settings.general')}>
          <Fields>
            <Field name="organization_name" label={t('field.organization_name')} help={t('help.organization_name')}>
              <input value={s.organization_name} maxLength={128} onChange={(e) => setS({ ...s, organization_name: e.target.value })} />
            </Field>
            <Field name="test_extension" label={t('field.test_extension')} help={t('help.test_extension')}>
              <select value={s.test_extension} onChange={(e) => setS({ ...s, test_extension: e.target.value })}>
                <option value="">{t('settings.no_test_phone')}</option>
                {options.extensions.map((x) => (
                  <option key={x.id} value={x.number}>
                    {x.number} · {x.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field name="alert_email" label={t('field.alert_email')} help={t('help.alert_email')}>
              <input type="email" value={s.alert_email} onChange={(e) => setS({ ...s, alert_email: e.target.value })} />
            </Field>
            <Field name="open_warning_minutes" label={t('field.open_warning_minutes')} help={t('help.open_warning_minutes')}>
              <input type="number" min={5} max={1440} value={s.open_warning_minutes} onChange={(e) => setS({ ...s, open_warning_minutes: Number(e.target.value) })} />
            </Field>
          </Fields>
        </Panel>
      </fieldset>
      {readOnly ? null : (
        <Button variant="primary" type="button" busy={busy} onClick={() => void save()}>
          {t('action.save_settings')}
        </Button>
      )}
    </div>
  );
}

export function ActivateDialog({ options, codes, onClose, onDone }: { options: Options; codes: Code[]; onClose: () => void; onDone: () => void }) {
  const t = useT('captaincode');
  const usable = codes.filter((c) => c.enabled && c.live);
  const [codeId, setCodeId] = useState(usable[0]?.id ?? '');
  const [location, setLocation] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const code = usable.find((c) => c.id === codeId);

  async function go(): Promise<void> {
    setBusy(true);
    setError('');
    try {
      await call('POST', '/api/v1/captaincode/incidents', { code_id: codeId, location });
      onDone();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={t('activate.title')}
      hint={t('activate.hint')}
      size="md"
      onClose={onClose}
      footer={
        <>
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('action.cancel')}
          </Button>
          <Button type="button" variant="danger" busy={busy} disabled={!code || (code.ask_location === 'required' && location === '')} onClick={() => void go()}>
            {code ? t('activate.go', { name: code.name }) : t('activate.pick')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {usable.length === 0 ? <Alert tone="warning">{t('activate.none_live')}</Alert> : null}
      <Fields>
        <Field name="activate_code" label={t('field.code')} help={t('help.activate_code')}>
          <select value={codeId} onChange={(e) => setCodeId(e.target.value)}>
            {usable.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name} ({c.dial_number})
              </option>
            ))}
          </select>
        </Field>
        <Field name="activate_location" label={t('field.location')} help={t('help.activate_location')}>
          <input value={location} inputMode="numeric" maxLength={8} placeholder={t('placeholder.location')} onChange={(e) => setLocation(e.target.value.replace(/\D/g, ''))} />
        </Field>
      </Fields>
    </Modal>
  );
}

