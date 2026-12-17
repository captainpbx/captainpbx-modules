import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, Modal, Page, Table, Tabs, Toggle, useToast, usePageLoading } from '@captaincore/ui';
import './outbound.css';

type Pattern = { match: string; prepend: string; prefix_remove: string; strip: number; match_cid?: string };
type Trunk = { id: string; name: string; enabled: boolean; direction: string };
type AlertVar = { key: string; label: string; example: string; help: string };
type Row = {
  id: string;
  name: string;
  priority: number;
  emergency: boolean;
  enabled: boolean;
  outbound_cid: string;
  cid_mode: string;
  record: string;
  notify_email_enabled: boolean;
  notify_email: string;
  notify_excess: boolean;
  notify_in_app: boolean;
  notify_email_subject: string;
  notify_email_body: string;
  patterns: Pattern[];
  trunk_ids: string[];
};
type Form = Omit<Row, 'id' | 'priority'> & { priority: string };

const FORM_TABS = [
  { id: 'basics', label: 'Basics' },
  { id: 'patterns', label: 'Patterns' },
  { id: 'trunks', label: 'Trunks' },
  { id: 'callerid', label: 'Caller ID' },
  { id: 'alerts', label: 'Alerts' },
  { id: 'email', label: 'Email template' },
];

const DEFAULT_EMAIL_SUBJECT = '[{{system_name}}] Outbound excess use — {{route_name}}';
const DEFAULT_EMAIL_BODY = `Outbound excess use was detected.

Tenant: {{tenant_name}} ({{tenant_slug}})
Route: {{route_name}}
Dialed: {{dialed}}
Caller: {{caller_id}} (extension {{extension}})
Reason: {{reason_label}}
Last dial status: {{dial_status}}
Trunks tried: {{trunks_tried}}
When: {{occurred_at}}

This alert fires when a call matches this route but cannot complete because every trunk
in the failover list returned CHANUNAVAIL or CONGESTION (peer down, trunk full, or
carrier congestion).`;

const PRESETS = [
  {
    id: 'emergency' as const,
    title: 'Emergency',
    summary: '911 / 112 first',
    detail: 'Matches emergency numbers and puts this route at priority 1 so it always wins before local or long-distance routes.',
  },
  {
    id: 'local' as const,
    title: 'Outside line (dial 9)',
    summary: '9 + local number',
    detail: 'Users dial 9 then a 7-digit local number (e.g. 95551212). CaptainPBX strips the leading 9 before sending the call to the trunk.',
  },
  {
    id: 'e164' as const,
    title: 'International (E.164)',
    summary: 'Numbers starting with +',
    detail: 'Matches full international numbers such as +15551234567. No access digit — the dialed + number is sent as-is.',
  },
];

const EMPTY: Form = {
  name: '',
  priority: '100',
  emergency: false,
  enabled: true,
  outbound_cid: '',
  cid_mode: 'keep_extension',
  record: 'inherit',
  notify_email_enabled: false,
  notify_email: '',
  notify_excess: false,
  notify_in_app: true,
  notify_email_subject: DEFAULT_EMAIL_SUBJECT,
  notify_email_body: DEFAULT_EMAIL_BODY,
  patterns: [{ match: '9NXXXXXX', prepend: '', prefix_remove: '9', strip: 0 }],
  trunk_ids: [],
};

export const routePath = '/outbound';

