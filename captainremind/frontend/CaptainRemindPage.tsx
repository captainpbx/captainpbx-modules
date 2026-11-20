import { useCallback, useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Page, Pagination, Panel, Spinner, Table, Tabs, useToast } from '@captaincore/ui';
import { ImportPanel } from './ImportPanel';
import { OutcomeButtons, ReminderDetail, StatusChip, TypeLabel } from './ReminderDetail';
import { ReminderForm } from './ReminderForm';
import { SettingsPanel } from './SettingsPanel';
import { seedPromptLibrary } from './AudioSlot';
import { TestPanel } from './TestPanel';
import { TypeEditor } from './TypeEditor';
import { keySummary, useScheduleText } from './TypeForm';
import { TypeWizard } from './TypeWizard';
import { call, fmtLocal, type Options, type Reminder, type ReminderType } from './remindTypes';
import './captainremind.css';

export const routePath = '/captain-remind';

type Overview = {
  timezone: string;
  paused: boolean;
  counters: { due_today: number; confirmed_today: number; attention: number; outcome_needed: number; calls_today: number; queued: number };
  attention: Reminder[];
  outcome_needed: Reminder[];
  upcoming: Reminder[];
  next_calls: { reminder_id: string; contact_name: string; type_name: string; at: string }[];
};

type ListResult = { items: Reminder[]; total: number; page: number; per_page: number };

const TABS = ['today', 'reminders', 'types', 'import', 'settings'] as const;

