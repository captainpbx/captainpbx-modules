import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { api, type AuthUser, type Tenant } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { openPath, useRecordPath } from '@captaincore/nav';
import {
  Alert,
  Button,
  Confirm,
  DataTable,
  Field,
  Fields,
  FilterBar,
  Modal,
  Page,
  SearchBox,
  Toggle,
  useToast,
  type DataColumn,
} from '@captaincore/ui';
import { ExtensionRecord } from './ExtensionRecord';
import { apiMessage, expandPinTemplate, isVirtual, nextFreeRange, type Row, type Seats } from './extensionForm';
import './extensions.css';

export const routePath = '/extensions';

function canOpenPortal(user: AuthUser | null | undefined): boolean {
  if (!user || user.platform_readonly) {
    return false;
  }
  return user.is_platform_admin || (user.permissions ?? []).includes('extensions.portal_open');
}

type T = ReturnType<typeof useT>;

/** What happens to a call at this extension, in words. Nothing special returns an empty list. */
function handling(row: Row, t: T): string[] {
  const out: string[] = [];
  if (row.dnd === true) {
    out.push(t('label.do_not_disturb'));
  }
  const forwards: Array<[string, string | undefined]> = [
    ['handling.always', row.fwd_always],
    ['handling.busy', row.fwd_busy],
    ['handling.noanswer', row.fwd_noanswer],
    ['handling.unavailable', row.fwd_unavailable],
  ];
  for (const [key, to] of forwards) {
    if (to?.trim()) {
      out.push(t(key, { to: to.trim() }));
    }
  }
  if (row.fmfm_enabled === true && row.fmfm_list) {
    out.push(t('handling.follow', { to: row.fmfm_list }));
  }
  if (row.call_waiting === false) {
    out.push(t('handling.no_waiting'));
  }
  return out;
}

function voicemail(row: Row, t: T): { text: string; warn: boolean } {
  if (row.vm_enabled === false) {
    return { text: t('badge.off'), warn: false };
  }
  const mode = (row.vm_email_mode ?? 'off').toLowerCase();
  if (mode !== 'notify' && mode !== 'attach') {
    return { text: t('badge.on'), warn: false };
  }
  const missing = (row.email ?? '').trim() === '';
  return { text: t(missing ? 'vm.no_email' : mode === 'attach' ? 'vm.attach' : 'vm.notify'), warn: missing };
}

type Props = { tenant?: Tenant | null; user?: AuthUser | null };

export function ExtensionsPage({ tenant = null, user = null }: Props) {
  const t = useT('extensions');
  const toast = useToast();
  const path = useRecordPath(routePath);
  const portalAllowed = canOpenPortal(user);
  const [portalBusyId, setPortalBusyId] = useState<string | null>(null);

  // Older links opened an extension with "?edit=".
  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('edit');
    if (id) {
      openPath(`${routePath}/${encodeURIComponent(id)}`, 'replace');
    }
  }, []);

  async function openWebPortal(row: Row): Promise<void> {
    if (!portalAllowed || portalBusyId !== null) {
      return;
    }
    setPortalBusyId(row.id);
    try {
      const res = await api('POST', `/api/v1/extensions/${row.id}/portal-open`, {});
      if (!res.ok) {
        toast.error(apiMessage(res, t('toast.portal_open_failed'), t));
        return;
      }
      const path = typeof res.data.open_path === 'string' ? res.data.open_path : '';
      if (path === '') {
        toast.error(t('toast.portal_open_failed'));
        return;
      }
      const win = window.open(path, '_blank');
      if (!win) {
        toast.error(t('toast.portal_popup_blocked'));
        return;
      }
      try {
        win.opener = null;
      } catch {
        /* ignore */
      }
    } finally {
      setPortalBusyId(null);
    }
  }

  function portalButton(row: Row): ReactNode {
    return portalAllowed && row.has_portal_user ? (
      <Button disabled={portalBusyId !== null} busy={portalBusyId === row.id} onClick={() => void openWebPortal(row)} title={t('action.web_portal_help')}>
        {t('action.web_portal')}
      </Button>
    ) : null;
  }

  return path.kind === 'list' ? (
    <ExtensionList tenant={tenant} portalButton={portalButton} />
  ) : (
    <ExtensionRecord key={path.kind === 'record' ? path.id : 'new'} id={path.kind === 'record' ? path.id : ''} portalButton={portalButton} />
  );
}

