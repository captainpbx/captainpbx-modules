import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Button, CellSub, CellTitle, DestinationPicker, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, type DestinationValue, usePageLoading } from '@captaincore/ui';
import './inbound.css';

type Row = {
  id: string;
  name: string;
  did: string;
  cid: string;
  priority: number;
  cid_priority: boolean;
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
  destination_label: string;
  record: string;
  enabled: boolean;
};

type Form = Omit<Row, 'id' | 'destination_label' | 'priority'> & { priority: string };

const EMPTY: Form = {
  name: '',
  did: '',
  cid: '',
  priority: '100',
  cid_priority: false,
  destination_type: '',
  destination_id: null,
  destination_arg: null,
  record: 'inherit',
  enabled: true,
};

export const routePath = '/inbound';

export function InboundPage() {
  const t = useT('inbound');
  const tCore = useT('core');
  const toast = useToast();
  const [rows, setRows] = useState<Row[]>([]);
  const [editing, setEditing] = useState<Row | null | undefined>(undefined);
  const [form, setForm] = useState<Form>(EMPTY);
  const [error, setError] = useState('');

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/inbound-routes');
    if (!res.ok) {
      setError(t('msg.unable_to_load_inbound_routes'));
      return;
    }
    setRows(Array.isArray(res.data.routes) ? (res.data.routes as Row[]) : []);
    setError('');
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  function open(row?: Row): void {
    setEditing(row ?? null);
    setForm(row ? { ...row, priority: String(row.priority) } : EMPTY);
  }

  async function save(event: FormEvent): Promise<void> {
    event.preventDefault();
    const payload = { ...form, priority: Number(form.priority) };
    const res = await api(
      editing ? 'PATCH' : 'POST',
      editing ? `/api/v1/inbound-routes/${editing.id}` : '/api/v1/inbound-routes',
      payload,
    );
    if (!res.ok) {
      setError(res.status === 422 ? t('msg.choose_a_valid_destination_and_check_did_cid') : t('msg.unable_to_save_route'));
      return;
    }
    toast.success(editing ? t('msg.inbound_route_updated') : t('msg.inbound_route_created'));
    notifyApplyStateChanged();
    setEditing(undefined);
    await reload();
  }

  async function remove(row: Row): Promise<void> {
    if (!(await askFirst(t('msg.delete_inbound_route', { did: String(row.name || row.did) })))) return;
    if ((await api('DELETE', `/api/v1/inbound-routes/${row.id}`, {})).ok) {
      toast.success(t('toast.inbound_route_deleted'));
      notifyApplyStateChanged();
      await reload();
    }
  }

  const destination: DestinationValue = {
    type: form.destination_type,
    id: form.destination_id,
    arg: form.destination_arg,
  };

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <>
          <Button variant="primary" onClick={() => open()}>
            {t('text.add_inbound_route')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState
          title={t('page.title_2')}
          action={
            <Button variant="primary" onClick={() => open()}>
              {t('text.add_inbound_route')}
            </Button>
          }
        >
          {t('text.map_a_did_to_an_extension_hangup_or_any_dest')}
        </EmptyState>
      ) : (
        <div className="inbound-card">
          <Table>
            <thead>
              <tr>
                <th>{t('label.name')}</th>
                <th>{t('text.did_cid')}</th>
                <th>{t('text.destination')}</th>
                <th>{t('label.status')}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                <tr key={row.id}>
                  <td>
                    <CellTitle>{row.name || t('text.unnamed_route')}</CellTitle>
                    <CellSub>
                      Priority {row.priority}
                      {row.cid_priority ? t('text.cid_priority') : ''}
                    </CellSub>
                  </td>
                  <td>
                    <CellTitle>{row.did || t('text.any_did')}</CellTitle>
                    {row.cid ? <CellSub>From {row.cid}</CellSub> : null}
                  </td>
                  <td>{row.destination_label}</td>
                  <td>
                    <span className={`ax-status is-${row.enabled ? 'ok' : 'off'}`}>{t(row.enabled ? 'status.on' : 'status.off')}</span>
                  </td>
                  <td className="is-end">
                    <Button variant="secondary" onClick={() => open(row)}>
                      {t('text.edit')}
                    </Button>
                    <Button variant="danger" onClick={() => void remove(row)}>
                      {t('text.delete')}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </Table>
        </div>
      )}

      {editing !== undefined ? (
        <Modal
          size="lg"
          eyebrow={tCore('nav.category.routes')}
          title={editing ? t('title.edit_inbound_route') : t('title.new_inbound_route')}
          onClose={() => setEditing(undefined)}
        >
          <form onSubmit={save} className="inbound-form">
            <Fields compact>
              <Field name="name" label={t('label.name')} help={t('help.optional_label_in_the_inbound_list_e_g_main_supp')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
              </Field>
              <Field
                name="priority"
                label={t('label.priority')}
                help={t('help.lower_numbers_are_preferred_when_several_routes_')}
              >
                <input
                  type="number"
                  min={1}
                  value={form.priority}
                  onChange={(e) => setForm({ ...form, priority: e.target.value })}
                />
              </Field>
              <Field
                name="did"
                label={t('label.did_match')}
                help={t('help.called_number_as_delivered_by_the_trunk_leave_em')}
              >
                <input
                  value={form.did}
                  onChange={(e) => setForm({ ...form, did: e.target.value })}
                  placeholder={t('placeholder.e_g_14155550100')}
                />
              </Field>
              <Field
                name="cid"
                label={t('label.caller_id_match')}
                help={t('help.optional_only_match_calls_from_this_caller_id_le')}
              >
                <input value={form.cid} onChange={(e) => setForm({ ...form, cid: e.target.value })} />
              </Field>
              <Field
                name="record"
                label={t('label.recording')}
                help={t('help.override_call_recording_for_this_did_inherit_kee')}
              >
                <select value={form.record} onChange={(e) => setForm({ ...form, record: e.target.value })}>
                  <option value="inherit">{t('text.inherit')}</option>
                  <option value="yes">{t('text.always')}</option>
                  <option value="no">{t('text.never')}</option>
                  <option value="ondemand">{t('text.on_demand')}</option>
                </select>
              </Field>
              <Field
                name="cid_priority"
                label={t('label.cid_priority')}
                help={t('help.when_enabled_this_route_is_preferred_when_the_ca')}
              >
                <Toggle
                  checked={form.cid_priority}
                  onChange={(next) => setForm({ ...form, cid_priority: next })}
                />
              </Field>
              <Field name="enabled" label={t('label.status')} help={t('help.disabled_routes_are_ignored_until_you_enable_the')}>
                <Toggle checked={form.enabled} onChange={(next) => setForm({ ...form, enabled: next })} />
              </Field>
            </Fields>
            <section className="inbound-destination">
              <div className="inbound-destination-head">
                <strong>{t('text.destination')}</strong>
                <span>{t('text.where_the_call_goes_after_the_did_matches_on')}</span>
              </div>
              <DestinationPicker
                value={destination}
                onChange={(next) =>
                  setForm({
                    ...form,
                    destination_type: next.type,
                    destination_id: next.id,
                    destination_arg: next.arg ?? null,
                  })
                }
              />
            </section>
            <div className="ax-form-foot">
              <Button type="button" variant="secondary" viewOk onClick={() => setEditing(undefined)}>
                {t('text.cancel')}
              </Button>
              <Button type="submit" variant="primary">{t('action.save_route')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
