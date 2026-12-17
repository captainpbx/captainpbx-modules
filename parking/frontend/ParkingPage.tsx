import { useEffect, useState, type FormEvent } from 'react';
import { useT } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import { askFirst, Alert, Badge, Button, CellSub, CellTitle, DestinationPicker, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, useViewOnly, type DestinationValue, usePageLoading } from '@captaincore/ui';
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
  const t = useT('parking');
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
      toast.push(edit ? t('msg.parking_lot_updated') : t('msg.parking_lot_created'));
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
    if (!(await askFirst(t('msg.delete', { name: String(row.name) })))) return;
    const res = await api('DELETE', `/api/v1/parking/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success(t('msg.parking_lot_deleted'));
    await reload();
  }

  const dest: DestinationValue = {
    type: form.destination_type,
    id: form.destination_id,
    arg: form.destination_arg,
  };
  const slotEnd = form.slot_start + form.slot_count - 1;

  return (
    <Page title={t('page.title')} lede={t('lede.set_a_live_call_aside_so_someone_else_can_pi')} loading={loading}
      actions={
        <Button variant="primary" viewOk onClick={openCreate}>
          {t('text.add_parking_lot')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <ParkedCallsPanel variant="admin" slots={parked.slots} calls={parked.calls} />
      {rows.length === 0 ? (
        <EmptyState title={t('title.no_parking_lots')} body={t('body.create_a_lot_with_a_transfer_number_and_numb')} />
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('header.name') },
            { key: 'lot', header: t('header.lot') },
            { key: 'slots', header: t('header.slots') },
            { key: 'dest', header: t('header.timeout') },
            { key: 'state', header: t('header.status') },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((r) => ({
            key: r.id,
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                {r.is_default ? <CellSub>{t('text.default_lot')}</CellSub> : null}
              </>
            ),
            lot: r.lot_extension,
            slots: `${r.slot_start}–${r.slot_end ?? r.slot_start + r.slot_count - 1}`,
            dest: r.destination_label ?? r.destination_type,
            state: <Badge tone={r.enabled ? 'ok' : 'muted'}>{r.enabled ? t('text.on') : t('text.off')}</Badge>,
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" viewOk onClick={() => openEdit(r)}>
                  {t('text.edit')}
                </Button>
                <Button type="button" variant="danger" disabled={viewOnly} onClick={() => { if (!viewOnly) void remove(r); }}>
                  {t('text.delete')}
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal title={edit ? t('title.edit_parking_lot') : t('text.add_parking_lot')} size="lg" onClose={() => setEdit(undefined)}>
          <form onSubmit={(e) => void save(e)} className="pk-form">
            <p className="ax-muted">
              {t('text.park_by_transferring_to_the_lot_number_diali')}
            </p>
            <Fields>
              <Field name="name" label={t('header.name')} help={t('help.internal_label_shown_in_the_list_and_destina')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="lot_extension" label={t('label.lot_number')} help={t('help.transfer_here_to_auto_park_2_8_digits_unique')}>
                <input
                  value={form.lot_extension}
                  onChange={(e) => setForm({ ...form, lot_extension: e.target.value })}
                  required
                  pattern="[0-9]{2,8}"
                  placeholder="70"
                />
              </Field>
              <Field name="slot_start" label={t('label.first_slot')} help={t('help.first_numbered_space_people_dial_or_blf_to_r')}>
                <input
                  type="number"
                  min={1}
                  value={form.slot_start}
                  onChange={(e) => setForm({ ...form, slot_start: Number(e.target.value) })}
                />
              </Field>
              <Field name="slot_count" label={t('label.number_of_slots')} help={t('help.how_many_spaces_to_open_range_will_be_maximu', { slot_start: String(form.slot_start), slotEnd: String(slotEnd) })}>
                <input
                  type="number"
                  min={1}
                  max={50}
                  value={form.slot_count}
                  onChange={(e) => setForm({ ...form, slot_count: Number(e.target.value) })}
                />
              </Field>
              <Field name="parking_time" label={t('label.park_time_seconds')} help={t('help.how_long_a_call_stays_in_a_slot_before_timeo')}>
                <input
                  type="number"
                  min={15}
                  max={3600}
                  value={form.parking_time}
                  onChange={(e) => setForm({ ...form, parking_time: Number(e.target.value) })}
                />
              </Field>
              <Field name="comeback_dial_time" label={t('label.ring_parker_seconds')} help={t('help.after_timeout_ring_the_person_who_parked_the')}>
                <input
                  type="number"
                  min={5}
                  max={300}
                  value={form.comeback_dial_time}
                  onChange={(e) => setForm({ ...form, comeback_dial_time: Number(e.target.value) })}
                />
              </Field>
              <Field name="find_slot" label={t('label.find_slot')} help={t('help.first_packs_onto_the_lowest_idle_slot_next_r')}>
                <select value={form.find_slot} onChange={(e) => setForm({ ...form, find_slot: e.target.value })}>
                  <option value="first">{t('text.first_empty')}</option>
                  <option value="next">{t('text.next_round_robin')}</option>
                </select>
              </Field>
              <Field name="moh_class_id" label={t('label.music_on_hold')} help={t('help.heard_by_the_parked_caller_leave_empty_for_t')}>
                <select value={form.moh_class_id} onChange={(e) => setForm({ ...form, moh_class_id: e.target.value })}>
                  <option value="">{t('text.tenant_default')}</option>
                  {mohClasses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="cid_prefix" label={t('label.timeout_cid_prefix')} help={t('help.optional_name_prefix_when_the_parked_call_co')}>
                <input value={form.cid_prefix} onChange={(e) => setForm({ ...form, cid_prefix: e.target.value })} />
              </Field>
              <Field name="alert_info" label={t('label.timeout_alert_info')} help={t('help.optional_sip_alert_info_on_the_timeout_ringb')}>
                <input value={form.alert_info} onChange={(e) => setForm({ ...form, alert_info: e.target.value })} />
              </Field>
              <Field name="announce_slot" label={t('label.announce_slot')} help={t('help.speak_the_tenant_slot_number_to_the_person_w')}>
                <Toggle checked={form.announce_slot} onChange={(v) => setForm({ ...form, announce_slot: v })} />
              </Field>
              <Field name="hints" label={t('label.blf_hints')} help={t('help.publish_slot_presence_so_phones_can_light_a')}>
                <Toggle checked={form.hints} onChange={(v) => setForm({ ...form, hints: v })} />
              </Field>
              <Field name="comeback_to_parker" label={t('label.come_back_to_parker')} help={t('help.on_timeout_ring_the_parker_first_if_they_mis')}>
                <Toggle checked={form.comeback_to_parker} onChange={(v) => setForm({ ...form, comeback_to_parker: v })} />
              </Field>
              <Field name="is_default" label={t('text.default_lot')} help={t('help.idle_70_parks_into_the_default_lot_only_one')}>
                <Toggle checked={form.is_default} onChange={(v) => setForm({ ...form, is_default: v })} />
              </Field>
              <Field name="enabled" label={t('label.enabled')} help={t('help.disabled_lots_stay_in_the_list_but_are_not_d')}>
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
              <Field name="destination" label={t('label.timeout_destination')} help={t('help.where_to_send_the_caller_if_the_parker_does')}>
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
                {t('text.cancel')}
              </Button>
              <Button type="submit" variant="primary" disabled={viewOnly}>{t('text.save')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