function ExtensionList({ tenant, portalButton }: { tenant: Tenant | null; portalButton: (row: Row) => ReactNode }) {
  const t = useT('extensions');
  const toast = useToast();
  const [rows, setRows] = useState<Row[]>([]);
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [pageCount, setPageCount] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [nextNumber, setNextNumber] = useState('1001');
  const [selected, setSelected] = useState<string[]>([]);
  const [confirm, setConfirm] = useState<{ ids: string[]; number?: string } | null>(null);
  const [pageError, setPageError] = useState<string | null>(null);
  const [modalError, setModalError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [showExpress, setShowExpress] = useState(false);
  const [expressStart, setExpressStart] = useState('1001');
  const [expressEnd, setExpressEnd] = useState('1005');
  const [expressPrefix, setExpressPrefix] = useState('User');
  const [expressVm, setExpressVm] = useState(true);
  const [expressPin, setExpressPin] = useState('{number}');
  const [expressSip, setExpressSip] = useState('');
  const [expressSipSameUser, setExpressSipSameUser] = useState(false);
  const [expressVmEmail, setExpressVmEmail] = useState('off');
  const [expressAttachFormat, setExpressAttachFormat] = useState('wav');
  const [seats, setSeats] = useState<Seats | null>(null);
  const loadGen = useRef(0);
  const tenantId = tenant?.id ?? '';

  function applyList(data: Record<string, unknown>): void {
    setPageError(null);
    setRows(Array.isArray(data.extensions) ? (data.extensions as Row[]) : []);
    setTotal(typeof data.total === 'number' ? data.total : 0);
    setPageCount(typeof data.page_count === 'number' ? Math.max(1, data.page_count) : 1);
    if (typeof data.next_number === 'string' && data.next_number !== '') {
      setNextNumber(data.next_number);
    }
    const nextSeats = data.seats as Seats | undefined;
    if (nextSeats && typeof nextSeats.remaining === 'number') {
      setSeats(nextSeats);
    }
  }

  async function fetchList(): Promise<{ ok: boolean; status: number; data: Record<string, unknown> }> {
    const params = new URLSearchParams({ page: String(page), per_page: String(perPage) });
    if (query !== '') {
      params.set('q', query);
    }
    let res = await api('GET', '/api/v1/extensions?' + params.toString());
    if (res.status === 409 && tenantId !== '') {
      await new Promise((resolve) => window.setTimeout(resolve, 200));
      res = await api('GET', '/api/v1/extensions?' + params.toString());
    }
    return res;
  }

  async function reload(): Promise<void> {
    const gen = ++loadGen.current;
    if (tenantId === '') {
      setLoading(false);
      setRows([]);
      setTotal(0);
      setPageError(t('error.tenant'));
      return;
    }
    setLoading(true);
    const res = await fetchList();
    if (gen !== loadGen.current) {
      return;
    }
    setLoading(false);
    if (!res.ok) {
      setPageError(res.status === 409 ? t('error.tenant') : t('error.load'));
      return;
    }
    applyList(res.data);
    setSelected([]);
  }

  useEffect(() => {
    void reload();
    return () => {
      loadGen.current += 1;
    };
    // reload reads page / perPage / query / tenantId
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, perPage, query, tenantId]);

  // Feature codes (*72 toggle / *78) change forwarding and DND from a phone. Refresh so the list stays live.
  useEffect(() => {
    const tick = window.setInterval(() => {
      if (document.visibilityState !== 'visible' || tenantId === '') {
        return;
      }
      const gen = loadGen.current;
      void fetchList().then((res) => {
        if (gen === loadGen.current && res.ok) {
          applyList(res.data);
        }
      });
    }, 5000);
    return () => window.clearInterval(tick);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, perPage, query, tenantId]);

  async function onExpress(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (busy) {
      return;
    }
    setBusy(true);
    setModalError(null);
    const res = await api('POST', '/api/v1/extensions/bulk', {
      start: Number(expressStart),
      end: Number(expressEnd),
      name_prefix: expressPrefix,
      vm_enabled: expressVm,
      vm_pin: expressVm ? expressPin : '',
      vm_email_mode: expressVm ? expressVmEmail : 'off',
      vm_attach_format: expressVm && expressVmEmail === 'attach' ? expressAttachFormat : 'wav',
      sip_secret: expressSip.trim(),
      sip_same_as_user_password: expressSipSameUser,
    });
    if (!res.ok) {
      setBusy(false);
      setModalError(apiMessage(res, t('error.range'), t));
      return;
    }
    const created = Array.isArray(res.data.extensions) ? (res.data.extensions as Row[]) : [];
    const applyRes = await api('POST', '/api/v1/asterisk/apply', {});
    setBusy(false);
    setShowExpress(false);
    setModalError(null);
    toast.success(t('toast.created_n', { n: Number(res.data.count ?? created.length) }));
    if (!applyRes.ok) {
      toast.error(t('error.apply_after_range'));
    }
    notifyApplyStateChanged();
    await reload();
  }

  async function remove(): Promise<void> {
    if (confirm === null) {
      return;
    }
    const one = confirm.number !== undefined;
    const res = one
      ? await api('DELETE', `/api/v1/extensions/${confirm.ids[0]}`)
      : await api('POST', '/api/v1/extensions/bulk-delete', { ids: confirm.ids });
    setConfirm(null);
    if (!res.ok) {
      toast.error(apiMessage(res, t(one ? 'error.delete' : 'error.deleteMany'), t));
      return;
    }
    toast.success(one ? t('toast.extension_deleted') : t('toast.deleted_n', { n: Number(res.data.deleted ?? confirm.ids.length) }));
    notifyApplyStateChanged();
    await reload();
  }

  const remaining = seats?.remaining ?? Math.max(0, (tenant?.max_extensions ?? 20) - total);
  const seatMax = seats?.max ?? tenant?.max_extensions ?? 20;
  const rangeSize = Math.max(0, Number(expressEnd) - Number(expressStart) + 1);
  const rangeOk = Number.isFinite(rangeSize) && rangeSize >= 1;

  function openExpress(): void {
    const next = nextFreeRange(nextNumber, remaining);
    setExpressStart(next.start);
    setExpressEnd(next.end);
    setExpressVm(true);
    setExpressPin('{number}');
    setExpressSip('');
    setExpressSipSameUser(false);
    setExpressVmEmail('off');
    setExpressAttachFormat('wav');
    setModalError(remaining === 0 ? t('error.no_seats') : null);
    setShowExpress(true);
  }

  function sample(template: string): ReactNode {
    const numbers = expressEnd === expressStart ? [expressStart] : [expressStart, expressEnd];
    return numbers.map((number, index) => (
      <span key={number}>
        {index > 0 ? ', ' : ''}
        {number} → <code>{expandPinTemplate(template || '{number}', number)}</code>
      </span>
    ));
  }

  const open = (row: Row): void => openPath(`${routePath}/${row.id}`);
  const columns: DataColumn<Row>[] = [
    {
      key: 'pick',
      label: t('aria-label.select_all_on_this_page'),
      className: 'ax-col-check',
      head: (
        <input
          type="checkbox"
          checked={rows.length > 0 && selected.length === rows.length}
          onChange={(event) => setSelected(event.target.checked ? rows.map((row) => row.id) : [])}
          aria-label={t('aria-label.select_all_on_this_page')}
        />
      ),
      render: (row) => (
        <input
          type="checkbox"
          checked={selected.includes(row.id)}
          onChange={(event) => setSelected((now) => (event.target.checked ? [...now, row.id] : now.filter((id) => id !== row.id)))}
          aria-label={t('aria.select_row', { number: row.number })}
        />
      ),
    },
    { key: 'number', label: t('label.number'), className: 'is-num', render: (row) => <strong>{row.number}</strong> },
    {
      key: 'name',
      label: t('col.name'),
      render: (row) => (
        <>
          <button type="button" className="ax-linkbtn ax-view-ok" onClick={() => open(row)}>
            {row.display_name || row.number}
          </button>
          {row.email ? <div className="ax-cell-sub">{row.email}</div> : null}
        </>
      ),
    },
    {
      key: 'phone',
      label: t('col.phone'),
      className: 'is-tight',
      help: t('page.title_2'),
      render: (row) => <span title={t(isVirtual(row) ? 'title.virtual_phone' : 'title.sip_phone')}>{t(isVirtual(row) ? 'phone.virtual' : 'phone.sip')}</span>,
    },
    {
      key: 'voicemail',
      label: t('label.voicemail'),
      help: t('help.col_voicemail'),
      render: (row) => {
        const state = voicemail(row, t);
        return state.warn ? <span className="ax-status is-warn">{state.text}</span> : state.text;
      },
    },
    {
      key: 'handling',
      label: t('col.handling'),
      help: t('help.col_handling'),
      render: (row) => {
        const list = handling(row, t);
        return list.length === 0 ? (
          <span className="ax-cell-sub">{t('handling.normal')}</span>
        ) : (
          <span className={row.dnd === true ? 'ax-status is-warn' : undefined}>{list.join(', ')}</span>
        );
      },
    },
    {
      key: 'actions',
      label: t('col.actions'),
      hideLabel: true,
      align: 'end',
      render: (row) => (
        <div className="ax-row-actions">
          {portalButton(row)}
          <Button viewOk onClick={() => open(row)}>
            {t('action.edit')}
          </Button>
          <Button variant="danger" onClick={() => setConfirm({ ids: [row.id], number: row.number })}>
            {t('action.delete')}
          </Button>
        </div>
      ),
    },
  ];

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      actions={
        <>
          <Button onClick={openExpress}>{t('action.express')}</Button>
          <Button variant="primary" onClick={() => openPath(`${routePath}/new`)}>
            {t('action.add')}
          </Button>
        </>
      }
    >
      <FilterBar
        search={
          <SearchBox
            label={t('placeholder.number_name_or_email')}
            value={query}
            onSearch={(next) => {
              setQuery(next.trim());
              setPage(1);
            }}
          />
        }
        count={seats ? t('count.seats', { used: seats.used, max: seats.max }) : undefined}
      />
      <DataTable
        label={t('page.title')}
        columns={columns}
        rows={rows}
        rowKey={(row) => row.id}
        loading={loading}
        error={pageError}
        onRetry={() => void reload()}
        empty={<p>{t(query === '' ? 'empty.none' : 'empty.filter')}</p>}
        tools={
          selected.length > 0 ? (
            <div className="ax-bulkbar">
              <span>{t('count.selected', { n: selected.length })}</span>
              <Button variant="danger" onClick={() => setConfirm({ ids: selected })}>
                {t('action.delete_selected')}
              </Button>
            </div>
          ) : undefined
        }
        page={page}
        pageCount={pageCount}
        total={total}
        perPage={perPage}
        onPage={setPage}
        onPerPage={(size) => {
          setPerPage(size);
          setPage(1);
        }}
      />

      {showExpress ? (
        <Modal
          title={t('page.title_9')}
          hint={t('modal.express_hint')}
          onClose={() => {
            if (!busy) {
              setShowExpress(false);
            }
          }}
          footer={
            <>
              <Button variant="secondary" disabled={busy} onClick={() => setShowExpress(false)}>
                {t('action.cancel')}
              </Button>
              <Button type="submit" form="ax-ext-express" variant="primary" busy={busy} disabled={remaining === 0}>
                {t('action.create_range')}
              </Button>
            </>
          }
        >
          <form id="ax-ext-express" onSubmit={(e) => void onExpress(e)}>
            {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
            <Fields compact>
              <Field name="start" label={t('label.start')} help={t('help.express_start')}>
                <input
                  value={expressStart}
                  onChange={(e) => setExpressStart(e.target.value)}
                  required
                  inputMode="numeric"
                  disabled={busy}
                />
              </Field>
              <Field name="end" label={t('label.end')} help={t('help.express_end')}>
                <input
                  value={expressEnd}
                  onChange={(e) => setExpressEnd(e.target.value)}
                  required
                  inputMode="numeric"
                  disabled={busy}
                />
              </Field>
              <Field name="name_prefix" label={t('label.name_prefix')} help={t('help.display_name_becomes_prefix_1001')}>
                <input value={expressPrefix} onChange={(e) => setExpressPrefix(e.target.value)} disabled={busy} />
              </Field>
              <Field name="express_sip" label={t('label.sip_password')} help={t('help.express_sip_random')}>
                <input
                  value={expressSip}
                  onChange={(e) => setExpressSip(e.target.value)}
                  placeholder={t('placeholder.sip_random')}
                  disabled={busy}
                  autoComplete="off"
                />
              </Field>
              <Field name="express_sip_same_user" label={t('label.sip_same_as_user')} help={t('help.express_sip_same_user')}>
                <Toggle
                  checked={expressSipSameUser}
                  onChange={setExpressSipSameUser}
                  disabled={busy}
                />
              </Field>
              <Field name="express_vm" label={t('label.voicemail')} help={t('help.enable_voicemail_for_every_extension_in_this_ran')}>
                <Toggle
                  checked={expressVm}
                  onChange={setExpressVm}
                  disabled={busy}
                />
              </Field>
              {expressVm ? (
                <>
                  <Field name="express_pin" label={t('label.voicemail_pin')} help={t('help.pin_template')}>
                    <input
                      value={expressPin}
                      onChange={(e) => setExpressPin(e.target.value)}
                      placeholder="{number}"
                      disabled={busy}
                    />
                  </Field>
                  <Field
                    name="express_vm_email"
                    label={t('label.voicemail_to_email')}
                    help={t('help.applied_to_every_extension_in_the_range_notifica')}
                  >
                    <select
                      value={expressVmEmail}
                      onChange={(e) => setExpressVmEmail(e.target.value)}
                      disabled={busy}
                    >
                      <option value="off">{t('option.off')}</option>
                      <option value="notify">{t('option.notify')}</option>
                      <option value="attach">{t('option.attach')}</option>
                    </select>
                  </Field>
                  {expressVmEmail === 'attach' ? (
                    <Field
                      name="express_attach_format"
                      label={t('label.attach_format')}
                      help={t('help.audio_format_for_the_email_attachment')}
                    >
                      <select
                        value={expressAttachFormat}
                        onChange={(e) => setExpressAttachFormat(e.target.value)}
                        disabled={busy}
                      >
                        <option value="wav">WAV</option>
                        <option value="mp3">MP3</option>
                      </select>
                    </Field>
                  ) : null}
                </>
              ) : null}
            </Fields>
            <ul className="ext-preview">
              <li>{rangeSize === 1 ? t('lede.will_create_one', { left: remaining, max: seatMax }) : t('lede.will_create', { n: rangeOk ? rangeSize : 0, left: remaining, max: seatMax })}</li>
              <li>
                {expressSip.trim() === '' ? (
                  t(expressSipSameUser ? 'help.express_sip_preview_shared_random' : 'help.express_sip_preview_random')
                ) : (
                  <>
                    {t('help.express_sip_preview')}: {sample(expressSip)}
                    {expressSipSameUser ? ` (${t('help.express_sip_preview_same_user')})` : null}
                  </>
                )}
              </li>
              {expressVm ? (
                <li>
                  {t('lede.pin_preview')} {sample(expressPin)}
                </li>
              ) : null}
            </ul>
          </form>
        </Modal>
      ) : null}

      {confirm ? (
        <Confirm
          title={confirm.number === undefined ? t('confirm.delete_n', { n: confirm.ids.length }) : t('confirm.delete_one', { number: confirm.number })}
          body={t(confirm.number === undefined ? 'body.each_selected_number_its_sip_endpoint_and_linked' : 'body.the_sip_endpoint_and_linked_user_are_removed_tog')}
          confirmLabel={t(confirm.number === undefined ? 'action.delete_selected' : 'action.delete')}
          danger
          onCancel={() => setConfirm(null)}
          onConfirm={() => void remove()}
        />
      ) : null}
    </Page>
  );
}