export function CaptainRemindPage() {
  const t = useT('captainremind');
  const toast = useToast();
  const scheduleText = useScheduleText();
  const [tab, setTab] = useState<string>('today');
  const [options, setOptions] = useState<Options | null>(null);
  const [types, setTypes] = useState<ReminderType[]>([]);
  const [overview, setOverview] = useState<Overview | null>(null);
  const [list, setList] = useState<ListResult | null>(null);
  const [filters, setFilters] = useState({ q: '', type_id: '', status: '', from: '', to: '', page: 1 });
  const [error, setError] = useState('');
  const [wizard, setWizard] = useState(false);
  const [editing, setEditing] = useState<ReminderType | null>(null);
  const [form, setForm] = useState<{ reminder: Reminder | null; typeId?: string } | null>(null);
  const [detail, setDetail] = useState<string | null>(null);
  const [testing, setTesting] = useState<ReminderType | null>(null);

  const loadBase = useCallback(async () => {
    try {
      const [opts, ty] = await Promise.all([
        call<Options>('GET', '/api/v1/captainremind/options'),
        call<{ types: ReminderType[] }>('GET', '/api/v1/captainremind/types'),
      ]);
      seedPromptLibrary(opts.prompts ?? []);
      setOptions(opts);
      setTypes(ty.types);
    } catch (e) {
      setError((e as Error).message);
    }
  }, []);

  const loadOverview = useCallback(async () => {
    try {
      setOverview(await call<Overview>('GET', '/api/v1/captainremind/overview'));
    } catch (e) {
      setError((e as Error).message);
    }
  }, []);

  const loadList = useCallback(async () => {
    const q = new URLSearchParams();
    q.set('page', String(filters.page));
    q.set('per_page', '25');
    if (filters.q) q.set('q', filters.q);
    if (filters.type_id) q.set('type_id', filters.type_id);
    if (filters.from) q.set('from', filters.from);
    if (filters.to) q.set('to', filters.to);
    if (filters.status.startsWith('attention:')) q.set('attention', filters.status.slice(10));
    if (filters.status.startsWith('outcome:')) q.set('outcome', filters.status.slice(8));
    if (filters.status.startsWith('response:')) q.set('response', filters.status.slice(9));
    try {
      setList(await call<ListResult>('GET', `/api/v1/captainremind/reminders?${q}`));
    } catch (e) {
      setError((e as Error).message);
    }
  }, [filters]);

  useEffect(() => {
    void loadBase();
    void loadOverview();
  }, [loadBase, loadOverview]);

  useEffect(() => {
    if (tab === 'reminders') {
      void loadList();
    }
  }, [tab, loadList]);

  // Keep Today fresh while it is open: calls come back over the next minutes.
  useEffect(() => {
    if (tab !== 'today') {
      return undefined;
    }
    const id = window.setInterval(() => void loadOverview(), 30000);
    return () => window.clearInterval(id);
  }, [tab, loadOverview]);

  const refresh = (): void => {
    void loadOverview();
    if (tab === 'reminders') {
      void loadList();
    }
  };

  if (!options) {
    return (
      <Page title={t('page.title')} lede={t('page.lede')} loading>
        {error ? <Alert tone="danger">{error}</Alert> : <Spinner block />}
      </Page>
    );
  }

  const tz = options.settings.timezone;
  const noTypes = types.length === 0;

  const actions = (
    <div className="rm-inline">
      {options.can.admin ? (
        <Button type="button" variant={noTypes ? 'primary' : 'secondary'} onClick={() => setWizard(true)}>
          {t('action.new_type')}
        </Button>
      ) : null}
      {options.can.write && !noTypes ? (
        <Button type="button" onClick={() => setForm({ reminder: null })}>
          {t('action.add_reminder')}
        </Button>
      ) : null}
    </div>
  );

  return (
    <Page className="rm-page" title={t('page.title')} lede={t('page.lede')} actions={actions}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!options.can.admin && !options.can.write && !options.can.worklist ? (
        <div className="rm-banner">
          <Alert tone="info">{t('banner.read_only')}</Alert>
        </div>
      ) : null}
      {overview?.paused ? (
        <div className="rm-banner">
          <Alert tone="warning">{t('banner.paused')}</Alert>
        </div>
      ) : null}
      {types.some((x) => x.paused) ? (
        <div className="rm-banner">
          <Alert tone="info">{t('banner.testing', { names: types.filter((x) => x.paused).map((x) => x.name).join(', ') })}</Alert>
        </div>
      ) : null}
      {!options.voice_available ? (
        <div className="rm-banner">
          <Alert tone="warning">{t('voice.unavailable')}</Alert>
        </div>
      ) : null}

      <Tabs
        className="rm-tabs"
        tabs={TABS.map((id) => ({
          id,
          label: t(`tab.${id}`),
          badge: id === 'today' && overview ? overview.counters.attention + overview.counters.outcome_needed || undefined : undefined,
        }))}
        current={tab}
        onChange={setTab}
      />

      {tab === 'today' ? (
        noTypes ? (
          <EmptyState
            title={t('empty.no_types')}
            action={
              options.can.admin ? (
                <Button type="button" onClick={() => setWizard(true)}>
                  {t('action.new_type')}
                </Button>
              ) : undefined
            }
          >
            {t('empty.no_types_hint')}
          </EmptyState>
        ) : !overview ? (
          <Spinner block />
        ) : (
          <div>
            <div className="rm-tiles">
              {(['due_today', 'confirmed_today', 'attention', 'outcome_needed', 'calls_today', 'queued'] as const).map((k) => (
                <div key={k} className={`rm-tile${(k === 'attention' || k === 'outcome_needed') && overview.counters[k] > 0 ? ' rm-tile--warn' : ''}`}>
                  <span className="rm-tile__label">{t(`counter.${k}`)}</span>
                  <span className="rm-tile__value">{overview.counters[k]}</span>
                  <span className="rm-tile__sub">{t(`counter.${k}.help`)}</span>
                </div>
              ))}
            </div>
            <div className="rm-grid-2">
              <Panel title={t('today.attention')}>
                {overview.attention.length === 0 ? (
                  <p className="rm-muted">{t('today.attention_empty')}</p>
                ) : (
                  <div className="rm-worklist">
                    {overview.attention.map((r) => (
                      <div key={r.id} className="rm-work">
                        <div className="rm-work__who">
                          <strong>{r.contact_name}</strong>
                          <span className="rm-work__meta">
                            {r.type_name} · {fmtLocal(r.due_at, r.timezone || tz)} · {r.phones[0] ?? ''}
                          </span>
                          <span>
                            <StatusChip r={r} />
                          </span>
                        </div>
                        <div className="rm-work__actions">
                          <Button type="button" variant="secondary" viewOk onClick={() => setDetail(r.id)}>
                            {t('action.open')}
                          </Button>
                          <Button
                            type="button"
                            disabled={!options.can.worklist}
                            onClick={() =>
                              void call('POST', `/api/v1/captainremind/reminders/${r.id}/handled`, {}).then(() => {
                                toast.success(t('toast.handled', { name: r.contact_name }));
                                void loadOverview();
                              })
                            }
                          >
                            {t('action.mark_handled')}
                          </Button>
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </Panel>
              <Panel title={t('today.outcome_needed')}>
                {overview.outcome_needed.length === 0 ? (
                  <p className="rm-muted">{t('today.outcome_empty')}</p>
                ) : (
                  <div className="rm-worklist">
                    {overview.outcome_needed.slice(0, 30).map((r) => (
                      <div key={r.id} className="rm-work">
                        <div className="rm-work__who">
                          <strong>{r.contact_name}</strong>
                          <span className="rm-work__meta">
                            {r.type_name} · {fmtLocal(r.due_at, r.timezone || tz)}
                          </span>
                          <OutcomeButtons r={r} disabled={!options.can.worklist} onDone={() => void loadOverview()} />
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </Panel>
            </div>
            <div className="rm-grid-2 rm-panel-gap">
              <Panel title={t('today.upcoming')}>
                <Table
                  empty={overview.upcoming.length === 0 ? t('today.upcoming_empty') : undefined}
                  columns={[
                    { key: 'when', header: t('col.due') },
                    { key: 'who', header: t('col.contact') },
                    { key: 'type', header: t('col.type') },
                    { key: 'status', header: t('col.status') },
                  ]}
                  rows={overview.upcoming.map((r) => ({
                    key: r.id,
                    when: fmtLocal(r.due_at, r.timezone || tz),
                    who: (
                      <Button type="button" variant="ghost" viewOk onClick={() => setDetail(r.id)}>
                        {r.contact_name}
                      </Button>
                    ),
                    type: <TypeLabel r={r} />,
                    status: <StatusChip r={r} />,
                  }))}
                />
              </Panel>
              <Panel title={t('today.next_calls')}>
                <Table
                  empty={overview.next_calls.length === 0 ? t('today.next_calls_empty') : undefined}
                  columns={[
                    { key: 'at', header: t('col.call_at') },
                    { key: 'who', header: t('col.contact') },
                    { key: 'type', header: t('col.type') },
                  ]}
                  rows={overview.next_calls.map((c, i) => ({
                    key: `${c.reminder_id}-${i}`,
                    at: fmtLocal(c.at, tz),
                    who: c.contact_name,
                    type: c.type_name,
                  }))}
                />
              </Panel>
            </div>
          </div>
        )
      ) : null}

      {tab === 'reminders' ? (
        <div>
          <div className="rm-toolbar">
            <label className="rm-toolbar__grow">
              {t('filter.search')}
              <input value={filters.q} placeholder={t('filter.search_hint')} onChange={(e) => setFilters({ ...filters, q: e.target.value, page: 1 })} />
            </label>
            <label>
              {t('filter.type')}
              <select value={filters.type_id} onChange={(e) => setFilters({ ...filters, type_id: e.target.value, page: 1 })}>
                <option value="">{t('filter.all')}</option>
                {types.map((x) => (
                  <option key={x.id} value={x.id}>
                    {x.name}
                  </option>
                ))}
              </select>
            </label>
            <label>
              {t('filter.status')}
              <select value={filters.status} onChange={(e) => setFilters({ ...filters, status: e.target.value, page: 1 })}>
                <option value="">{t('filter.all')}</option>
                {['cancelled', 'change_requested', 'needs_help', 'unreachable', 'opted_out', 'check_number'].map((a) => (
                  <option key={a} value={`attention:${a}`}>
                    {t(`attention.${a}`)}
                  </option>
                ))}
                <option value="response:confirmed">{t('result.confirmed')}</option>
                <option value="response:no_response">{t('result.no_response')}</option>
              </select>
            </label>
            <label>
              {t('filter.from')}
              <input type="date" value={filters.from} onChange={(e) => setFilters({ ...filters, from: e.target.value, page: 1 })} />
            </label>
            <label>
              {t('filter.to')}
              <input type="date" value={filters.to} onChange={(e) => setFilters({ ...filters, to: e.target.value, page: 1 })} />
            </label>
          </div>
          {!list ? (
            <Spinner block />
          ) : (
            <>
              <Table
                empty={list.items.length > 0 ? undefined : (
                  <EmptyState title={t('empty.no_reminders')} action={options.can.write && !noTypes ? <Button type="button" onClick={() => setForm({ reminder: null })}>{t('action.add_reminder')}</Button> : undefined}>
                    {t('empty.no_reminders_hint')}
                  </EmptyState>
                )}
                columns={[
                  { key: 'due', header: t('col.due') },
                  { key: 'who', header: t('col.contact') },
                  { key: 'type', header: t('col.type') },
                  { key: 'status', header: t('col.status') },
                  { key: 'calls', header: t('col.calls') },
                  { key: 'next', header: t('col.next_call') },
                ]}
                rows={list.items.map((r) => ({
                  key: r.id,
                  due: fmtLocal(r.due_at, r.timezone || tz),
                  who: (
                    <Button type="button" variant="ghost" viewOk onClick={() => setDetail(r.id)}>
                      {r.contact_name}
                    </Button>
                  ),
                  type: <TypeLabel r={r} />,
                  status: <StatusChip r={r} />,
                  calls: r.calls,
                  next: r.next_call_at ? fmtLocal(r.next_call_at, tz) : '—',
                }))}
              />
              <Pagination page={list.page} perPage={list.per_page} total={list.total} pageCount={Math.max(1, Math.ceil(list.total / list.per_page))} onPage={(p: number) => setFilters({ ...filters, page: p })} />
            </>
          )}
        </div>
      ) : null}

      {tab === 'types' ? (
        noTypes ? (
          <EmptyState
            title={t('empty.no_types')}
            action={
              options.can.admin ? (
                <Button type="button" onClick={() => setWizard(true)}>
                  {t('action.new_type')}
                </Button>
              ) : undefined
            }
          >
            {t('empty.no_types_hint')}
          </EmptyState>
        ) : (
          <div className="rm-templates">
            {types.map((x) => (
              <div key={x.id} className="rm-template">
                <span className="rm-inline">
                  <span className={`rm-chip ${x.paused ? 'rm-chip--warn' : 'rm-chip--ok'}`}>{x.paused ? t('state.testing') : t('state.live')}</span>
                  <span className="rm-template__industry">{x.industry ? t(`industry.${x.industry}`) : t(`category.${x.category}`)}</span>
                </span>
                <strong>{x.name}</strong>
                <span className="rm-template__desc">{x.schedule.map((s) => scheduleText(s.offset_minutes, s.at)).join(' · ')}</span>
                <span className="rm-template__keys">
                  {x.keys
                    .filter((k) => k.action !== 'repeat')
                    .map((k) => (
                      <span key={k.key} className="rm-chip">
                        {keySummary(k)}
                      </span>
                    ))}
                </span>
                <span className="rm-template__desc">{t('types.usage', { upcoming: x.usage?.upcoming ?? 0, total: x.usage?.total ?? 0 })}</span>
                <span className="rm-inline">
                  <Button type="button" variant={x.paused ? 'primary' : 'secondary'} viewOk onClick={() => setTesting(x)}>
                    {x.paused ? t('action.test_go_live') : t('action.test')}
                  </Button>
                  <Button type="button" variant="secondary" viewOk onClick={() => setEditing(x)}>
                    {options.can.admin ? t('action.edit') : t('action.view')}
                  </Button>
                  {options.can.write ? (
                    <Button type="button" variant="ghost" onClick={() => setForm({ reminder: null, typeId: x.id })}>
                      {t('action.add_reminder')}
                    </Button>
                  ) : null}
                </span>
              </div>
            ))}
          </div>
        )
      ) : null}

      {tab === 'import' ? (
        noTypes ? (
          <EmptyState title={t('empty.no_types')}>{t('empty.no_types_hint')}</EmptyState>
        ) : (
          <ImportPanel options={options} types={types} onImported={refresh} />
        )
      ) : null}

      {tab === 'settings' ? <SettingsPanel options={options} onSaved={(s) => { setOptions({ ...options, settings: s }); void loadOverview(); }} /> : null}

      {wizard ? (
        <TypeWizard
          options={options}
          onClose={() => setWizard(false)}
          onSaved={(type, next) => {
            setWizard(false);
            toast.success(t('toast.type_saved', { name: type.name }));
            void loadBase();
            setTab('types');
            if (next === 'add') {
              setForm({ reminder: null, typeId: type.id });
            } else {
              setTesting(type);
            }
          }}
        />
      ) : null}
      {editing ? (
        <TypeEditor
          options={options}
          type={editing}
          onClose={() => setEditing(null)}
          onSaved={(type) => {
            setEditing(null);
            toast.success(t('toast.type_saved', { name: type.name }));
            void loadBase();
          }}
          onDeleted={() => {
            setEditing(null);
            void loadBase();
          }}
        />
      ) : null}
      {testing ? (
        <TestPanel
          options={options}
          type={testing}
          onClose={() => setTesting(null)}
          onChanged={(type) => {
            setTesting(type);
            toast.success(type.paused ? t('toast.testing', { name: type.name }) : t('toast.live', { name: type.name }));
            void loadBase();
            void loadOverview();
          }}
        />
      ) : null}
      {form ? (
        <ReminderForm
          options={options}
          types={types}
          reminder={form.reminder}
          defaultTypeId={form.typeId}
          onClose={() => setForm(null)}
          onSaved={(r) => {
            setForm(null);
            toast.success(t('toast.reminder_saved', { name: r.contact_name }));
            refresh();
          }}
        />
      ) : null}
      {detail ? (
        <ReminderDetail
          id={detail}
          timezone={tz}
          canWrite={options.can.write}
          canWork={options.can.worklist}
          onClose={() => setDetail(null)}
          onEdit={(r) => {
            setDetail(null);
            setForm({ reminder: r });
          }}
          onChanged={refresh}
        />
      ) : null}
    </Page>
  );
}