export function OutboundPage() {
  const t = useT('outbound');
  const tCore = useT('core');
  const toast = useToast();
  const [rows, setRows] = useState<Row[]>([]);
  const [trunks, setTrunks] = useState<Trunk[]>([]);
  const [alertVars, setAlertVars] = useState<AlertVar[]>([]);
  const [editing, setEditing] = useState<Row | null | undefined>(undefined);
  const [form, setForm] = useState<Form>(EMPTY);
  const [tab, setTab] = useState('basics');
  const [error, setError] = useState('');
  const [emailPreview, setEmailPreview] = useState<{ subject: string; body: string } | null>(null);

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/outbound-routes');
    if (!res.ok) {
      setError('Unable to load outbound routes');
      return;
    }
    setRows(Array.isArray(res.data.routes) ? (res.data.routes as Row[]) : []);
    setTrunks(Array.isArray(res.data.trunks) ? (res.data.trunks as Trunk[]) : []);
    setAlertVars(Array.isArray(res.data.alert_variables) ? (res.data.alert_variables as AlertVar[]) : []);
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
    setTab('basics');
    setEmailPreview(null);
    setForm(
      row
        ? {
            ...EMPTY,
            ...row,
            priority: String(row.priority),
            notify_email_enabled: !!row.notify_email_enabled,
            notify_email: row.notify_email ?? '',
            notify_excess: !!row.notify_excess,
            notify_in_app: row.notify_in_app !== false,
            notify_email_subject: row.notify_email_subject?.trim() || DEFAULT_EMAIL_SUBJECT,
            notify_email_body: row.notify_email_body?.trim() || DEFAULT_EMAIL_BODY,
            patterns: row.patterns.map((p) => ({ ...p })),
          }
        : { ...EMPTY, patterns: EMPTY.patterns.map((p) => ({ ...p })) },
    );
  }

  function insertEmailVar(key: string): void {
    setForm((old) => ({
      ...old,
      notify_email_body: `${old.notify_email_body}${old.notify_email_body.endsWith('\n') || old.notify_email_body === '' ? '' : ' '}{{${key}}}`,
    }));
  }

  async function previewEmail(): Promise<void> {
    const res = await api('POST', '/api/v1/outbound-routes/alert-preview', {
      notify_email_subject: form.notify_email_subject,
      notify_email_body: form.notify_email_body,
    });
    if (!res.ok) {
      toast.error(t('toast.could_not_preview_email'));
      return;
    }
    const preview = res.data.preview as { subject: string; body: string } | undefined;
    if (preview) {
      setEmailPreview({ subject: preview.subject, body: preview.body });
    }
  }

  function patchPattern(index: number, patch: Partial<Pattern>): void {
    setForm((old) => ({
      ...old,
      patterns: old.patterns.map((row, i) => (i === index ? { ...row, ...patch } : row)),
    }));
  }

  function preset(kind: 'emergency' | 'local' | 'e164'): void {
    const map = {
      emergency: {
        name: 'Emergency',
        priority: '1',
        emergency: true,
        patterns: [
          { match: '911', prepend: '', prefix_remove: '', strip: 0 },
          { match: '112', prepend: '', prefix_remove: '', strip: 0 },
        ],
      },
      local: {
        name: 'Outside line (dial 9)',
        priority: '20',
        emergency: false,
        patterns: [{ match: '9NXXXXXX', prepend: '', prefix_remove: '9', strip: 0 }],
      },
      e164: {
        name: 'International (E.164)',
        priority: '30',
        emergency: false,
        patterns: [{ match: '+!', prepend: '', prefix_remove: '', strip: 0 }],
      },
    };
    setForm((old) => ({ ...old, ...map[kind] }));
    setTab(kind === 'emergency' || kind === 'local' || kind === 'e164' ? 'patterns' : 'basics');
    toast.info(t('toast.template_applied_review_patterns_and_pick_trunks'));
  }

  async function save(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (form.notify_email_enabled && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.notify_email.trim())) {
      setError('Enter a valid alert email address, or turn email alerts off.');
      setTab('alerts');
      return;
    }
    const res = await api(
      editing ? 'PATCH' : 'POST',
      editing ? `/api/v1/outbound-routes/${editing.id}` : '/api/v1/outbound-routes',
      { ...form, priority: Number(form.priority) },
    );
    if (!res.ok) {
      setError(
        res.status === 422
          ? 'A route needs a valid pattern, at least one enabled outbound trunk, and a valid alert email if email alerts are on.'
          : 'Unable to save route',
      );
      return;
    }
    toast.success(editing ? 'Outbound route updated' : 'Outbound route created');
    notifyApplyStateChanged();
    setEditing(undefined);
    await reload();
  }

  async function move(index: number, delta: number): Promise<void> {
    const next = [...rows];
    const target = index + delta;
    if (target < 0 || target >= next.length) return;
    [next[index], next[target]] = [next[target], next[index]];
    setRows(next);
    if (!(await api('PUT', '/api/v1/outbound-routes/order', { ids: next.map((row) => row.id) })).ok) {
      await reload();
      return;
    }
    notifyApplyStateChanged();
  }

  async function remove(row: Row): Promise<void> {
    if (!(await askFirst(`Delete outbound route ${row.name}?`))) return;
    if ((await api('DELETE', `/api/v1/outbound-routes/${row.id}`, {})).ok) {
      toast.success(t('toast.outbound_route_deleted'));
      notifyApplyStateChanged();
      await reload();
    }
  }

  function toggleTrunk(id: string): void {
    setForm((old) => ({
      ...old,
      trunk_ids: old.trunk_ids.includes(id) ? old.trunk_ids.filter((v) => v !== id) : [...old.trunk_ids, id],
    }));
  }

  const usableTrunks = trunks.filter((trunk) => ['both', 'outbound'].includes(trunk.direction));
  const anyTrunkOff = form.trunk_ids.some((id) => usableTrunks.find((trunk) => trunk.id === id)?.enabled === false);

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <>
          <Button variant="primary" onClick={() => open()}>
            Add outbound route
          </Button>
        </>
      }
    >
      {error && editing === undefined ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState
          title={t('page.title_2')}
          action={
            <Button variant="primary" onClick={() => open()}>
              Add outbound route
            </Button>
          }
        >
          Create a route with dial patterns and at least one trunk. Templates cover emergency, dial-9 local, and E.164.
        </EmptyState>
      ) : (
        <div className="outbound-card">
          <Table>
            <thead>
              <tr>
                <th>Order</th>
                <th>Route</th>
                <th>Patterns</th>
                <th>Trunks</th>
                <th>Alerts</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((row, i) => (
                <tr key={row.id}>
                  <td>
                    <div className="outbound-order">
                      <Button variant="secondary" disabled={i === 0} onClick={() => void move(i, -1)}>
                        ↑
                      </Button>
                      <Button variant="secondary" disabled={i === rows.length - 1} onClick={() => void move(i, 1)}>
                        ↓
                      </Button>
                    </div>
                  </td>
                  <td>
                    <CellTitle>{row.name}</CellTitle>
                    <CellSub>Priority {row.priority}</CellSub>
                    {row.emergency ? <Badge tone="warn">Emergency</Badge> : null}
                  </td>
                  <td>{row.patterns.map((p) => p.match).join(', ')}</td>
                  <td>{row.trunk_ids.map((id) => trunks.find((t) => t.id === id)?.name ?? id.slice(-6)).join(' → ') || '—'}</td>
                  <td>
                    {row.notify_excess || row.notify_email_enabled ? (
                      <CellSub>
                        {row.notify_excess ? 'Excess' : null}
                        {row.notify_excess && row.notify_email_enabled ? ' · ' : null}
                        {row.notify_email_enabled ? 'Email' : null}
                      </CellSub>
                    ) : (
                      <CellSub>—</CellSub>
                    )}
                  </td>
                  <td>
                    <span className={`ax-status is-${row.enabled ? 'ok' : 'off'}`}>{t(row.enabled ? 'status.on' : 'status.off')}</span>
                  </td>
                  <td className="is-end">
                    <Button variant="secondary" onClick={() => open(row)}>
                      Edit
                    </Button>
                    <Button variant="danger" onClick={() => void remove(row)}>
                      Delete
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
          title={editing ? `Edit ${editing.name}` : 'New outbound route'}
          hint="Use Basics for identity, Patterns for what users dial, Trunks for failover, then optional Caller ID and Alerts."
          onClose={() => setEditing(undefined)}
        >
          <form onSubmit={save} className="outbound-form">
            {error ? <Alert tone="danger">{error}</Alert> : null}
            <Tabs tabs={FORM_TABS} current={tab} onChange={setTab} />

            {tab === 'basics' ? (
              <>
                <p className="outbound-lede">Name the route and optionally start from a template. Templates only fill name, priority, and patterns — you still choose trunks.</p>
                <div className="outbound-presets">
                  <strong className="outbound-presets-title">Start from a template</strong>
                  <p className="outbound-hint">Optional. Click one to fill common dial patterns; edit anything afterward.</p>
                  <div className="outbound-preset-grid">
                    {PRESETS.map((item) => (
                      <button key={item.id} type="button" className="outbound-preset" onClick={() => preset(item.id)}>
                        <strong>{item.title}</strong>
                        <span>{item.summary}</span>
                        <small>{item.detail}</small>
                      </button>
                    ))}
                  </div>
                </div>
                <Fields compact>
                  <Field name="name" label={t('label.name')} help={t('help.label_in_the_outbound_list_e_g_emergency_outside')}>
                    <input required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
                  </Field>
                  <Field
                    name="priority"
                    label={t('label.priority')}
                    help={t('help.lower_numbers_are_tried_first_emergency_should_s')}
                  >
                    <input
                      type="number"
                      min={1}
                      value={form.priority}
                      onChange={(e) => setForm({ ...form, priority: e.target.value })}
                    />
                  </Field>
                  <Field name="enabled" label={t('label.status')} help={t('help.disabled_routes_are_skipped_during_dialplan_matc')}>
                    <Toggle checked={form.enabled} onChange={(next) => setForm({ ...form, enabled: next })} />
                  </Field>
                  <Field
                    name="emergency"
                    label={t('label.emergency_route')}
                    help={t('help.marks_life_safety_traffic_keep_highest_priority_')}
                  >
                    <Toggle checked={form.emergency} onChange={(next) => setForm({ ...form, emergency: next })} />
                  </Field>
                </Fields>
              </>
            ) : null}

            {tab === 'patterns' ? (
              <section className="outbound-section">
                <div className="outbound-section-head">
                  <div>
                    <strong>Dial patterns</strong>
                    <p>
                      Match what the extension dials. Prepend adds digits before the trunk; Remove prefix strips an access
                      digit (like 9); Strip removes N leading digits after the match.
                    </p>
                  </div>
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() =>
                      setForm({
                        ...form,
                        patterns: [...form.patterns, { match: '', prepend: '', prefix_remove: '', strip: 0 }],
                      })
                    }
                  >
                    Add pattern
                  </Button>
                </div>
                {form.patterns.length === 0 ? <Alert tone="warning">Add at least one pattern before saving.</Alert> : null}
                {form.patterns.map((pattern, i) => (
                  <div className="outbound-pattern" key={i}>
                    <Field name={`match-${i}`} label={t('label.match')} help={t('help.asterisk_style_pattern_e_g_9nxxxxxx_911_or')}>
                      <input value={pattern.match} onChange={(e) => patchPattern(i, { match: e.target.value })} />
                    </Field>
                    <Field name={`prepend-${i}`} label={t('label.prepend')} help={t('help.digits_added_in_front_before_sending_to_the_trun')}>
                      <input value={pattern.prepend} onChange={(e) => patchPattern(i, { prepend: e.target.value })} />
                    </Field>
                    <Field
                      name={`prefix-${i}`}
                      label={t('label.remove_prefix')}
                      help={t('help.exact_prefix_to_strip_e_g_the_access_digit_9')}
                    >
                      <input
                        value={pattern.prefix_remove}
                        onChange={(e) => patchPattern(i, { prefix_remove: e.target.value })}
                      />
                    </Field>
                    <Field name={`cid-${i}`} label={t('label.match_cid')} help={t('help.match_cid')}>
                      <input
                        value={pattern.match_cid ?? ''}
                        placeholder={t('placeholder.match_cid')}
                        onChange={(e) => patchPattern(i, { match_cid: e.target.value })}
                      />
                    </Field>
                    <Field name={`strip-${i}`} label={t('label.strip')} help={t('help.number_of_leading_digits_to_remove_after_matchin')}>
                      <input
                        type="number"
                        min={0}
                        value={pattern.strip}
                        onChange={(e) => patchPattern(i, { strip: Number(e.target.value) })}
                      />
                    </Field>
                    <Button
                      type="button"
                      variant="danger"
                      onClick={() => setForm({ ...form, patterns: form.patterns.filter((_, n) => n !== i) })}
                    >
                      Remove
                    </Button>
                  </div>
                ))}
              </section>
            ) : null}

            {tab === 'trunks' ? (
              <section className="outbound-section">
                <strong>Trunk failover order</strong>
                <p className="outbound-hint">
                  Select trunks in the order to try. The first reachable trunk carries the call; later ones are failover
                  when the previous returns CHANUNAVAIL or CONGESTION.
                </p>
                <div className="outbound-trunks">
                  {usableTrunks.length === 0 ? (
                    <Alert tone="warning">No outbound trunks yet. Create a trunk first.</Alert>
                  ) : (
                    usableTrunks.map((trunk) => (
                      <label key={trunk.id} className={form.trunk_ids.includes(trunk.id) ? 'is-on' : undefined}>
                        <input
                          type="checkbox"
                          checked={form.trunk_ids.includes(trunk.id)}
                          onChange={() => toggleTrunk(trunk.id)}
                        />
                        <span>{trunk.name}</span>
                        {trunk.enabled ? null : <Badge tone="muted">Off</Badge>}
                        <small>#{form.trunk_ids.indexOf(trunk.id) + 1 || '—'}</small>
                      </label>
                    ))
                  )}
                </div>
                {anyTrunkOff ? (
                  <Alert tone="info">Calls skip trunks that are off. Switch them on in Trunks when you are ready.</Alert>
                ) : null}
              </section>
            ) : null}

            {tab === 'callerid' ? (
              <Fields compact>
                <Field
                  name="cid_mode"
                  label={t('label.caller_id_policy')}
                  help={t('help.keep_the_extension_s_outbound_cid_use_the_trunk_')}
                >
                  <select value={form.cid_mode} onChange={(e) => setForm({ ...form, cid_mode: e.target.value })}>
                    <option value="keep_extension">Keep extension CID</option>
                    <option value="keep_trunk_default">Use trunk default</option>
                    <option value="force">Force route CID</option>
                  </select>
                </Field>
                <Field
                  name="outbound_cid"
                  label={t('label.forced_caller_id')}
                  help={t('help.used_only_when_caller_id_policy_is_force_route_c')}
                >
                  <input
                    value={form.outbound_cid}
                    onChange={(e) => setForm({ ...form, outbound_cid: e.target.value })}
                    disabled={form.cid_mode !== 'force'}
                  />
                </Field>
                <Field
                  name="record"
                  label={t('label.recording')}
                  help={t('help.override_outbound_recording_for_calls_that_match')}
                >
                  <select value={form.record} onChange={(e) => setForm({ ...form, record: e.target.value })}>
                    <option value="inherit">Inherit</option>
                    <option value="yes">Always</option>
                    <option value="no">Never</option>
                    <option value="ondemand">On demand</option>
                  </select>
                </Field>
              </Fields>
            ) : null}

            {tab === 'alerts' ? (
              <>
                <div className="outbound-define">
                  <strong>What counts as excess use</strong>
                  <p>
                    A call matched this route’s dial patterns, but <em>every</em> trunk in the failover list failed with{' '}
                    <code>CHANUNAVAIL</code> or <code>CONGESTION</code>. Common causes: trunk <code>max_channels</code> is
                    full, the SIP peer is down, or the carrier returned congestion. Soft thresholds (for example “80% full”)
                    and tenant license-cap blocks that happen before this route are not included in this alert yet.
                  </p>
                </div>
                <Fields compact>
                  <Field
                    name="notify_excess"
                    label={t('label.alert_on_excess_use')}
                    help={t('help.raise_alerts_when_this_route_exhausts_all_trunks')}
                  >
                    <Toggle
                      checked={form.notify_excess}
                      onChange={(next) => setForm({ ...form, notify_excess: next })}
                    />
                  </Field>
                  <Field
                    name="notify_in_app"
                    label={t('label.in_app_notification_bell')}
                    help={t('help.show_a_captain_notification_bell_alert_when_exces')}
                  >
                    <Toggle
                      checked={form.notify_in_app}
                      onChange={(next) => setForm({ ...form, notify_in_app: next })}
                      disabled={!form.notify_excess}
                    />
                  </Field>
                  <Field
                    name="notify_email_enabled"
                    label={t('label.email_alert')}
                    help={t('help.also_send_email_edit_the_message_under_the_email')}
                  >
                    <Toggle
                      checked={form.notify_email_enabled}
                      onChange={(next) => setForm({ ...form, notify_email_enabled: next })}
                      disabled={!form.notify_excess}
                    />
                  </Field>
                  <Field
                    name="notify_email"
                    label={t('label.alert_email')}
                    help={t('help.single_address_that_receives_excess_use_emails_f')}
                  >
                    <input
                      type="email"
                      value={form.notify_email}
                      onChange={(e) => setForm({ ...form, notify_email: e.target.value })}
                      disabled={!form.notify_excess || !form.notify_email_enabled}
                      placeholder="ops@example.com"
                    />
                  </Field>
                </Fields>
                {form.notify_excess && form.notify_email_enabled ? (
                  <p className="outbound-hint">
                    Customize subject and body on the <button type="button" className="outbound-linkish" onClick={() => setTab('email')}>Email template</button> tab.
                  </p>
                ) : null}
              </>
            ) : null}

            {tab === 'email' ? (
              <>
                <p className="outbound-lede">
                  Customize the excess-use email. Click a variable to insert <code>{'{{name}}'}</code> into the body.
                  Values come from the live call / channel when the alert fires.
                </p>
                {!form.notify_excess || !form.notify_email_enabled ? (
                  <Alert tone="info">Turn on excess-use alerts and email on the Alerts tab to send this template.</Alert>
                ) : null}
                <Fields compact>
                  <Field name="notify_email_subject" label={t('label.subject')} help="Supports {{variables}} the same as the body.">
                    <input
                      value={form.notify_email_subject}
                      onChange={(e) => setForm({ ...form, notify_email_subject: e.target.value })}
                    />
                  </Field>
                  <Field name="notify_email_body" label={t('label.body')} help={t('help.plain_text_insert_channel_variables_from_the_lis')}>
                    <textarea
                      rows={12}
                      value={form.notify_email_body}
                      onChange={(e) => setForm({ ...form, notify_email_body: e.target.value })}
                    />
                  </Field>
                </Fields>
                <div className="outbound-vars">
                  <strong>Channel / call variables</strong>
                  <div className="outbound-var-list">
                    {alertVars.map((item) => (
                      <button
                        key={item.key}
                        type="button"
                        className="outbound-var"
                        title={`${item.help} (example: ${item.example})`}
                        onClick={() => insertEmailVar(item.key)}
                      >
                        <code>{`{{${item.key}}}`}</code>
                        <span>{item.label}</span>
                      </button>
                    ))}
                  </div>
                </div>
                <div className="outbound-email-actions">
                  <Button type="button" variant="secondary" onClick={() => void previewEmail()}>
                    Preview with sample data
                  </Button>
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() =>
                      setForm({
                        ...form,
                        notify_email_subject: DEFAULT_EMAIL_SUBJECT,
                        notify_email_body: DEFAULT_EMAIL_BODY,
                      })
                    }
                  >
                    Reset to default
                  </Button>
                </div>
                {emailPreview ? (
                  <div className="outbound-preview">
                    <strong>Preview</strong>
                    <p className="outbound-preview-subject">{emailPreview.subject}</p>
                    <pre>{emailPreview.body}</pre>
                  </div>
                ) : null}
              </>
            ) : null}

            <div className="ax-form-foot">
              <Button type="button" variant="secondary" viewOk onClick={() => setEditing(undefined)}>
                Cancel
              </Button>
              <Button type="submit" variant="primary">{t('action.save_route')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
