import type { FormEvent, ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { Button, DestinationPicker, Field, Fields, TabPanel, Tabs, Toggle } from '@captaincore/ui';
import {
  announceAdvancedOpen,
  helpFor,
  ringingAdvancedOpen,
  splitEmptyModes,
  type FormState,
  type Named,
  type Opt,
} from './queueForm';

function Section({ title, hint, children }: { title: string; hint: string; children: ReactNode }) {
  return (
    <section className="queue-section">
      <header>
        <h3>{title}</h3>
        <p>{hint}</p>
      </header>
      {children}
    </section>
  );
}

function More({ title, hint, open, children }: { title: string; hint: string; open?: boolean; children: ReactNode }) {
  return (
    <details className="queue-more" defaultOpen={open}>
      <summary>
        <span>{title}</span>
        <small>{hint}</small>
      </summary>
      <div className="queue-more-body">{children}</div>
    </details>
  );
}

function EmptySelect({
  name,
  value,
  modes,
  onChange,
}: {
  name: string;
  value: string;
  modes: Opt[];
  onChange: (value: string) => void;
}) {
  const t = useT('queues');
  const { common, advanced } = splitEmptyModes(modes);
  return (
    <select name={name} value={value} onChange={(e) => onChange(e.target.value)}>
      <optgroup label={t('empty.common')}>
        {common.map((item) => (
          <option key={item.id} value={item.id}>{item.label}</option>
        ))}
      </optgroup>
      {advanced.length > 0 ? (
        <optgroup label={t('empty.advanced')}>
          {advanced.map((item) => (
            <option key={item.id} value={item.id}>{item.label}</option>
          ))}
        </optgroup>
      ) : null}
    </select>
  );
}

type Props = {
  form: FormState;
  setForm: (form: FormState) => void;
  tab: string;
  setTab: (tab: string) => void;
  creating: boolean;
  busy: boolean;
  strategies: Opt[];
  emptyModes: Opt[];
  recordingModes: Opt[];
  autopauseModes: Opt[];
  holdAnnounce: Opt[];
  positionAnnounce: Opt[];
  moh: Named[];
  prompts: Named[];
  onSubmit: (event: FormEvent) => void;
  onDelete?: () => void;
  onCancel?: () => void;
};

export function QueueSettingsForm({
  form,
  setForm,
  tab,
  setTab,
  creating,
  busy,
  strategies,
  emptyModes,
  recordingModes,
  autopauseModes,
  holdAnnounce,
  positionAnnounce,
  moh,
  prompts,
  onSubmit,
  onDelete,
  onCancel,
}: Props) {
  const t = useT('queues');
  const tabs = [
    { id: 'general', label: t('tab.general') },
    { id: 'callers', label: t('tab.callers') },
    { id: 'ringing', label: t('tab.ringing') },
    { id: 'announce', label: t('tab.announce') },
    { id: 'failover', label: t('tab.failover') },
  ];

  return (
    <form className="queue-form" onSubmit={onSubmit}>
      <Tabs className="queue-tabs" tabs={tabs} current={tab} onChange={setTab} aria-label={t('page.title')} />

      <TabPanel id="general" current={tab}>
        <Section title={t('group.identity')} hint={t('group.identity.hint')}>
          <Fields compact>
            <Field name="name" label={t('field.name')} help={t('field.name.help')}>
              <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
            </Field>
            <Field name="number" label={t('field.number')} help={t('field.number.help')}>
              <input value={form.number} onChange={(e) => setForm({ ...form, number: e.target.value })} required pattern="[0-9]{2,8}" />
            </Field>
            <Field name="strategy" label={t('field.strategy')} help={helpFor(strategies, form.strategy, t('field.strategy.help'))}>
              <select value={form.strategy} onChange={(e) => setForm({ ...form, strategy: e.target.value })}>
                {strategies.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
              </select>
            </Field>
            <Field name="enabled" label={t('field.enabled')} help={t('field.enabled.help')}>
              <Toggle checked={form.enabled} onChange={(enabled) => setForm({ ...form, enabled })} />
            </Field>
          </Fields>
        </Section>
        <Section title={t('group.display')} hint={t('group.display.hint')}>
          <Fields compact>
            <Field name="cid" label={t('field.cid')} help={t('field.cid.help')}>
              <input value={form.cid_prefix} onChange={(e) => setForm({ ...form, cid_prefix: e.target.value })} placeholder={t('placeholder.sales')} />
            </Field>
            <Field name="weight" label={t('field.weight')} help={t('field.weight.help')}>
              <input type="number" min={0} max={10} value={form.weight} onChange={(e) => setForm({ ...form, weight: Number(e.target.value) })} />
            </Field>
            <Field name="recording" label={t('field.recording')} help={helpFor(recordingModes, form.recording, t('field.recording.help'))}>
              <select value={form.recording} onChange={(e) => setForm({ ...form, recording: e.target.value })}>
                {recordingModes.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
              </select>
            </Field>
          </Fields>
        </Section>
      </TabPanel>

      <TabPanel id="callers" current={tab}>
        <Section title={t('group.waiting')} hint={t('group.waiting.hint')}>
          <Fields compact>
            <Field name="moh" label={t('field.moh')} help={t('field.moh.help')}>
              <select value={form.moh_class_id} onChange={(e) => setForm({ ...form, moh_class_id: e.target.value })}>
                <option value="">{t('none')}</option>
                {moh.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
              </select>
            </Field>
            <Field name="answer" label={t('field.answer')} help={t('field.answer.help')}>
              <Toggle checked={form.answer} onChange={(answer) => setForm({ ...form, answer })} />
            </Field>
            <Field name="ringinstead" label={t('field.ringinstead')} help={t('field.ringinstead.help')}>
              <Toggle checked={form.ring_instead} onChange={(ring_instead) => setForm({ ...form, ring_instead })} />
            </Field>
          </Fields>
        </Section>
        <Section title={t('group.capacity')} hint={t('group.capacity.hint')}>
          <Fields compact>
            <Field name="maxwait" label={t('field.maxwait')} help={t('field.maxwait.help')}>
              <input type="number" min={0} value={form.max_wait} onChange={(e) => setForm({ ...form, max_wait: Number(e.target.value) })} />
            </Field>
            <Field name="maxlen" label={t('field.maxlen')} help={t('field.maxlen.help')}>
              <input type="number" min={0} value={form.maxlen} onChange={(e) => setForm({ ...form, maxlen: Number(e.target.value) })} />
            </Field>
            <Field name="joinempty" label={t('field.joinempty')} help={helpFor(emptyModes, form.joinempty, t('field.joinempty.help'))}>
              <EmptySelect name="joinempty" value={form.joinempty} modes={emptyModes} onChange={(joinempty) => setForm({ ...form, joinempty })} />
            </Field>
            <Field name="leaveempty" label={t('field.leaveempty')} help={helpFor(emptyModes, form.leavewhenempty, t('field.leaveempty.help'))}>
              <EmptySelect name="leaveempty" value={form.leavewhenempty} modes={emptyModes} onChange={(leavewhenempty) => setForm({ ...form, leavewhenempty })} />
            </Field>
            <Field name="service" label={t('field.service')} help={t('field.service.help')}>
              <input type="number" min={1} value={form.servicelevel} onChange={(e) => setForm({ ...form, servicelevel: Number(e.target.value) })} />
            </Field>
          </Fields>
        </Section>
      </TabPanel>

      <TabPanel id="ringing" current={tab}>
        <Section title={t('group.offer')} hint={t('group.offer.hint')}>
          <Fields compact>
            <Field name="timeout" label={t('field.timeout')} help={t('field.timeout.help')}>
              <input type="number" min={5} max={300} value={form.timeout} onChange={(e) => setForm({ ...form, timeout: Number(e.target.value) })} />
            </Field>
            <Field name="retry" label={t('field.retry')} help={t('field.retry.help')}>
              <input type="number" min={0} max={60} value={form.retry} onChange={(e) => setForm({ ...form, retry: Number(e.target.value) })} />
            </Field>
            <Field name="wrap" label={t('field.wrap')} help={t('field.wrap.help')}>
              <input type="number" min={0} value={form.wrapuptime} onChange={(e) => setForm({ ...form, wrapuptime: Number(e.target.value) })} />
            </Field>
            <Field name="ringinuse" label={t('field.ringinuse')} help={t('field.ringinuse.help')}>
              <Toggle checked={form.ringinuse} onChange={(ringinuse) => setForm({ ...form, ringinuse })} />
            </Field>
            <Field name="timeoutrestart" label={t('field.timeoutrestart')} help={t('field.timeoutrestart.help')}>
              <Toggle checked={form.timeoutrestart} onChange={(timeoutrestart) => setForm({ ...form, timeoutrestart })} />
            </Field>
            <Field name="memberdelay" label={t('field.memberdelay')} help={t('field.memberdelay.help')}>
              <input type="number" min={0} max={60} value={form.memberdelay} onChange={(e) => setForm({ ...form, memberdelay: Number(e.target.value) })} />
            </Field>
          </Fields>
        </Section>
        <More title={t('group.more')} hint={t('group.more.ringing')} open={ringingAdvancedOpen(form)}>
          <Section title={t('group.missed')} hint={t('group.missed.hint')}>
            <Fields compact>
              <Field name="autopause" label={t('field.autopause')} help={helpFor(autopauseModes, form.autopause, t('field.autopause.help'))}>
                <select value={form.autopause} onChange={(e) => setForm({ ...form, autopause: e.target.value })}>
                  {autopauseModes.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
                </select>
              </Field>
              <Field name="autopausebusy" label={t('field.autopausebusy')} help={t('field.autopausebusy.help')}>
                <Toggle checked={form.autopausebusy} onChange={(autopausebusy) => setForm({ ...form, autopausebusy })} />
              </Field>
              <Field name="autopauseunavail" label={t('field.autopauseunavail')} help={t('field.autopauseunavail.help')}>
                <Toggle checked={form.autopauseunavail} onChange={(autopauseunavail) => setForm({ ...form, autopauseunavail })} />
              </Field>
              <Field name="autopausedelay" label={t('field.autopausedelay')} help={t('field.autopausedelay.help')}>
                <input type="number" min={0} max={300} value={form.autopausedelay} onChange={(e) => setForm({ ...form, autopausedelay: Number(e.target.value) })} />
              </Field>
            </Fields>
          </Section>
          <Section title={t('group.penalty')} hint={t('group.penalty.hint')}>
            <Fields compact>
              <Field name="penaltywait" label={t('field.penaltywait')} help={t('field.penaltywait.help')}>
                <input type="number" min={0} value={form.penalty_wait} onChange={(e) => setForm({ ...form, penalty_wait: Number(e.target.value) })} />
              </Field>
              <Field name="penaltymin" label={t('field.penaltymin')} help={t('field.penaltymin.help')}>
                <input type="number" min={0} max={100} value={form.penalty_min} onChange={(e) => setForm({ ...form, penalty_min: Number(e.target.value) })} />
              </Field>
              <Field name="penaltymembers" label={t('field.penaltymembers')} help={t('field.penaltymembers.help')}>
                <input type="number" min={0} max={100} value={form.penaltymemberslimit} onChange={(e) => setForm({ ...form, penaltymemberslimit: Number(e.target.value) })} />
              </Field>
            </Fields>
          </Section>
        </More>
      </TabPanel>

      <TabPanel id="announce" current={tab}>
        <Section title={t('group.announce')} hint={t('group.announce.hint')}>
          <Fields compact>
            <Field name="joinprompt" label={t('field.joinprompt')} help={t('field.joinprompt.help')}>
              <select value={form.announce_prompt_id} onChange={(e) => setForm({ ...form, announce_prompt_id: e.target.value })}>
                <option value="">{t('none')}</option>
                {prompts.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
              </select>
            </Field>
            <Field name="position" label={t('field.position')} help={helpFor(positionAnnounce, form.announce_position, t('field.position.help'))}>
              <select value={form.announce_position} onChange={(e) => setForm({ ...form, announce_position: e.target.value })}>
                {positionAnnounce.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
              </select>
            </Field>
            <Field name="holdannounce" label={t('field.holdannounce')} help={helpFor(holdAnnounce, form.announce_holdtime, t('field.holdannounce.help'))}>
              <select value={form.announce_holdtime} onChange={(e) => setForm({ ...form, announce_holdtime: e.target.value })}>
                {holdAnnounce.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
              </select>
            </Field>
            <Field name="frequency" label={t('field.frequency')} help={t('field.frequency.help')}>
              <input type="number" min={0} value={form.announce_frequency} onChange={(e) => setForm({ ...form, announce_frequency: Number(e.target.value) })} />
            </Field>
          </Fields>
        </Section>
        <More title={t('group.announce.more')} hint={t('group.announce.more.hint')} open={announceAdvancedOpen(form)}>
          <Fields compact>
            <Field name="positionlimit" label={t('field.positionlimit')} help={t('field.positionlimit.help')}>
              <input type="number" min={0} max={100} value={form.announce_position_limit} onChange={(e) => setForm({ ...form, announce_position_limit: Number(e.target.value) })} />
            </Field>
            <Field name="minfrequency" label={t('field.minfrequency')} help={t('field.minfrequency.help')}>
              <input type="number" min={0} value={form.min_announce_frequency} onChange={(e) => setForm({ ...form, min_announce_frequency: Number(e.target.value) })} />
            </Field>
            <Field name="roundseconds" label={t('field.roundseconds')} help={t('field.roundseconds.help')}>
              <input type="number" min={0} max={60} value={form.announce_round_seconds} onChange={(e) => setForm({ ...form, announce_round_seconds: Number(e.target.value) })} />
            </Field>
            <Field name="firstuser" label={t('field.firstuser')} help={t('field.firstuser.help')}>
              <Toggle checked={form.announce_to_first_user} onChange={(announce_to_first_user) => setForm({ ...form, announce_to_first_user })} />
            </Field>
            <Field name="periodic" label={t('field.periodic')} help={t('field.periodic.help')}>
              <select value={form.periodic_announce_prompt_id} onChange={(e) => setForm({ ...form, periodic_announce_prompt_id: e.target.value })}>
                <option value="">{t('none')}</option>
                {prompts.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
              </select>
            </Field>
            <Field name="periodicfrequency" label={t('field.periodicfrequency')} help={t('field.periodicfrequency.help')}>
              <input type="number" min={0} value={form.periodic_announce_frequency} onChange={(e) => setForm({ ...form, periodic_announce_frequency: Number(e.target.value) })} />
            </Field>
            <Field name="relativeperiodic" label={t('field.relativeperiodic')} help={t('field.relativeperiodic.help')}>
              <Toggle checked={form.relative_periodic_announce} onChange={(relative_periodic_announce) => setForm({ ...form, relative_periodic_announce })} />
            </Field>
            <Field name="randomperiodic" label={t('field.randomperiodic')} help={t('field.randomperiodic.help')}>
              <Toggle checked={form.random_periodic_announce} onChange={(random_periodic_announce) => setForm({ ...form, random_periodic_announce })} />
            </Field>
            <Field name="reporthold" label={t('field.reporthold')} help={t('field.reporthold.help')}>
              <Toggle checked={form.reportholdtime} onChange={(reportholdtime) => setForm({ ...form, reportholdtime })} />
            </Field>
            <Field name="agentprompt" label={t('field.agentprompt')} help={t('field.agentprompt.help')}>
              <select value={form.agent_announce_prompt_id} onChange={(e) => setForm({ ...form, agent_announce_prompt_id: e.target.value })}>
                <option value="">{t('none')}</option>
                {prompts.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
              </select>
            </Field>
          </Fields>
        </More>
      </TabPanel>

      <TabPanel id="failover" current={tab}>
        <Section title={t('group.failover')} hint={t('group.failover.hint')}>
          <Fields compact>
            <Field name="dest-timeout" label={t('dest.timeout')} help={t('dest.timeout.help')}>
              <DestinationPicker value={form.dest_timeout} onChange={(dest_timeout) => setForm({ ...form, dest_timeout })} />
            </Field>
            <Field name="dest-full" label={t('dest.full')} help={t('dest.full.help')}>
              <DestinationPicker value={form.dest_full} onChange={(dest_full) => setForm({ ...form, dest_full })} />
            </Field>
            <Field name="dest-empty" label={t('dest.empty')} help={t('dest.empty.help')}>
              <DestinationPicker value={form.dest_empty} onChange={(dest_empty) => setForm({ ...form, dest_empty })} />
            </Field>
            <Field name="exitkey" label={t('field.exitkey')} help={t('field.exitkey.help')}>
              <input maxLength={1} value={form.exit_key} onChange={(e) => setForm({ ...form, exit_key: e.target.value })} />
            </Field>
            <Field name="dest-key" label={t('dest.key')} help={t('dest.key.help')}>
              <DestinationPicker value={form.dest_key} onChange={(dest_key) => setForm({ ...form, dest_key })} />
            </Field>
          </Fields>
        </Section>
      </TabPanel>

      <div className="ax-page-foot">
        {!creating && onDelete ? (
          <Button type="button" variant="danger" className="is-start" onClick={onDelete} disabled={busy}>{t('action.delete')}</Button>
        ) : null}
        {onCancel ? (
          <Button type="button" viewOk onClick={onCancel} disabled={busy}>{t('action.back')}</Button>
        ) : null}
        <Button type="submit" variant="primary" disabled={busy}>
          {creating ? t('action.create') : t('action.save')}
        </Button>
      </div>
    </form>
  );
}
