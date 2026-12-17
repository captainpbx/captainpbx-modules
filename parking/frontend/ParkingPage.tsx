import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { askFirst, Alert, Button, CellSub, CellTitle, DestinationPicker, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, useViewOnly, type DestinationValue, usePageLoading } from '@captaincore/ui';
import { ParkedCallsPanel } from './ParkedCallsPanel';
import { useParkedCalls } from './useParkedCalls';
import './parking.css';

export const routePath = '/parking';

type MohOpt = { id: string; name: string; asterisk_class: string };
type Lot = {
  id: string;
  name: string;
  lot_extension: string;
  slot_start: number;
  slot_count: number;
  slot_end?: number;
  parking_time: number;
  comeback_dial_time: number;
  moh_class_id: string | null;
  find_slot: string;
  hints: boolean;
  announce_slot: boolean;
  comeback_to_parker: boolean;
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
  destination_label?: string;
  cid_prefix: string | null;
  alert_info: string | null;
  is_default: boolean;
  enabled: boolean;
};

type FormState = {
  name: string;
  lot_extension: string;
  slot_start: number;
  slot_count: number;
  parking_time: number;
  comeback_dial_time: number;
  moh_class_id: string;
  find_slot: string;
  hints: boolean;
  announce_slot: boolean;
  comeback_to_parker: boolean;
  cid_prefix: string;
  alert_info: string;
  is_default: boolean;
  enabled: boolean;
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
};

const EMPTY_FORM: FormState = {
  name: '',
  lot_extension: '70',
  slot_start: 71,
  slot_count: 8,
  parking_time: 90,
  comeback_dial_time: 20,
  moh_class_id: '',
  find_slot: 'first',
  hints: true,
  announce_slot: true,
  comeback_to_parker: true,
  cid_prefix: '',
  alert_info: '',
  is_default: true,
  enabled: true,
  destination_type: 'hangup',
  destination_id: null,
  destination_arg: null,
};

