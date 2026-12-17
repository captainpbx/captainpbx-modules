import { useEffect, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Button, CellSub, CellTitle, DestinationPicker, EmptyState, Field, Fields, Modal, Page, Table, Tabs, Toggle, useToast, type DestinationValue, usePageLoading } from '@captaincore/ui';
import './businesshours.css';

type Interval = {
  time_start: string;
  time_finish: string;
  weekday_start: string;
  weekday_finish: string;
  mday_start: string;
  mday_finish: string;
  month_start: string;
  month_finish: string;
};

type Schedule = {
  id: string;
  name: string;
  notes: string;
  enabled: boolean;
  intervals: Interval[];
};

type Profile = {
  id: string;
  name: string;
  code?: string;
  schedule_id: string;
  schedule_name?: string;
  timezone: string;
  open_destination_type: string;
  open_destination_id: string | null;
  open_destination_arg: string | null;
  open_destination_label?: string;
  closed_destination_type: string;
  closed_destination_id: string | null;
  closed_destination_arg: string | null;
  closed_destination_label?: string;
  override: string;
  enabled: boolean;
};

type Clock = {
  timezone: string;
  system_timezone?: string;
  os_timezone?: string | null;
  now_local: string;
  now_iso: string;
  weekday: string;
};

const PAGE_TABS = [
  { id: 'schedules', label: 'Schedules' },
  { id: 'profiles', label: 'Profiles' },
];

const SCHEDULE_TABS = [
  { id: 'basics', label: 'Basics' },
  { id: 'windows', label: 'Open windows' },
];

const PROFILE_TABS = [
  { id: 'basics', label: 'Basics' },
  { id: 'open', label: 'When open' },
  { id: 'closed', label: 'When closed' },
];

const WEEKDAYS = [
  { value: 'mon', label: 'Monday' },
  { value: 'tue', label: 'Tuesday' },
  { value: 'wed', label: 'Wednesday' },
  { value: 'thu', label: 'Thursday' },
  { value: 'fri', label: 'Friday' },
  { value: 'sat', label: 'Saturday' },
  { value: 'sun', label: 'Sunday' },
];

const MONTHS = [
  { value: 'jan', label: 'January' },
  { value: 'feb', label: 'February' },
  { value: 'mar', label: 'March' },
  { value: 'apr', label: 'April' },
  { value: 'may', label: 'May' },
  { value: 'jun', label: 'June' },
  { value: 'jul', label: 'July' },
  { value: 'aug', label: 'August' },
  { value: 'sep', label: 'September' },
  { value: 'oct', label: 'October' },
  { value: 'nov', label: 'November' },
  { value: 'dec', label: 'December' },
];

const EMPTY_INTERVAL: Interval = {
  time_start: '09:00',
  time_finish: '17:00',
  weekday_start: 'mon',
  weekday_finish: 'fri',
  mday_start: '',
  mday_finish: '',
  month_start: '',
  month_finish: '',
};

export const routePath = '/businesshours';

