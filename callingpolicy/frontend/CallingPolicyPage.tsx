import { useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  askFirst,
  Badge,
  Button,
  CellSub,
  CellTitle,
  DataTable,
  EmptyState,
  Field,
  Fields,
  Modal,
  Page,
  Toggle,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import './callingpolicy.css';

export const routePath = '/calling-policy';

type Deny = { match: string; label: string; sort_order: number };
type Dest = { type: string; id: string };

type Policy = {
  id: string;
  name: string;
  description: string;
  kind: 'internal' | 'outside';
  template_key: string;
  enabled: boolean;
  internal_mode: string;
  outbound_mode: 'none' | 'all' | 'selected' | string;
  destinations_mode: string;
  features_mode: string;
  pin_list_id: string;
  pin_scope: string;
  account_code_mode: string;
  account_code_list_id: string;
  business_hours_profile_id: string;
  closed_mode: string;
  deny_sound: string;
  internal_peer_policy_ids: string[];
  outbound_route_ids: string[];
  closed_outbound_route_ids: string[];
  pin_route_ids: string[];
  account_code_route_ids: string[];
  pattern_denies: Deny[];
  destinations: Dest[];
  feature_ids: string[];
  summary: string;
  member_count: number;
  members?: {
    extensions: Array<{ id: string; number: string; display_name: string }>;
    teams: Array<{ id: string; name: string }>;
  };
};

type Starter = {
  key: string;
  title: string;
  blurb: string;
  kind: string;
  more?: boolean;
};

type ExtOpt = {
  id: string;
  number: string;
  display_name: string;
  calling_outside_policy_id: string;
  calling_internal_policy_id: string;
  team_id?: string;
};

type TeamOpt = {
  id: string;
  name: string;
  calling_outside_policy_id: string;
  calling_internal_policy_id: string;
};

type Options = {
  routes: Array<{ id: string; name: string; emergency: boolean; enabled: boolean }>;
  destinations: Array<{ type: string; label: string; targets: Array<{ id: string; label: string }> }>;
  features: Array<{ id: string; label: string; default_digits: string }>;
  pin_lists: Array<{ id: string; name: string; pin_count: number }>;
  account_lists: Array<{ id: string; name: string; code_count: number }>;
  hours: Array<{ id: string; name: string }>;
  extensions: ExtOpt[];
  teams: TeamOpt[];
  starters: Starter[];
};

type Form = {
  name: string;
  description: string;
  enabled: boolean;
  kind: 'internal' | 'outside';
  outside: 'none' | 'some' | 'all';
  outbound_route_ids: string[];
  internal_mode: 'all' | 'same_policy' | 'same_team';
  extension_ids: string[];
  team_ids: string[];
  destinations_mode: string;
  features_mode: string;
  pin_list_id: string;
  pin_scope: string;
  account_code_mode: string;
  account_code_list_id: string;
  business_hours_profile_id: string;
  closed_mode: string;
  deny_sound: string;
  internal_peer_policy_ids: string[];
  closed_outbound_route_ids: string[];
  pin_route_ids: string[];
  account_code_route_ids: string[];
  pattern_denies: Deny[];
  destinations: Dest[];
  feature_ids: string[];
};

const EMPTY: Form = {
  name: '',
  description: '',
  enabled: true,
  kind: 'outside',
  outside: 'none',
  outbound_route_ids: [],
  internal_mode: 'all',
  extension_ids: [],
  team_ids: [],
  destinations_mode: 'all',
  features_mode: 'all',
  pin_list_id: '',
  pin_scope: 'none',
  account_code_mode: 'off',
  account_code_list_id: '',
  business_hours_profile_id: '',
  closed_mode: 'unchanged',
  deny_sound: '',
  internal_peer_policy_ids: [],
  closed_outbound_route_ids: [],
  pin_route_ids: [],
  account_code_route_ids: [],
  pattern_denies: [],
  destinations: [],
  feature_ids: [],
};

const WIZARD_STEPS = ['basics', 'rules', 'review'] as const;
type WizardStep = (typeof WIZARD_STEPS)[number];

function toggleId(list: string[], id: string): string[] {
  return list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
}

function outsideFromPolicy(row: Policy, allRouteIds: string[]): Form['outside'] {
  const mode = row.outbound_mode;
  if (mode === 'none') return 'none';
  if (mode === 'all') return 'all';
  if (mode === 'selected') return 'some';
  const ids = row.outbound_route_ids ?? [];
  if (ids.length === 0) return 'none';
  if (allRouteIds.length > 0 && allRouteIds.every((id) => ids.includes(id))) return 'all';
  return 'some';
}

function outboundModeFromForm(form: Form): 'none' | 'all' | 'selected' {
  if (form.kind === 'internal' || form.outside === 'none') return 'none';
  if (form.outside === 'all') return 'all';
  return 'selected';
}

function resolveRouteIds(form: Form, allRouteIds: string[]): string[] {
  if (form.kind === 'internal') return [];
  if (form.outside === 'none') return [];
  if (form.outside === 'all') return allRouteIds;
  return form.outbound_route_ids;
}

function memberLabel(row: Policy, noneLabel: string): string {
  const n = row.member_count ?? 0;
  if (n === 0) return noneLabel;
  const ext = row.members?.extensions?.length ?? 0;
  const teams = row.members?.teams?.length ?? 0;
  const bits: string[] = [];
  if (ext) bits.push(`${ext} phone${ext === 1 ? '' : 's'}`);
  if (teams) bits.push(`${teams} team${teams === 1 ? '' : 's'}`);
  return bits.join(' · ') || `${n} assigned`;
}

export function CallingPolicyPage() {
  const t = useT('callingpolicy');
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [rows, setRows] = useState<Policy[]>([]);
  const [options, setOptions] = useState<Options | null>(null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<string | null>(null);
  const [form, setForm] = useState<Form>(EMPTY);
  const [step, setStep] = useState<WizardStep>('basics');
  const [showAdvanced, setShowAdvanced] = useState(false);
  const [showMore, setShowMore] = useState(false);
  const [starterOpen, setStarterOpen] = useState(false);
  const [starterKey, setStarterKey] = useState('');
  const [starterName, setStarterName] = useState('');
  const [pinDraft, setPinDraft] = useState('');
  const [newPinListName, setNewPinListName] = useState('');
  const [saving, setSaving] = useState(false);

  const usableRoutes = useMemo(
    () => (options?.routes ?? []).filter((r) => r.enabled && !r.emergency),
    [options],
  );
  const allRouteIds = useMemo(() => usableRoutes.map((r) => r.id), [usableRoutes]);
  const homeStarters = useMemo(
    () => (options?.starters ?? []).filter((s) => !s.more),
    [options],
  );
  const moreStarters = useMemo(
    () => (options?.starters ?? []).filter((s) => s.more),
    [options],
  );

  const stepIndex = WIZARD_STEPS.indexOf(step);

  async function load() {
    setError('');
    try {
      const res = await api('GET', '/api/v1/calling-policy');
      if (!res.ok) {
        setError(t('error.load'));
        return;
      }
      setRows((res.data.policies as Policy[]) ?? []);
      setOptions((res.data.options as Options) ?? null);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void load();
  }, []);

  function openCreate(kind: 'internal' | 'outside' = 'outside') {
    setEditing(null);
    setForm({
      ...EMPTY,
      kind,
      outside: 'none',
      internal_mode: kind === 'internal' ? 'same_policy' : 'all',
    });
    setShowAdvanced(false);
    setStep('basics');
    setOpen(true);
  }

  function openEdit(row: Policy) {
    const routeIds = usableRoutes.map((r) => r.id);
    const mode = row.internal_mode;
    setEditing(row.id);
    setForm({
      name: row.name,
      description: row.description,
      enabled: row.enabled,
      kind: row.kind === 'internal' ? 'internal' : 'outside',
      outside: outsideFromPolicy(row, routeIds),
      outbound_route_ids: row.outbound_route_ids ?? [],
      internal_mode: mode === 'same_team' ? 'same_team' : mode === 'same_policy' ? 'same_policy' : 'all',
      extension_ids: [],
      team_ids: [],
      destinations_mode: row.destinations_mode,
      features_mode: row.features_mode,
      pin_list_id: row.pin_list_id,
      pin_scope: row.pin_scope,
      account_code_mode: row.account_code_mode,
      account_code_list_id: row.account_code_list_id,
      business_hours_profile_id: row.business_hours_profile_id,
      closed_mode: row.closed_mode,
      deny_sound: row.deny_sound,
      internal_peer_policy_ids: row.internal_peer_policy_ids ?? [],
      closed_outbound_route_ids: row.closed_outbound_route_ids ?? [],
      pin_route_ids: row.pin_route_ids ?? [],
      account_code_route_ids: row.account_code_route_ids ?? [],
      pattern_denies: row.pattern_denies ?? [],
      destinations: row.destinations ?? [],
      feature_ids: row.feature_ids ?? [],
    });
    setShowAdvanced(false);
    setStep('basics');
    setOpen(true);
  }

  function beginStarter(s: Starter) {
    setStarterKey(s.key);
    setStarterName(s.title);
    setStarterOpen(true);
  }

  async function saveStarter() {
    setSaving(true);
    const res = await api('POST', '/api/v1/calling-policy/from-starter', {
      starter: starterKey,
      name: starterName,
    });
    setSaving(false);
    if (!res.ok) {
      toast.error(t('toast.save_failed'));
      return;
    }
    toast.success(t('toast.saved_assign'));
    setStarterOpen(false);
    await load();
  }

  function canNext(): boolean {
    if (step === 'basics') {
      return form.name.trim() !== '';
    }
    if (step === 'rules' && form.kind === 'outside' && form.outside === 'some') {
      return form.outbound_route_ids.length > 0 || usableRoutes.length === 0;
    }
    return true;
  }

  function goNext() {
    if (step === 'basics' && form.name.trim() === '') {
      toast.error(t('wizard.need_name'));
      return;
    }
    if (step === 'rules' && form.kind === 'outside' && form.outside === 'some' && form.outbound_route_ids.length === 0 && usableRoutes.length > 0) {
      toast.error(t('wizard.need_routes'));
      return;
    }
    if (!canNext()) return;
    const i = WIZARD_STEPS.indexOf(step);
    if (i < WIZARD_STEPS.length - 1) setStep(WIZARD_STEPS[i + 1]);
  }

  function goBack() {
    const i = WIZARD_STEPS.indexOf(step);
    if (i > 0) setStep(WIZARD_STEPS[i - 1]);
  }

  async function save() {
    if (form.name.trim() === '') {
      setStep('basics');
      toast.error(t('wizard.need_name'));
      return;
    }
    setSaving(true);
    const payload = {
      name: form.name,
      description: form.description,
      enabled: form.enabled,
      kind: form.kind,
      internal_mode: form.kind === 'internal' ? form.internal_mode : 'all',
      outbound_mode: outboundModeFromForm(form),
      outbound_route_ids: resolveRouteIds(form, allRouteIds),
      destinations_mode: form.destinations_mode,
      features_mode: form.features_mode,
      pin_list_id: form.pin_list_id,
      pin_scope: form.pin_scope,
      account_code_mode: form.account_code_mode,
      account_code_list_id: form.account_code_list_id,
      business_hours_profile_id: form.business_hours_profile_id,
      closed_mode: form.closed_mode,
      deny_sound: form.deny_sound,
      internal_peer_policy_ids: form.internal_peer_policy_ids,
      closed_outbound_route_ids: form.closed_outbound_route_ids,
      pin_route_ids: form.pin_route_ids,
      account_code_route_ids: form.account_code_route_ids,
      pattern_denies: form.pattern_denies,
      destinations: form.destinations,
      feature_ids: form.feature_ids,
    };
    const res = await api(
      editing ? 'PATCH' : 'POST',
      editing ? `/api/v1/calling-policy/${editing}` : '/api/v1/calling-policy',
      payload,
    );
    if (!res.ok) {
      setSaving(false);
      toast.error(t('toast.save_failed'));
      return;
    }
    setSaving(false);
    toast.success(editing ? t('toast.saved') : t('toast.saved_assign'));
    setOpen(false);
    await load();
  }

  async function remove(id: string) {
    if (!(await askFirst(t('confirm.delete')))) return;
    const res = await api('DELETE', `/api/v1/calling-policy/${id}`);
    if (!res.ok) {
      toast.error(t('toast.delete_failed'));
      return;
    }
    toast.success(t('toast.deleted'));
    await load();
  }

  async function createPinList() {
    const name = newPinListName.trim();
    const pins = pinDraft
      .split(/[\n,]+/)
      .map((p) => p.trim())
      .filter(Boolean);
    const validPins = pins.filter((p) => /^[0-9]{3,12}$/.test(p));
    if (name === '') {
      toast.error(t('error.pin_list_name'));
      return;
    }
    if (pins.length === 0) {
      toast.error(t('error.pin_list_pins'));
      return;
    }
    if (validPins.length === 0) {
      toast.error(t('error.pin_list_format'));
      return;
    }
    const res = await api('POST', '/api/v1/calling-policy/pin-lists', {
      name,
      pins: validPins,
    });
    if (!res.ok) {
      toast.error(t('toast.pin_list_failed'));
      return;
    }
    toast.success(t('toast.pin_list_created'));
    setNewPinListName('');
    setPinDraft('');
    await load();
    const id = (res.data.pin_list as { id: string })?.id;
    if (id) {
      setForm({
        ...form,
        pin_list_id: id,
        pin_scope: form.pin_scope === 'none' ? 'all_non_emergency' : form.pin_scope,
      });
    }
  }

  function ruleSummary(): string {
    if (form.kind === 'internal') {
      if (form.internal_mode === 'same_team') return t('internal.choice_team');
      if (form.internal_mode === 'same_policy') return t('internal.choice_same');
      return t('internal.choice_all');
    }
    if (form.outside === 'none') return t('outside.choice_none');
    if (form.outside === 'all') return t('outside.choice_all');
    return t('outside.n_routes', { n: String(form.outbound_route_ids.length) });
  }

  const wizardFooter = (
    <div className="cp-wizard__foot">
      <Button type="button" variant="ghost" onClick={() => setOpen(false)} disabled={saving}>
        {t('action.cancel')}
      </Button>
      <div className="cp-wizard__nav">
        {stepIndex > 0 ? (
          <Button type="button" variant="secondary" viewOk onClick={goBack} disabled={saving}>
            {t('wizard.back')}
          </Button>
        ) : null}
        {step !== 'review' ? (
          <Button type="button" variant="primary" onClick={goNext} disabled={saving || !canNext()}>
            {t('wizard.next')}
          </Button>
        ) : (
          <Button type="button" variant="primary" onClick={() => void save()} disabled={saving}>
            {saving ? t('wizard.saving') : t('action.save')}
          </Button>
        )}
      </div>
    </div>
  );

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button type="button" variant="primary" onClick={() => openCreate('outside')}>
          {t('action.custom_policy')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      {homeStarters.length > 0 ? (
      <section className="cp-starters" aria-label={t('starters.aria')}>
        <h2 className="cp-section-title">{t('starters.title')}</h2>
        <p className="cp-hint">{t('starters.hint')}</p>
        <div className="cp-starter-grid">
          {homeStarters.map((s) => (
            <button key={s.key} type="button" className="cp-starter-card" onClick={() => beginStarter(s)}>
              <strong>{s.title}</strong>
              <span>{s.blurb}</span>
            </button>
          ))}
        </div>
        {moreStarters.length > 0 ? (
          <details className="cp-more" open={showMore} onToggle={(e) => setShowMore((e.target as HTMLDetailsElement).open)}>
            <summary>{t('starters.more')}</summary>
            <div className="cp-starter-grid cp-starter-grid--more">
              {moreStarters.map((s) => (
                <button key={s.key} type="button" className="cp-starter-card is-more" onClick={() => beginStarter(s)}>
                  <strong>{s.title}</strong>
                  <span>{s.blurb}</span>
                </button>
              ))}
            </div>
          </details>
        ) : null}
      </section>
      ) : null}

      <DataTable
        title={t('overview.title')}
        label={t('overview.title')}
        rows={rows}
        rowKey={(row) => row.id}
        empty={<EmptyState title={t('empty.title')}>{t('empty.body')}</EmptyState>}
        columns={[
          {
            key: 'name',
            label: t('col.name'),
            render: (row) => (
              <>
                <CellTitle>{row.name}</CellTitle>
                {row.description ? <CellSub>{row.description}</CellSub> : null}
              </>
            ),
          },
          { key: 'slot', label: t('col.slot'), help: t('overview.hint'), render: (row) => (row.kind === 'internal' ? t('slot.inside') : t('slot.outside')) },
          { key: 'rule', label: t('col.rule'), render: (row) => row.summary || '—' },
          { key: 'members', label: t('col.members'), render: (row) => memberLabel(row, t('assign.none')) },
          {
            key: 'status',
            label: t('col.status'),
            render: (row) => <Badge tone={row.enabled ? 'ok' : 'muted'}>{row.enabled ? t('status.on') : t('status.off')}</Badge>,
          },
          {
            key: 'actions',
            label: t('action.edit'),
            hideLabel: true,
            align: 'end',
            render: (row) => (
              <>
                <Button variant="ghost" onClick={() => openEdit(row)}>
                  {t('action.edit')}
                </Button>
                <Button variant="danger" onClick={() => void remove(row.id)}>
                  {t('action.delete')}
                </Button>
              </>
            ),
          },
        ]}
      />

      {starterOpen ? (
        <Modal
          title={t('modal.starter')}
          hint={t('wizard.starter_hint')}
          size="lg"
          onClose={() => !saving && setStarterOpen(false)}
          footer={
            <div className="cp-wizard__foot">
              <Button type="button" variant="ghost" onClick={() => setStarterOpen(false)} disabled={saving}>
                {t('action.cancel')}
              </Button>
              <Button type="button" variant="primary" onClick={() => void saveStarter()} disabled={saving || starterName.trim() === ''}>
                {saving ? t('wizard.saving') : t('action.save')}
              </Button>
            </div>
          }
        >
          <Fields>
            <Field name="starter_name" label={t('label.name')} help={t('help.name')}>
              <input value={starterName} onChange={(e) => setStarterName(e.target.value)} required />
            </Field>
          </Fields>
          <p className="cp-hint">{t('wizard.assign_later')}</p>
        </Modal>
      ) : null}

      {open ? (
        <Modal
          title={editing ? t('modal.edit') : t('modal.create')}
          hint={t('wizard.hint')}
          size="lg"
          onClose={() => !saving && setOpen(false)}
          footer={wizardFooter}
        >
          <nav className="cp-wizard__steps" aria-label={t('wizard.steps_aria')}>
            {WIZARD_STEPS.map((key, i) => (
              <button
                key={key}
                type="button"
                className={`cp-wizard__step${step === key ? ' is-active' : ''}${i < stepIndex ? ' is-done' : ''}`}
                onClick={() => {
                  if (i <= stepIndex || (i === stepIndex + 1 && canNext())) setStep(key);
                }}
              >
                <span className="cp-wizard__step-num">{i + 1}</span>
                <span className="cp-wizard__step-label">{t(`wizard.step_${key}`)}</span>
              </button>
            ))}
          </nav>

          {step === 'basics' ? (
            <div className="cp-wizard__pane">
              <Fields>
                <Field name="name" label={t('label.name')} help={t('help.name')}>
                  <input
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                    required
                    placeholder={t('placeholder.name')}
                  />
                </Field>
                <Field name="description" label={t('label.description')} help={t('help.description_simple')}>
                  <input
                    value={form.description}
                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                    placeholder={t('placeholder.description')}
                  />
                </Field>
                <Field name="kind" label={t('label.kind')} help={t('help.kind')}>
                  <select
                    value={form.kind}
                    onChange={(e) => {
                      const kind = e.target.value === 'internal' ? 'internal' : 'outside';
                      setForm({
                        ...form,
                        kind,
                        internal_mode: kind === 'internal' ? 'same_policy' : 'all',
                        outside: kind === 'outside' ? form.outside : 'none',
                      });
                    }}
                    disabled={!!editing}
                  >
                    <option value="outside">{t('slot.outside')}</option>
                    <option value="internal">{t('slot.inside')}</option>
                  </select>
                </Field>
                <Field name="enabled" label={t('label.enabled')} help={t('help.enabled_simple')}>
                  <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
                </Field>
              </Fields>
            </div>
          ) : null}

          {step === 'rules' ? (
            <div className="cp-wizard__pane">
              {form.kind === 'outside' ? (
                <Fields>
                  <Field name="outside_allow" label={t('label.outside_calls')} help={t('help.outside_calls')}>
                    <Toggle
                      checked={form.outside !== 'none'}
                      choice
                      onLabel={t('toggle.allow')}
                      offLabel={t('toggle.block')}
                      onChange={(allow) => {
                        if (!allow) {
                          setForm({ ...form, outside: 'none', outbound_route_ids: [] });
                          return;
                        }
                        setForm({
                          ...form,
                          outside: form.outside === 'some' ? 'some' : 'all',
                          outbound_route_ids: form.outside === 'some' ? form.outbound_route_ids : allRouteIds,
                        });
                      }}
                    />
                  </Field>
                  {form.outside !== 'none' ? (
                    <Field name="outside_all" label={t('label.outside_lines')} help={t('help.outside_lines')}>
                      <Toggle
                        checked={form.outside === 'all'}
                        choice
                        onLabel={t('toggle.all_lines')}
                        offLabel={t('toggle.selected_lines')}
                        onChange={(all) => {
                          setForm({
                            ...form,
                            outside: all ? 'all' : 'some',
                            outbound_route_ids: all ? allRouteIds : form.outbound_route_ids,
                          });
                        }}
                      />
                    </Field>
                  ) : null}
                  {form.outside === 'some' ? (
                    <Field name="routes" label={t('label.allowed_routes')} help={t('help.allowed_routes')}>
                      {usableRoutes.length === 0 ? (
                        <p className="cp-hint">{t('hint.no_routes')}</p>
                      ) : (
                        <div className="cp-route-list" role="group" aria-label={t('label.allowed_routes')}>
                          {usableRoutes.map((r) => {
                            const on = form.outbound_route_ids.includes(r.id);
                            return (
                              <label key={r.id} className={`cp-route-row${on ? ' is-on' : ''}`}>
                                <span className="cp-route-row__name">{r.name}</span>
                                <Toggle
                                  checked={on}
                                  choice
                                  onLabel={t('toggle.allow')}
                                  offLabel={t('toggle.block')}
                                  onChange={(next) => {
                                    setForm({
                                      ...form,
                                      outbound_route_ids: next
                                        ? [...form.outbound_route_ids, r.id]
                                        : form.outbound_route_ids.filter((id) => id !== r.id),
                                    });
                                  }}
                                />
                              </label>
                            );
                          })}
                        </div>
                      )}
                    </Field>
                  ) : null}

                  <details
                    className="cp-advanced"
                    open={showAdvanced}
                    onToggle={(e) => setShowAdvanced((e.target as HTMLDetailsElement).open)}
                  >
                    <summary>{t('advanced.summary')}</summary>
                    <p className="cp-hint">{t('advanced.hint')}</p>
                    <Fields>
                      <Field name="pin_scope" label={t('label.pin_simple')} help={t('help.pin_simple')}>
                        <select value={form.pin_scope} onChange={(e) => setForm({ ...form, pin_scope: e.target.value })}>
                          <option value="none">{t('pin.none')}</option>
                          <option value="listed_routes">{t('pin.listed_routes')}</option>
                          <option value="all_non_emergency">{t('pin.all_non_emergency')}</option>
                        </select>
                      </Field>
                      <Field name="pin_list" label={t('label.pin_list')} help={t('help.pin_list')}>
                        <select value={form.pin_list_id} onChange={(e) => setForm({ ...form, pin_list_id: e.target.value })}>
                          <option value="">{t('option.none')}</option>
                          {(options?.pin_lists ?? []).map((p) => (
                            <option key={p.id} value={p.id}>{p.name} ({p.pin_count})</option>
                          ))}
                        </select>
                      </Field>
                      <Field name="new_pin" label={t('label.new_pin_list')} help={t('help.new_pin_list')}>
                        <input value={newPinListName} onChange={(e) => setNewPinListName(e.target.value)} />
                      </Field>
                      <Field name="pins" label={t('label.pins')} help={t('help.pins')}>
                        <textarea value={pinDraft} onChange={(e) => setPinDraft(e.target.value)} rows={3} />
                      </Field>
                      <Button type="button" variant="secondary" onClick={() => void createPinList()}>
                        {t('action.create_pin_list')}
                      </Button>
                      <Field name="hours" label={t('label.hours_simple')} help={t('help.hours_simple')}>
                        <select
                          value={form.business_hours_profile_id}
                          onChange={(e) => setForm({
                            ...form,
                            business_hours_profile_id: e.target.value,
                            closed_mode: e.target.value ? 'deny_non_emergency_outbound' : 'unchanged',
                          })}
                        >
                          <option value="">{t('option.none')}</option>
                          {(options?.hours ?? []).map((h) => (
                            <option key={h.id} value={h.id}>{h.name}</option>
                          ))}
                        </select>
                      </Field>
                    </Fields>
                  </details>
                </Fields>
              ) : (
                <Fields>
                  <Field name="inside_limit" label={t('label.inside_calls')} help={t('help.inside_calls')}>
                    <select
                      value={form.internal_mode}
                      onChange={(e) => {
                        const v = e.target.value;
                        const mode = v === 'same_team' ? 'same_team' : v === 'same_policy' ? 'same_policy' : 'all';
                        setForm({ ...form, internal_mode: mode });
                      }}
                    >
                      <option value="all">{t('internal.choice_all')}</option>
                      <option value="same_team">{t('internal.choice_team')}</option>
                      <option value="same_policy">{t('internal.choice_same')}</option>
                    </select>
                  </Field>
                </Fields>
              )}
            </div>
          ) : null}

          {step === 'review' ? (
            <div className="cp-wizard__pane">
              <dl className="cp-review">
                <div>
                  <dt>{t('label.name')}</dt>
                  <dd>{form.name || '—'}</dd>
                </div>
                <div>
                  <dt>{t('label.kind')}</dt>
                  <dd>{form.kind === 'internal' ? t('slot.inside') : t('slot.outside')}</dd>
                </div>
                <div>
                  <dt>{t('label.enabled')}</dt>
                  <dd>{form.enabled ? t('status.on') : t('status.off')}</dd>
                </div>
                <div>
                  <dt>{t('col.rule')}</dt>
                  <dd>{ruleSummary()}</dd>
                </div>
                <div>
                  <dt>{t('label.assign_where')}</dt>
                  <dd>{t('wizard.assign_later')}</dd>
                </div>
                {form.description ? (
                  <div>
                    <dt>{t('label.description')}</dt>
                    <dd>{form.description}</dd>
                  </div>
                ) : null}
              </dl>
              <p className="cp-hint">{t('wizard.review_hint')}</p>
            </div>
          ) : null}
        </Modal>
      ) : null}
    </Page>
  );
}
