import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, FormBar, Page, Table, usePageLoading, useToast } from '@captaincore/ui';

type DeviceRow = {
  id: string;
  extension_id: string;
  type: string;
  label: string;
  endpoint: string;
  registered: boolean;
  sip_secret?: string | null;
};

type ExtensionRow = { id: string; number: string; display_name: string };

export const routePath = '/devices';

export function DevicesPage() {
  const t = useT('devices');
  const toast = useToast();
  const [rows, setRows] = useState<DeviceRow[]>([]);
  const [extensions, setExtensions] = useState<ExtensionRow[]>([]);
  const [extensionId, setExtensionId] = useState('');
  const [type, setType] = useState('desk_phone');
  const [label, setLabel] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [secret, setSecret] = useState<string | null>(null);
  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
      const devices = await api('GET', '/api/v1/devices');
      const exts = await api('GET', '/api/v1/extensions');
      if (!devices.ok || !exts.ok) {
        setError(devices.status === 409 || exts.status === 409 ? t('msg.select_a_tenant_first') : t('msg.unable_to_load_devices'));
        return;
      }
      setError(null);
      setRows(Array.isArray(devices.data.devices) ? (devices.data.devices as DeviceRow[]) : []);
      const list = Array.isArray(exts.data.extensions) ? (exts.data.extensions as ExtensionRow[]) : [];
      setExtensions(list);
      if (extensionId === '' && list[0]) {
        setExtensionId(list[0].id);
      }
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  async function onSubmit(event: FormEvent): Promise<void> {
    event.preventDefault();
    const res = await api('POST', '/api/v1/devices', {
      extension_id: extensionId,
      type,
      label: label || type,
    });
    if (!res.ok) {
      setError(t('msg.could_not_create_device'));
      return;
    }
    const device = res.data.device as DeviceRow | undefined;
    setSecret(device?.sip_secret ?? null);
    setLabel('');
    toast.success(t('toast.sip_endpoint_created'));
    notifyApplyStateChanged();
    await reload();
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {secret ? (
        <Alert tone="success">
          SIP secret (copy now): <code>{secret}</code>
        </Alert>
      ) : null}
      <FormBar onSubmit={onSubmit}>
        <label>
          Extension
          <select value={extensionId} onChange={(e) => setExtensionId(e.target.value)} required>
            {extensions.map((ext) => (
              <option key={ext.id} value={ext.id}>
                {ext.number} — {ext.display_name}
              </option>
            ))}
          </select>
        </label>
        <label>
          Type
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="desk_phone">{t('text.desk_phone')}</option>
            <option value="softphone">{t('text.softphone')}</option>
            <option value="webrtc">{t('text.webrtc')}</option>
            <option value="mobile">{t('text.mobile')}</option>
          </select>
        </label>
        <label>
          Label
          <input value={label} onChange={(e) => setLabel(e.target.value)} />
        </label>
        <Button type="submit" variant="primary">{t('action.create_sip_endpoint')}</Button>
      </FormBar>
      <Table>
        <thead>
          <tr>
            <th>{t('text.endpoint')}</th>
            <th>{t('text.type')}</th>
            <th>{t('text.label')}</th>
            <th>{t('text.registered')}</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.id}>
              <td>{row.endpoint}</td>
              <td>{row.type}</td>
              <td>{row.label}</td>
              <td>
                <Badge tone={row.registered ? 'ok' : 'muted'}>{row.registered ? 'yes' : 'no'}</Badge>
              </td>
            </tr>
          ))}
        </tbody>
      </Table>
    </Page>
  );
}