export function BusinessHoursPage() {
  const t = useT('businesshours');
  const toast = useToast();
  const [tab, setTab] = useState('schedules');
  const [scheduleTab, setScheduleTab] = useState('basics');
  const [profileTab, setProfileTab] = useState('basics');
  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [profiles, setProfiles] = useState<Profile[]>([]);
  const [clock, setClock] = useState<Clock | null>(null);
  const [error, setError] = useState('');
  const [editSchedule, setEditSchedule] = useState<Schedule | null | undefined>(undefined);
  const [editProfile, setEditProfile] = useState<Profile | null | undefined>(undefined);
  const [scheduleForm, setScheduleForm] = useState({ name: '', notes: '', enabled: true, intervals: [EMPTY_INTERVAL] });
  const [profileForm, setProfileForm] = useState({
    name: '',
    code: '',
    schedule_id: '',
    timezone: '',
    override: 'auto',
    enabled: true,
    open_destination_type: 'hangup',
    open_destination_id: null as string | null,
    open_destination_arg: null as string | null,
    closed_destination_type: 'hangup',
    closed_destination_id: null as string | null,
    closed_destination_arg: null as string | null,
  });

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/businesshours/profiles');
    if (!res.ok) {
      setError(t('msg.select_a_tenant_to_manage_business_hours'));
      return;
    }
    setProfiles(Array.isArray(res.data.profiles) ? (res.data.profiles as Profile[]) : []);
    setSchedules(Array.isArray(res.data.schedules) ? (res.data.schedules as Schedule[]) : []);
    setClock((res.data.clock as Clock) ?? null);
    setError('');
    } finally {
      finishLoading();
    }
  }

  async function refreshClock(): Promise<void> {
    const tz = editProfile !== undefined && profileForm.timezone ? profileForm.timezone : undefined;
    const q = tz ? `?timezone=${encodeURIComponent(tz)}` : '';
    const res = await api('GET', `/api/v1/businesshours/clock${q}`);
    if (res.ok && res.data.clock) {
      setClock(res.data.clock as Clock);
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  function openSchedule(row?: Schedule): void {
    setScheduleTab('basics');
    setEditSchedule(row ?? null);
    setScheduleForm(
      row
        ? {
            name: row.name,
            notes: row.notes ?? '',
            enabled: row.enabled,
            intervals: row.intervals.length ? row.intervals.map((i) => ({ ...i })) : [{ ...EMPTY_INTERVAL }],
          }
        : { name: '', notes: '', enabled: true, intervals: [{ ...EMPTY_INTERVAL }] },
    );
  }

  function openProfile(row?: Profile): void {
    setProfileTab('basics');
    setEditProfile(row ?? null);
    setProfileForm(
      row
        ? {
            name: row.name,
            code: row.code ?? '',
            schedule_id: row.schedule_id,
            timezone: row.timezone ?? '',
            override: row.override || 'auto',
            enabled: row.enabled,
            open_destination_type: row.open_destination_type,
            open_destination_id: row.open_destination_id,
            open_destination_arg: row.open_destination_arg,
            closed_destination_type: row.closed_destination_type,
            closed_destination_id: row.closed_destination_id,
            closed_destination_arg: row.closed_destination_arg,
          }
        : {
            name: '',
            code: '',
            schedule_id: schedules[0]?.id ?? '',
            timezone: '',
            override: 'auto',
            enabled: true,
            open_destination_type: 'hangup',
            open_destination_id: null,
            open_destination_arg: null,
            closed_destination_type: 'busy',
            closed_destination_id: null,
            closed_destination_arg: null,
          },
    );
  }

  function patchInterval(index: number, patch: Partial<Interval>): void {
    setScheduleForm((old) => ({
      ...old,
      intervals: old.intervals.map((row, i) => (i === index ? { ...row, ...patch } : row)),
    }));
  }

  function addInterval(): void {
    setScheduleForm((old) => ({
      ...old,
      intervals: [...old.intervals, { ...EMPTY_INTERVAL }],
    }));
    setScheduleTab('windows');
  }

  async function saveSchedule(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (!scheduleForm.name.trim()) {
      setScheduleTab('basics');
      setError(t('msg.give_the_schedule_a_name_before_saving'));
      return;
    }
    if (scheduleForm.intervals.length === 0) {
      setScheduleTab('windows');
      setError(t('msg.add_at_least_one_open_window_interval_before'));
      return;
    }
    const res = await api(
      editSchedule ? 'PATCH' : 'POST',
      editSchedule ? `/api/v1/businesshours/schedules/${editSchedule.id}` : '/api/v1/businesshours/schedules',
      scheduleForm,
    );
    if (!res.ok) {
      setScheduleTab('windows');
      setError(t('msg.unable_to_save_schedule_each_filled_range_ne'));
      return;
    }
    toast.success(editSchedule ? t('msg.schedule_updated') : t('msg.schedule_created'));
    setEditSchedule(undefined);
    setError('');
    await reload();
  }

  async function saveProfile(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (!profileForm.name.trim() || !profileForm.schedule_id) {
      setProfileTab('basics');
      setError(t('msg.name_and_schedule_are_required'));
      return;
    }
    const res = await api(
      editProfile ? 'PATCH' : 'POST',
      editProfile ? `/api/v1/businesshours/profiles/${editProfile.id}` : '/api/v1/businesshours/profiles',
      profileForm,
    );
    if (!res.ok) {
      setError(formatApiError(res.data, 'Unable to save profile. Choose a schedule, a unique star code, and valid open/closed destinations (no loops between profiles).'));
      return;
    }
    toast.success(editProfile ? t('msg.profile_updated') : t('msg.profile_created'));
    setEditProfile(undefined);
    setError('');
    await reload();
  }

  async function removeSchedule(row: Schedule): Promise<void> {
    if (!(await askFirst(t('msg.delete_schedule', { name: String(row.name) })))) return;
    const res = await api('DELETE', `/api/v1/businesshours/schedules/${row.id}`, {});
    if (!res.ok) {
      toast.error(t('toast.schedule_is_in_use_by_a_profile_or_could_not_be_'));
      return;
    }
    toast.success(t('toast.schedule_deleted'));
    await reload();
  }

  async function removeProfile(row: Profile): Promise<void> {
    if (!(await askFirst(t('msg.delete_business_hours_profile', { name: String(row.name) })))) return;
    if ((await api('DELETE', `/api/v1/businesshours/profiles/${row.id}`, {})).ok) {
      toast.success(t('toast.profile_deleted'));
      await reload();
    }
  }

  const openDest: DestinationValue = {
    type: profileForm.open_destination_type,
    id: profileForm.open_destination_id,
    arg: profileForm.open_destination_arg,
  };
  const closedDest: DestinationValue = {
    type: profileForm.closed_destination_type,
    id: profileForm.closed_destination_id,
    arg: profileForm.closed_destination_arg,
  };

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      meta={
        clock ? (
          <button type="button" className="ax-linkbtn ax-view-ok" title={t('clock.hint')} onClick={() => void refreshClock()}>
            {t('clock.now', { time: clock.now_local, zone: clock.system_timezone || clock.timezone })}
          </button>
        ) : undefined
      }
      actions={
        <>
          {tab === 'schedules' ? (
            <Button variant="primary" onClick={() => openSchedule()}>
              {t('text.add_schedule')}
            </Button>
          ) : (
            <Button variant="primary" onClick={() => openProfile()} disabled={schedules.length === 0}>
              {t('text.add_profile')}
            </Button>
          )}
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Tabs tabs={PAGE_TABS} current={tab} onChange={setTab} />

      {tab === 'schedules' ? (
        <>
          <p className="ax-page-note">{t('page.lede_schedules')}</p>
          {schedules.length === 0 ? (
            <EmptyState title={t('page.title_2')} action={<Button variant="primary" onClick={() => openSchedule()}>{t('text.add_schedule')}</Button>}>
              {t('text.start_with_something_simple_like_mon_fri_09')}
            </EmptyState>
          ) : (
            <Table>
              <thead>
                <tr>
                  <th>{t('flow.schedule_title')}</th>
                  <th>{t('text.open_windows')}</th>
                  <th>{t('label.status')}</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {schedules.map((row) => (
                  <tr key={row.id}>
                    <td>
                      <CellTitle>{row.name}</CellTitle>
                      {row.notes ? <CellSub>{row.notes}</CellSub> : null}
                    </td>
                    <td>
                      {row.intervals.length}
                    </td>
                    <td>
                      <span className={`ax-status is-${row.enabled ? 'ok' : 'off'}`}>{t(row.enabled ? 'status.on' : 'status.off')}</span>
                    </td>
                    <td className="is-end">
                      <Button variant="secondary" viewOk onClick={() => openSchedule(row)}>
                        {t('text.edit')}
                      </Button>
                      <Button variant="danger" onClick={() => void removeSchedule(row)}>
                        {t('text.delete')}
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
        </>
      ) : (
        <>
          <p className="ax-page-note">{t('page.lede_profiles')} {t('flow.phone')}</p>
          {profiles.length === 0 ? (
            <EmptyState
              title={t('page.title_3')}
              action={
                <Button variant="primary" onClick={() => openProfile()} disabled={schedules.length === 0}>
                  {t('text.add_profile')}
                </Button>
              }
            >
              {schedules.length === 0
                ? t('text.create_a_schedule_first_then_come_back_here')
                : t('text.choose_a_schedule_then_set_an_open_destinati')}
            </EmptyState>
          ) : (
            <Table>
              <thead>
                <tr>
                  <th>{t('flow.profile_title')}</th>
                  <th>{t('label.star_code')}</th>
                  <th>{t('flow.schedule_title')}</th>
                  <th>{t('text.open')}</th>
                  <th>{t('text.closed')}</th>
                  <th>{t('label.override')}</th>
                  <th>{t('label.status')}</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {profiles.map((row) => (
                  <tr key={row.id}>
                    <td>
                      <CellTitle>{row.name}</CellTitle>
                      {row.timezone ? <CellSub>{row.timezone}</CellSub> : <CellSub>{t('text.system_timezone')}</CellSub>}
                    </td>
                    <td>
                      {row.code ? (
                        <>
                          <CellTitle>*28{row.code}</CellTitle>
                          <CellSub>*29{row.code}</CellSub>
                        </>
                      ) : (
                        <CellSub>—</CellSub>
                      )}
                    </td>
                    <td>{row.schedule_name}</td>
                    <td>{row.open_destination_label}</td>
                    <td>{row.closed_destination_label}</td>
                    <td>
                      <span className={row.override === 'auto' ? undefined : 'ax-status is-warn'}>{t(`override.${row.override}`)}</span>
                    </td>
                    <td>
                      <span className={`ax-status is-${row.enabled ? 'ok' : 'off'}`}>{t(row.enabled ? 'status.on' : 'status.off')}</span>
                    </td>
                    <td className="is-end">
                      <Button variant="secondary" viewOk onClick={() => openProfile(row)}>
                        {t('text.edit')}
                      </Button>
                      <Button variant="danger" onClick={() => void removeProfile(row)}>
                        {t('text.delete')}
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
        </>
      )}

      {editSchedule !== undefined ? (
        <Modal
          size="lg"
          eyebrow={t('page.title')}
          title={editSchedule ? t('title.edit', { name: String(editSchedule.name) }) : t('title.new_schedule')}
          hint={t('hint.basics_names_the_calendar_open_windows_defin')}
          onClose={() => setEditSchedule(undefined)}
        >
          <form onSubmit={saveSchedule} className="bh-form">
            <Tabs tabs={SCHEDULE_TABS} current={scheduleTab} onChange={setScheduleTab} />

            {scheduleTab === 'basics' ? (
              <section className="bh-section">
                <p className="bh-hint">
                  This tab is identity only. Switch to <strong>{t('text.open_windows')}</strong> to set hours and days.
                </p>
                <Fields compact>
                  <Field
                    name="name"
                    label={t('label.name')}
                    help={t('help.shown_in_the_schedules_list_and_when_attaching_t')}
                  >
                    <input
                      required
                      value={scheduleForm.name}
                      onChange={(e) => setScheduleForm({ ...scheduleForm, name: e.target.value })}
                    />
                  </Field>
                  <Field name="notes" label={t('label.notes')} help={t('help.optional_note_for_other_admins_callers_never_see')}>
                    <input
                      value={scheduleForm.notes}
                      onChange={(e) => setScheduleForm({ ...scheduleForm, notes: e.target.value })}
                    />
                  </Field>
                  <Field
                    name="enabled"
                    label={t('label.status')}
                    help={t('help.if_you_disable_a_schedule_every_profile_that_use')}
                  >
                    <Toggle
                      checked={scheduleForm.enabled}
                      onChange={(next) => setScheduleForm({ ...scheduleForm, enabled: next })}
                    />
                  </Field>
                </Fields>
                <div className="bh-next">
                  <Button type="button" variant="primary" onClick={() => setScheduleTab('windows')}>
                    {t('text.next_open_windows')}
                  </Button>
                </div>
              </section>
            ) : (
              <section className="bh-section">
                <div className="bh-section-head">
                  <div>
                    <strong>{t('text.open_windows')}</strong>
                    <p className="bh-hint">
                      Each window is one block of time when you are <em>open</em>. Use <strong>{t('action.add_interval')}</strong> when you
                      need more than one block — for example morning and afternoon with a lunch gap, weekdays plus a Saturday
                      morning, or overnight hours (evening window + morning window). If any window matches the server clock,
                      the schedule counts as open.
                    </p>
                  </div>
                  <Button type="button" variant="secondary" onClick={addInterval}>{t('action.add_interval')}</Button>
                </div>

                {scheduleForm.intervals.length === 0 ? (
                  <EmptyState
                    title={t('page.title_4')}
                    action={
                      <Button type="button" variant="primary" onClick={addInterval}>{t('action.add_interval')}</Button>
                    }
                  >
                    {t('text.add_at_least_one_interval_so_the_schedule_kn')}
                  </EmptyState>
                ) : null}

                {scheduleForm.intervals.map((interval, i) => (
                  <article className="bh-interval" key={i}>
                    <header className="bh-interval-head">
                      <strong>Interval {i + 1}</strong>
                      <Button
                        type="button"
                        variant="danger"
                        onClick={() =>
                          setScheduleForm({
                            ...scheduleForm,
                            intervals: scheduleForm.intervals.filter((_, n) => n !== i),
                          })
                        }
                      >
                        {t('text.remove')}
                      </Button>
                    </header>

                    <div className="bh-interval-group">
                      <h4>{t('text.time_of_day')}</h4>
                      <p className="bh-hint">
                        {t('text.24_hour_clock_leave_both_empty_for_all_day_r')}
                      </p>
                      <Fields compact>
                        <Field
                          name={`t0-${i}`}
                          label={t('label.from')}
                          help={t('help.opening_time_for_example_09_00_fill_from_and_to_')}
                        >
                          <input
                            value={interval.time_start}
                            onChange={(e) => patchInterval(i, { time_start: e.target.value })}
                            placeholder="09:00"
                          />
                        </Field>
                        <Field
                          name={`t1-${i}`}
                          label={t('label.to')}
                          help={t('help.closing_time_for_example_17_00_must_be_set_toget')}
                        >
                          <input
                            value={interval.time_finish}
                            onChange={(e) => patchInterval(i, { time_finish: e.target.value })}
                            placeholder="17:00"
                          />
                        </Field>
                      </Fields>
                    </div>

                    <div className="bh-interval-group">
                      <h4>{t('text.days_of_the_week')}</h4>
                      <p className="bh-hint">
                        {t('text.inclusive_range_monday_friday_is_a_normal_of')}
                      </p>
                      <Fields compact>
                        <Field
                          name={`w0-${i}`}
                          label={t('label.from_day')}
                          help={t('help.first_weekday_in_the_range_pair_with_to_day_or_s')}
                        >
                          <select
                            value={interval.weekday_start}
                            onChange={(e) => patchInterval(i, { weekday_start: e.target.value })}
                          >
                            <option value="">{t('placeholder.any')}</option>
                            {WEEKDAYS.map((d) => (
                              <option key={d.value} value={d.value}>
                                {d.label}
                              </option>
                            ))}
                          </select>
                        </Field>
                        <Field
                          name={`w1-${i}`}
                          label={t('label.to_day')}
                          help={t('help.last_weekday_in_the_range_example_friday_with_fr')}
                        >
                          <select
                            value={interval.weekday_finish}
                            onChange={(e) => patchInterval(i, { weekday_finish: e.target.value })}
                          >
                            <option value="">{t('placeholder.any')}</option>
                            {WEEKDAYS.map((d) => (
                              <option key={d.value} value={d.value}>
                                {d.label}
                              </option>
                            ))}
                          </select>
                        </Field>
                      </Fields>
                    </div>

                    <div className="bh-interval-group">
                      <h4>{t('text.calendar_dates_optional')}</h4>
                      <p className="bh-hint">
                        {t('text.leave_these_on_any_for_weekly_hours_use_them')}
                      </p>
                      <Fields compact>
                        <Field
                          name={`d0-${i}`}
                          label={t('label.from_day_of_month')}
                          help={t('help.day_number_1_31_fill_with_to_day_of_month_or_lea')}
                        >
                          <input
                            value={interval.mday_start}
                            onChange={(e) => patchInterval(i, { mday_start: e.target.value })}
                            placeholder={t('placeholder.any')}
                          />
                        </Field>
                        <Field
                          name={`d1-${i}`}
                          label={t('label.to_day_of_month')}
                          help={t('help.end_day_of_month_for_this_window_fill_together_w')}
                        >
                          <input
                            value={interval.mday_finish}
                            onChange={(e) => patchInterval(i, { mday_finish: e.target.value })}
                            placeholder={t('placeholder.any')}
                          />
                        </Field>
                        <Field
                          name={`m0-${i}`}
                          label={t('label.from_month')}
                          help={t('help.first_month_in_the_range_leave_both_months_on_an')}
                        >
                          <select
                            value={interval.month_start}
                            onChange={(e) => patchInterval(i, { month_start: e.target.value })}
                          >
                            <option value="">{t('placeholder.any')}</option>
                            {MONTHS.map((m) => (
                              <option key={m.value} value={m.value}>
                                {m.label}
                              </option>
                            ))}
                          </select>
                        </Field>
                        <Field
                          name={`m1-${i}`}
                          label={t('label.to_month')}
                          help={t('help.last_month_in_the_range_fill_together_with_from_')}
                        >
                          <select
                            value={interval.month_finish}
                            onChange={(e) => patchInterval(i, { month_finish: e.target.value })}
                          >
                            <option value="">{t('placeholder.any')}</option>
                            {MONTHS.map((m) => (
                              <option key={m.value} value={m.value}>
                                {m.label}
                              </option>
                            ))}
                          </select>
                        </Field>
                      </Fields>
                    </div>
                  </article>
                ))}
              </section>
            )}

            <div className="ax-form-foot">
              <Button type="button" variant="secondary" viewOk onClick={() => setEditSchedule(undefined)}>
                {t('text.cancel')}
              </Button>
              <Button type="submit" variant="primary">{t('action.save_schedule')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}

      {editProfile !== undefined ? (
        <Modal
          size="lg"
          eyebrow={t('page.title')}
          title={editProfile ? t('title.edit', { name: String(editProfile.name) }) : t('title.new_profile')}
          hint={t('page.hint_profile_modal')}
          onClose={() => setEditProfile(undefined)}
        >
          <form onSubmit={saveProfile} className="bh-form">
            <Tabs tabs={PROFILE_TABS} current={profileTab} onChange={setProfileTab} />

            {profileTab === 'basics' ? (
              <section className="bh-section">
                <p className="bh-hint">{t('page.hint_profile_basics')}</p>
                <Fields compact>
                  <Field
                    name="pname"
                    label={t('label.name')}
                    help={t('help.shown_in_inbound_and_ivr_destination_lists_examp')}
                  >
                    <input
                      required
                      value={profileForm.name}
                      onChange={(e) => setProfileForm({ ...profileForm, name: e.target.value })}
                    />
                  </Field>
                  <Field
                    name="pcode"
                    label={t('label.star_code')}
                    help={t('help.star_code')}
                  >
                    <input
                      inputMode="numeric"
                      maxLength={4}
                      placeholder={t('placeholder.star_code')}
                      value={profileForm.code}
                      onChange={(e) => setProfileForm({ ...profileForm, code: e.target.value.replace(/\D/g, '').slice(0, 4) })}
                    />
                  </Field>
                  <Field
                    name="schedule"
                    label={t('label.schedule')}
                    help={t('help.which_calendar_decides_open_vs_closed_create_sch')}
                  >
                    <select
                      required
                      value={profileForm.schedule_id}
                      onChange={(e) => setProfileForm({ ...profileForm, schedule_id: e.target.value })}
                    >
                      <option value="">{t('text.select')}</option>
                      {schedules.map((s) => (
                        <option key={s.id} value={s.id}>
                          {s.name}
                        </option>
                      ))}
                    </select>
                  </Field>
                  <Field
                    name="timezone"
                    label={t('label.timezone')}
                    help={t('help.optional_leave_blank_to_use_the_system_timezone_')}
                  >
                    <input
                      value={profileForm.timezone}
                      onChange={(e) => setProfileForm({ ...profileForm, timezone: e.target.value })}
                      placeholder={clock?.system_timezone || t('placeholder.system_default')}
                    />
                  </Field>
                  <Field
                    name="override"
                    label={t('label.override')}
                    help={t('help.temporary_switch_without_editing_the_schedule_fo')}
                  >
                    <select
                      value={profileForm.override}
                      onChange={(e) => setProfileForm({ ...profileForm, override: e.target.value })}
                    >
                      <option value="auto">{t('text.auto_follow_schedule')}</option>
                      <option value="force_open">{t('text.force_open')}</option>
                      <option value="force_closed">{t('text.force_closed')}</option>
                    </select>
                  </Field>
                  <Field
                    name="penabled"
                    label={t('label.status')}
                    help={t('help.disabled_profiles_cannot_be_chosen_as_destinatio')}
                  >
                    <Toggle
                      checked={profileForm.enabled}
                      onChange={(next) => setProfileForm({ ...profileForm, enabled: next })}
                    />
                  </Field>
                </Fields>
                <div className="bh-next">
                  <Button type="button" variant="primary" onClick={() => setProfileTab('open')}>
                    {t('text.next_when_open')}
                  </Button>
                </div>
              </section>
            ) : null}

            {profileTab === 'open' ? (
              <section className="bh-section">
                <div className="bh-dest">
                  <strong>{t('text.when_open_send_the_call_to')}</strong>
                  <p className="bh-hint">{t('help.when_open')}</p>
                  <DestinationPicker
                    value={openDest}
                    onChange={(value) =>
                      setProfileForm({
                        ...profileForm,
                        open_destination_type: value.type,
                        open_destination_id: value.id,
                        open_destination_arg: value.arg ?? null,
                      })
                    }
                  />
                </div>
                <div className="bh-next">
                  <Button type="button" variant="secondary" viewOk onClick={() => setProfileTab('basics')}>
                    {t('text.back')}
                  </Button>
                  <Button type="button" variant="primary" onClick={() => setProfileTab('closed')}>
                    {t('text.next_when_closed')}
                  </Button>
                </div>
              </section>
            ) : null}

            {profileTab === 'closed' ? (
              <section className="bh-section">
                <div className="bh-dest">
                  <strong>{t('text.when_closed_send_the_call_to')}</strong>
                  <p className="bh-hint">{t('help.when_closed')}</p>
                  <DestinationPicker
                    value={closedDest}
                    onChange={(value) =>
                      setProfileForm({
                        ...profileForm,
                        closed_destination_type: value.type,
                        closed_destination_id: value.id,
                        closed_destination_arg: value.arg ?? null,
                      })
                    }
                  />
                </div>
                <div className="bh-next">
                  <Button type="button" variant="secondary" viewOk onClick={() => setProfileTab('open')}>
                    {t('text.back')}
                  </Button>
                </div>
              </section>
            ) : null}

            <div className="ax-form-foot">
              <Button type="button" variant="secondary" viewOk onClick={() => setEditProfile(undefined)}>
                {t('text.cancel')}
              </Button>
              <Button type="submit" variant="primary">{t('action.save_profile')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