export function ParkingPage() {
  const viewOnly = useViewOnly();
  const toast = useToast();
  const parked = useParkedCalls('/api/v1/parking/occupied');
  const [rows, setRows] = useState<Lot[]>([]);
  const [mohClasses, setMohClasses] = useState<MohOpt[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Lot | null | undefined>(undefined);
  const [form, setForm] = useState<FormState>(EMPTY_FORM);
  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
      const res = await api('GET', '/api/v1/parking');
      if (!res.ok) {
        throw new Error(String(res.data.error ?? 'load_failed'));
      }
      setRows(Array.isArray(res.data.lots) ? (res.data.lots as Lot[]) : []);
      setMohClasses(Array.isArray(res.data.moh_classes) ? (res.data.moh_classes as MohOpt[]) : []);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  function openCreate(): void {
    setEdit(null);
    setForm({ ...EMPTY_FORM, is_default: rows.length === 0 });
  }

  function openEdit(row: Lot): void {
    setEdit(row);
    setForm({
      name: row.name,
      lot_extension: row.lot_extension,
      slot_start: row.slot_start,
      slot_count: row.slot_count,
      parking_time: row.parking_time,
      comeback_dial_time: row.comeback_dial_time,
      moh_class_id: row.moh_class_id ?? '',
      find_slot: row.find_slot,
      hints: row.hints,
      announce_slot: row.announce_slot,
      comeback_to_parker: row.comeback_to_parker,
      cid_prefix: row.cid_prefix ?? '',
      alert_info: row.alert_info ?? '',
      is_default: row.is_default,
      enabled: row.enabled,
      destination_type: row.destination_type,
      destination_id: row.destination_id,
      destination_arg: row.destination_arg,
    });
  }

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    if (viewOnly) {
      return;
    }
    setError('');
    const body = {
      ...form,
      moh_class_id: form.moh_class_id === '' ? null : form.moh_class_id,
      cid_prefix: form.cid_prefix.trim() === '' ? null : form.cid_prefix.trim(),
      alert_info: form.alert_info.trim() === '' ? null : form.alert_info.trim(),
    };
    try {
      const res = edit
        ? await api('PATCH', `/api/v1/parking/${edit.id}`, body)
        : await api('POST', '/api/v1/parking', body);
      if (!res.ok) {
        throw new Error(String(res.data.error ?? res.data.message ?? 'save_failed'));
      }
      toast.push(edit ? 'Parking lot updated' : 'Parking lot created');
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function remove(row: Lot): Promise<void> {
    if (viewOnly) {
      return;
    }
    if (!(await askFirst(`Delete “${row.name}”?`))) return;
    const res = await api('DELETE', `/api/v1/parking/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success('Parking lot deleted');
    await reload();
  }

  const dest: DestinationValue = {
    type: form.destination_type,
    id: form.destination_id,
    arg: form.destination_arg,
  };
  const slotEnd = form.slot_start + form.slot_count - 1;

  return (
    <Page title="Parking" lede="Set a live call aside so someone else can pick it up from any phone in this tenant." loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <ParkedCallsPanel variant="admin" slots={parked.slots} calls={parked.calls} />
      <div className="pk-toolbar">
        <Button type="button" viewOk onClick={openCreate}>
          Add parking lot
        </Button>
      </div>
      {rows.length === 0 ? (
        <EmptyState title="No parking lots" body="Create a lot with a transfer number and numbered slots. Park by transferring to the lot or an empty slot." />
      ) : (
        <Table
          columns={[
            { key: 'name', header: 'Name' },
            { key: 'lot', header: 'Lot' },
            { key: 'slots', header: 'Slots' },
            { key: 'dest', header: 'Timeout' },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((r) => ({
            key: r.id,
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                <CellSub>
                  {r.is_default ? 'Default lot' : ''}
                  {!r.enabled ? ' Disabled' : ''}
                </CellSub>
              </>
            ),
            lot: r.lot_extension,
            slots: `${r.slot_start}–${r.slot_end ?? r.slot_start + r.slot_count - 1}`,
            dest: r.destination_label ?? r.destination_type,
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" viewOk onClick={() => openEdit(r)}>
                  Edit
                </Button>
                <Button type="button" variant="ghost" disabled={viewOnly} onClick={() => { if (!viewOnly) void remove(r); }}>
                  Delete
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal title={edit ? 'Edit parking lot' : 'Add parking lot'} size="lg" onClose={() => setEdit(undefined)}>
          <form onSubmit={(e) => void save(e)} className="pk-form">
            <p className="pk-hint">
              Park by transferring to the lot number, dialing an empty slot, or dialing *70 (default lot). Pick up by dialing a slot or using a BLF key programmed to that slot number. Slot numbers must not collide with extensions in this tenant.
            </p>
            <Fields>
              <Field name="name" label="Name" help="Internal label shown in the list and destinations.">
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="lot_extension" label="Lot number" help="Transfer here to auto-park. 2–8 digits. Unique in this tenant.">
                <input
                  value={form.lot_extension}
                  onChange={(e) => setForm({ ...form, lot_extension: e.target.value })}
                  required
                  pattern="[0-9]{2,8}"
                  placeholder="70"
                />
              </Field>
              <Field name="slot_start" label="First slot" help="First numbered space people dial or BLF to retrieve a parked call.">
                <input
                  type="number"
                  min={1}
                  value={form.slot_start}
                  onChange={(e) => setForm({ ...form, slot_start: Number(e.target.value) })}
                />
              </Field>
              <Field name="slot_count" label="Number of slots" help={`How many spaces to open. Range will be ${form.slot_start}–${slotEnd}. Maximum 50.`}>
                <input
                  type="number"
                  min={1}
                  max={50}
                  value={form.slot_count}
                  onChange={(e) => setForm({ ...form, slot_count: Number(e.target.value) })}
                />
              </Field>
              <Field name="parking_time" label="Park time (seconds)" help="How long a call stays in a slot before timeout.">
                <input
                  type="number"
                  min={15}
                  max={3600}
                  value={form.parking_time}
                  onChange={(e) => setForm({ ...form, parking_time: Number(e.target.value) })}
                />
              </Field>
              <Field name="comeback_dial_time" label="Ring parker (seconds)" help="After timeout, ring the person who parked the call for this long before the fallback destination.">
                <input
                  type="number"
                  min={5}
                  max={300}
                  value={form.comeback_dial_time}
                  onChange={(e) => setForm({ ...form, comeback_dial_time: Number(e.target.value) })}
                />
              </Field>
              <Field name="find_slot" label="Find slot" help="First packs onto the lowest idle slot. Next rotates so BLF keys share the load.">
                <select value={form.find_slot} onChange={(e) => setForm({ ...form, find_slot: e.target.value })}>
                  <option value="first">First empty</option>
                  <option value="next">Next (round-robin)</option>
                </select>
              </Field>
              <Field name="moh_class_id" label="Music on hold" help="Heard by the parked caller. Leave empty for the tenant default.">
                <select value={form.moh_class_id} onChange={(e) => setForm({ ...form, moh_class_id: e.target.value })}>
                  <option value="">Tenant default</option>
                  {mohClasses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="cid_prefix" label="Timeout CID prefix" help="Optional name prefix when the parked call comes back after timeout.">
                <input value={form.cid_prefix} onChange={(e) => setForm({ ...form, cid_prefix: e.target.value })} />
              </Field>
              <Field name="alert_info" label="Timeout Alert-Info" help="Optional SIP Alert-Info on the timeout ringback.">
                <input value={form.alert_info} onChange={(e) => setForm({ ...form, alert_info: e.target.value })} />
              </Field>
              <Field name="announce_slot" label="Announce slot" help="Speak the tenant slot number to the person who parked (not a hidden system id).">
                <Toggle checked={form.announce_slot} onChange={(v) => setForm({ ...form, announce_slot: v })} />
              </Field>
              <Field name="hints" label="BLF hints" help="Publish slot presence so phones can light a key for each space. Program the BLF as the slot number on this tenant’s SIP account.">
                <Toggle checked={form.hints} onChange={(v) => setForm({ ...form, hints: v })} />
              </Field>
              <Field name="comeback_to_parker" label="Come back to parker" help="On timeout, ring the parker first. If they miss, use the destination below. Never drop the caller.">
                <Toggle checked={form.comeback_to_parker} onChange={(v) => setForm({ ...form, comeback_to_parker: v })} />
              </Field>
              <Field name="is_default" label="Default lot" help="Idle *70 parks into the default lot. Only one default per tenant.">
                <Toggle checked={form.is_default} onChange={(v) => setForm({ ...form, is_default: v })} />
              </Field>
              <Field name="enabled" label="Enabled" help="Disabled lots stay in the list but are not dialable until re-enabled and config is applied.">
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
              <Field name="destination" label="Timeout destination" help="Where to send the caller if the parker does not answer (or come-back is off).">
                <DestinationPicker
                  value={dest}
                  onChange={(v) =>
                    setForm({
                      ...form,
                      destination_type: v.type,
                      destination_id: v.id,
                      destination_arg: v.arg ?? null,
                    })
                  }
                />
              </Field>
            </Fields>
            <div className="ax-form-foot">
              <Button type="button" variant="ghost" viewOk onClick={() => setEdit(undefined)}>
                Cancel
              </Button>
              <Button type="submit" disabled={viewOnly}>Save</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
