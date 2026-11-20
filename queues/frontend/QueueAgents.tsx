import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Toggle } from '@captaincore/ui';
import {
  canAssignSupervisorDesk,
  deskSupervises,
  type Desk,
  type ExtOpt,
  type Member,
  type SupervisorSeats,
} from './queueForm';

const RANGE_SPAN = 2000;
const PAGE_SIZE = 50;

function norm(value: string): string {
  return value.trim().toLowerCase();
}

function expandToken(token: string): string[] | null {
  const range = token.match(/^(\d{2,8})-(\d{2,8})$/);
  if (range) {
    const start = Number(range[1]);
    const end = Number(range[2]);
    if (end < start || end - start > RANGE_SPAN) {
      return null;
    }
    const width = range[1]?.length ?? 2;
    const out: string[] = [];
    for (let n = start; n <= end; n += 1) {
      out.push(String(n).padStart(width, '0'));
    }
    return out;
  }
  if (/^\d{2,8}$/.test(token)) {
    return [token];
  }
  return null;
}

function numberList(query: string): string[] | null {
  const tokens = query.split(/[\s,;]+/).map((part) => part.trim()).filter(Boolean);
  if (tokens.length === 0) {
    return null;
  }
  const numbers: string[] = [];
  for (const token of tokens) {
    const expanded = expandToken(token);
    if (expanded === null) {
      return null;
    }
    numbers.push(...expanded);
    if (numbers.length > RANGE_SPAN) {
      return null;
    }
  }
  return numbers;
}

function queryOverLimit(query: string): boolean {
  const tokens = query.split(/[\s,;]+/).map((part) => part.trim()).filter(Boolean);
  if (tokens.length === 0) {
    return false;
  }
  let count = 0;
  for (const token of tokens) {
    const range = token.match(/^(\d{2,8})-(\d{2,8})$/);
    if (range) {
      const start = Number(range[1]);
      const end = Number(range[2]);
      if (end < start) {
        return false;
      }
      count += end - start + 1;
    } else if (/^\d{2,8}$/.test(token)) {
      count += 1;
    } else {
      return false;
    }
    if (count > RANGE_SPAN) {
      return true;
    }
  }
  return false;
}

function toggleId(ids: Set<string>, id: string): Set<string> {
  const next = new Set(ids);
  if (next.has(id)) {
    next.delete(id);
  } else {
    next.add(id);
  }
  return next;
}

function toggleIds(ids: Set<string>, pageIds: string[], allOn: boolean): Set<string> {
  const next = new Set(ids);
  for (const id of pageIds) {
    if (allOn) {
      next.delete(id);
    } else {
      next.add(id);
    }
  }
  return next;
}

type Props = {
  extensions: ExtOpt[];
  members: Member[];
  seats?: SupervisorSeats | null;
  occupiedIds?: Set<string>;
  onChange: (members: Member[]) => void;
};

export function QueueAgents({ extensions, members, seats = null, occupiedIds, onChange }: Props) {
  const t = useT('queues');
  const [find, setFind] = useState('');
  const [addMode, setAddMode] = useState<'static' | 'dynamic'>('static');
  const [addDesk, setAddDesk] = useState<Desk>('agent');
  const [rosterQuery, setRosterQuery] = useState('');
  const [availPage, setAvailPage] = useState(0);
  const [rosterPage, setRosterPage] = useState(0);
  const [picked, setPicked] = useState<Set<string>>(() => new Set());
  const [pickedRoster, setPickedRoster] = useState<Set<string>>(() => new Set());
  const [openId, setOpenId] = useState<string | null>(null);
  const [missed, setMissed] = useState<string[]>([]);
  const [capHint, setCapHint] = useState(false);
  const pageCheckRef = useRef<HTMLInputElement>(null);
  const rosterCheckRef = useRef<HTMLInputElement>(null);
  const occupied = occupiedIds ?? new Set<string>();
  const maxSeats = seats?.max ?? 0;
  const usedSeats = occupied.size;
  const atCap = maxSeats > 0 && usedSeats >= maxSeats;
  const oneLeft = maxSeats > 0 && usedSeats === maxSeats - 1;

  function canTakeSeat(extensionId: string): boolean {
    return canAssignSupervisorDesk(occupied, extensionId, maxSeats);
  }

  const byId = useMemo(() => {
    const map = new Map<string, ExtOpt>();
    for (const ext of extensions) {
      map.set(ext.id, ext);
    }
    return map;
  }, [extensions]);

  const inQueue = useMemo(() => new Set(members.map((member) => member.extension_id)), [members]);
  const listed = useMemo(() => numberList(find), [find]);
  const overLimit = useMemo(() => queryOverLimit(find), [find]);
  const searching = listed !== null || find.trim() !== '';

  const unused = useMemo(() => extensions.filter((ext) => !inQueue.has(ext.id)), [extensions, inQueue]);

  const available = useMemo(() => {
    if (listed !== null) {
      const want = new Set(listed);
      return unused.filter((ext) => want.has(ext.number));
    }
    const q = norm(find);
    if (q === '') {
      return unused;
    }
    return unused.filter((ext) => `${ext.number} ${ext.display_name}`.toLowerCase().includes(q));
  }, [find, listed, unused]);

  const roster = useMemo(() => {
    const q = norm(rosterQuery);
    if (q === '') {
      return members;
    }
    return members.filter((member) => {
      const ext = byId.get(member.extension_id);
      return `${ext?.number ?? ''} ${ext?.display_name ?? ''} ${member.member_name ?? ''}`.toLowerCase().includes(q);
    });
  }, [byId, members, rosterQuery]);

  const availPages = Math.max(1, Math.ceil(available.length / PAGE_SIZE));
  const availIdx = Math.min(availPage, availPages - 1);
  const shownAvailable = available.slice(availIdx * PAGE_SIZE, availIdx * PAGE_SIZE + PAGE_SIZE);
  const rosterPages = Math.max(1, Math.ceil(roster.length / PAGE_SIZE));
  const rosterIdx = Math.min(rosterPage, rosterPages - 1);
  const rosterSlice = roster.slice(rosterIdx * PAGE_SIZE, rosterIdx * PAGE_SIZE + PAGE_SIZE);

  const pageIds = shownAvailable.map((ext) => ext.id);
  const pageAll = pageIds.length > 0 && pageIds.every((id) => picked.has(id));
  const pageSome = pageIds.some((id) => picked.has(id));
  const rosterPageIds = rosterSlice.map((member) => member.extension_id);
  const rosterPageAll = rosterPageIds.length > 0 && rosterPageIds.every((id) => pickedRoster.has(id));
  const rosterPageSome = rosterPageIds.some((id) => pickedRoster.has(id));

  useEffect(() => {
    const box = pageCheckRef.current;
    if (box) {
      box.indeterminate = pageSome && !pageAll;
    }
  }, [pageAll, pageSome]);

  useEffect(() => {
    const box = rosterCheckRef.current;
    if (box) {
      box.indeterminate = rosterPageSome && !rosterPageAll;
    }
  }, [rosterPageAll, rosterPageSome]);

  useEffect(() => {
    setPicked((prev) => {
      let changed = false;
      const next = new Set<string>();
      for (const id of prev) {
        if (inQueue.has(id)) {
          changed = true;
        } else {
          next.add(id);
        }
      }
      return changed ? next : prev;
    });
  }, [inQueue]);

  useEffect(() => {
    setPickedRoster((prev) => {
      let changed = false;
      const next = new Set<string>();
      for (const id of prev) {
        if (inQueue.has(id)) {
          next.add(id);
        } else {
          changed = true;
        }
      }
      return changed ? next : prev;
    });
  }, [inQueue]);

  function addMany(exts: ExtOpt[], misses: string[] = []): void {
    if (exts.length === 0 && misses.length === 0) {
      return;
    }
    const next = [...members];
    const added = new Set<string>();
    let blocked = false;
    for (const ext of exts) {
      if (next.some((member) => member.extension_id === ext.id)) {
        continue;
      }
      let desk = addDesk;
      if (deskSupervises(desk) && !canTakeSeat(ext.id)) {
        desk = 'agent';
        blocked = true;
      }
      next.push({
        extension_id: ext.id,
        mode: addMode,
        desk,
        penalty: 0,
        paused: false,
        member_name: ext.display_name,
        member_ringinuse: 'inherit',
      });
      added.add(ext.id);
    }
    if (blocked) {
      setCapHint(true);
    }
    onChange(next);
    setMissed(misses);
    if (added.size > 0) {
      setPicked((prev) => {
        const leftover = new Set(prev);
        for (const id of added) {
          leftover.delete(id);
        }
        return leftover;
      });
    }
    if (listed !== null) {
      setFind('');
    }
  }

  function addSelected(): void {
    const take = unused.filter((ext) => picked.has(ext.id));
    if (listed !== null) {
      const known = new Set(extensions.map((ext) => ext.number));
      const already = new Set(
        members.map((member) => byId.get(member.extension_id)?.number).filter((n): n is string => Boolean(n)),
      );
      addMany(take, listed.filter((n) => !known.has(n) && !already.has(n)));
      return;
    }
    addMany(take);
  }

  function applyFind(value: string): void {
    setFind(value);
    setMissed([]);
    setAvailPage(0);
    const nums = numberList(value);
    if (nums === null) {
      return;
    }
    const want = new Set(nums);
    setPicked((prev) => {
      const next = new Set(prev);
      for (const ext of unused) {
        if (want.has(ext.number)) {
          next.add(ext.id);
        }
      }
      return next;
    });
  }

  function removeId(id: string): void {
    onChange(members.filter((member) => member.extension_id !== id));
    if (openId === id) {
      setOpenId(null);
    }
  }

  function removeSelected(): void {
    if (pickedRoster.size === 0) {
      return;
    }
    onChange(members.filter((member) => !pickedRoster.has(member.extension_id)));
    if (openId && pickedRoster.has(openId)) {
      setOpenId(null);
    }
    setPickedRoster(new Set());
  }

  function patch(id: string, next: Partial<Member>): void {
    if (next.desk !== undefined && deskSupervises(next.desk) && !canTakeSeat(id)) {
      setCapHint(true);
      return;
    }
    onChange(members.map((member) => (member.extension_id === id ? { ...member, ...next } : member)));
  }

  const addCount = picked.size > 0 ? picked.size : 0;

  return (
    <div className="queue-agents-wrap">
      {maxSeats > 0 ? (
        <Alert tone={atCap || capHint ? 'warning' : 'info'}>
          <strong>
            {atCap
              ? t('seats.full.title', { used: usedSeats, max: maxSeats })
              : t('seats.title', { used: usedSeats, max: maxSeats })}
          </strong>
          {atCap ? <p>{t('seats.full.body', { used: usedSeats, max: maxSeats })}</p> : null}
          {atCap ? <p>{t('seats.full.next')}</p> : null}
          {!atCap && oneLeft ? <p>{t('seats.one_left')}</p> : null}
        </Alert>
      ) : null}

      <div className="queue-agents-layout">
        <section className="queue-agents-pane queue-agents-add">
          <header className="queue-agents-pane-head">
            <h3>{t('member.pane.add')}</h3>
            <span>{available.length}</span>
          </header>
          <p className="queue-lead">{t('member.find.help')}</p>
          <div className="queue-add-bar">
            <label>
              <span>{t('member.add_as')}</span>
              <select
                value={addMode}
                title={addMode === 'static' ? t('member.static.help') : t('member.dynamic.help')}
                onChange={(e) => setAddMode(e.target.value as 'static' | 'dynamic')}
              >
                <option value="static">{t('member.static')}</option>
                <option value="dynamic">{t('member.dynamic')}</option>
              </select>
            </label>
            <label>
              <span>{t('member.desk')}</span>
              <select
                value={addDesk}
                title={
                  addDesk === 'both'
                    ? t('member.desk.both.help')
                    : addDesk === 'supervisor'
                      ? t('member.desk.supervisor.help')
                      : t('member.desk.agent.help')
                }
                onChange={(e) => setAddDesk(e.target.value as Desk)}
              >
                <option value="agent">{t('member.desk.agent')}</option>
                <option value="supervisor">{t('member.desk.supervisor')}</option>
                <option value="both">{t('member.desk.both')}</option>
              </select>
            </label>
          </div>
          <label className="queue-picker-search">
            <span>{t('member.find')}</span>
            <input
              type="search"
              value={find}
              placeholder={t('member.find.ph')}
              onChange={(e) => applyFind(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  e.preventDefault();
                  addSelected();
                }
              }}
            />
          </label>
          {shownAvailable.length > 0 ? (
            <div className="queue-pick-toolbar">
              <label className="ax-check">
                <input
                  ref={pageCheckRef}
                  type="checkbox"
                  checked={pageAll}
                  onChange={() => setPicked(toggleIds(picked, pageIds, pageAll))}
                />
                <span>{t('member.select.page')}</span>
              </label>
              {available.length > pageIds.length ? (
                <Button type="button" variant="ghost" onClick={() => setPicked(new Set(available.map((ext) => ext.id)))}>
                  {t('member.select.all', { count: String(available.length) })}
                </Button>
              ) : null}
              {picked.size > 0 ? (
                <Button type="button" variant="ghost" onClick={() => setPicked(new Set())}>
                  {t('member.select.clear')}
                </Button>
              ) : null}
              <Button type="button" variant="primary" disabled={addCount === 0} onClick={addSelected}>
                {addCount > 0 ? t('member.add.selected', { count: String(addCount) }) : t('member.add')}
              </Button>
            </div>
          ) : null}
          <ul className="queue-agent-list" aria-label={t('member.pane.add')}>
            {shownAvailable.length === 0 ? (
              <li className="queue-agent-empty">
                {searching
                  ? overLimit
                    ? t('member.find.range', { max: String(RANGE_SPAN) })
                    : t('member.find.none')
                  : t('member.available.none')}
              </li>
            ) : (
              shownAvailable.map((ext) => (
                <li key={ext.id}>
                  <label className={`queue-pick-row${picked.has(ext.id) ? ' is-picked' : ''}`}>
                    <input
                      type="checkbox"
                      checked={picked.has(ext.id)}
                      onChange={() => setPicked(toggleId(picked, ext.id))}
                    />
                    <span className="queue-pick-ext">
                      <strong>{ext.number}</strong>
                      <span>{ext.display_name}</span>
                    </span>
                  </label>
                </li>
              ))
            )}
          </ul>
          {availPages > 1 ? (
            <div className="queue-agents-pager">
              <Button type="button" variant="ghost" disabled={availIdx === 0} onClick={() => setAvailPage((p) => Math.max(0, p - 1))}>
                {t('member.page.prev')}
              </Button>
              <span>
                {t('member.page.status', {
                  from: String(availIdx * PAGE_SIZE + 1),
                  to: String(Math.min(available.length, availIdx * PAGE_SIZE + PAGE_SIZE)),
                  total: String(available.length),
                })}
              </span>
              <Button type="button" variant="ghost" disabled={availIdx >= availPages - 1} onClick={() => setAvailPage((p) => p + 1)}>
                {t('member.page.next')}
              </Button>
            </div>
          ) : null}
          {missed.length > 0 ? <p className="queue-lead queue-agents-note">{t('member.missing', { numbers: missed.slice(0, 12).join(', ') })}</p> : null}
        </section>

        <section className="queue-agents-pane queue-agents-roster">
          <header className="queue-agents-pane-head">
            <h3>{t('member.pane.roster')}</h3>
            <span>{members.length}</span>
          </header>
          {members.length === 0 ? <p className="queue-lead">{t('member.none')}</p> : (
            <>
              <input
                className="queue-roster-search"
                type="search"
                value={rosterQuery}
                placeholder={t('member.roster.ph')}
                onChange={(e) => {
                  setRosterQuery(e.target.value);
                  setRosterPage(0);
                }}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') {
                    e.preventDefault();
                  }
                }}
              />
              {pickedRoster.size > 0 ? (
                <div className="queue-pick-toolbar">
                  <Button type="button" variant="ghost" onClick={removeSelected}>
                    {t('member.remove.selected', { count: String(pickedRoster.size) })}
                  </Button>
                </div>
              ) : null}
              {roster.length === 0 ? <p className="queue-lead">{t('member.roster.none')}</p> : (
                <>
                  <div className="queue-agent-table-wrap">
                    <table className="queue-agent-table">
                      <thead>
                        <tr>
                          <th className="queue-agent-check">
                            <input
                              ref={rosterCheckRef}
                              type="checkbox"
                              checked={rosterPageAll}
                              aria-label={t('member.select.page')}
                              onChange={() => setPickedRoster(toggleIds(pickedRoster, rosterPageIds, rosterPageAll))}
                            />
                          </th>
                          <th>{t('member.col.extension')}</th>
                          <th>{t('member.col.type')}</th>
                          <th>{t('member.col.desk')}</th>
                          <th title={t('member.penalty.help')}>{t('member.col.penalty')}</th>
                          <th><span className="ax-visually-hidden">{t('member.col.actions')}</span></th>
                        </tr>
                      </thead>
                      <tbody>
                        {rosterSlice.map((member) => {
                          const ext = byId.get(member.extension_id);
                          const open = openId === member.extension_id;
                          return (
                            <Fragment key={member.extension_id}>
                              <tr className={pickedRoster.has(member.extension_id) ? 'is-picked' : undefined}>
                                <td className="queue-agent-check">
                                  <input
                                    type="checkbox"
                                    checked={pickedRoster.has(member.extension_id)}
                                    aria-label={ext?.number ?? member.extension_id}
                                    onChange={() => setPickedRoster(toggleId(pickedRoster, member.extension_id))}
                                  />
                                </td>
                                <td>
                                  <strong>{ext?.number ?? member.extension_id}</strong>
                                  <span>{ext?.display_name ?? member.member_name}</span>
                                </td>
                                <td>
                                  <select
                                    value={member.mode}
                                    aria-label={t('member.col.type')}
                                    onChange={(e) => patch(member.extension_id, { mode: e.target.value as 'static' | 'dynamic' })}
                                  >
                                    <option value="static">{t('member.static')}</option>
                                    <option value="dynamic">{t('member.dynamic')}</option>
                                  </select>
                                </td>
                                <td>
                                  <select
                                    value={member.desk}
                                    aria-label={t('member.col.desk')}
                                    title={!canTakeSeat(member.extension_id) ? t('seats.option.locked') : undefined}
                                    onChange={(e) => patch(member.extension_id, { desk: e.target.value as Desk })}
                                  >
                                    <option value="agent">{t('member.desk.agent')}</option>
                                    <option value="supervisor" disabled={!canTakeSeat(member.extension_id)}>{t('member.desk.supervisor')}</option>
                                    <option value="both" disabled={!canTakeSeat(member.extension_id)}>{t('member.desk.both')}</option>
                                  </select>
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min={0}
                                    max={100}
                                    value={member.penalty}
                                    aria-label={t('member.penalty')}
                                    title={t('member.penalty.help')}
                                    onChange={(e) => patch(member.extension_id, { penalty: Number(e.target.value) })}
                                    onKeyDown={(e) => {
                                      if (e.key === 'Enter') {
                                        e.preventDefault();
                                      }
                                    }}
                                  />
                                </td>
                                <td className="queue-agent-row-actions">
                                  <Button type="button" variant="ghost" onClick={() => setOpenId(open ? null : member.extension_id)}>
                                    {open ? t('member.less') : t('member.more')}
                                  </Button>
                                  <Button type="button" variant="ghost" onClick={() => removeId(member.extension_id)}>{t('member.remove')}</Button>
                                </td>
                              </tr>
                              {open ? (
                                <tr className="queue-agent-more">
                                  <td colSpan={6}>
                                    <Fields compact>
                                      <Field name={`mname-${member.extension_id}`} label={t('member.name')} help={t('member.name.help')}>
                                        <input value={member.member_name ?? ''} onChange={(e) => patch(member.extension_id, { member_name: e.target.value })} />
                                      </Field>
                                      <Field name={`mring-${member.extension_id}`} label={t('member.ring')} help={t('member.ring.help')}>
                                        <select value={member.member_ringinuse || 'inherit'} onChange={(e) => patch(member.extension_id, { member_ringinuse: e.target.value })}>
                                          <option value="inherit">{t('member.ring.inherit')}</option>
                                          <option value="yes">{t('member.ring.yes')}</option>
                                          <option value="no">{t('member.ring.no')}</option>
                                        </select>
                                      </Field>
                                      <Field name={`mpause-${member.extension_id}`} label={t('member.paused')} help={t('member.paused.help')}>
                                        <Toggle checked={Boolean(member.paused)} onChange={(paused) => patch(member.extension_id, { paused })} />
                                      </Field>
                                    </Fields>
                                  </td>
                                </tr>
                              ) : null}
                            </Fragment>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                  {rosterPages > 1 ? (
                    <div className="queue-agents-pager">
                      <Button type="button" variant="ghost" disabled={rosterIdx === 0} onClick={() => setRosterPage((p) => Math.max(0, p - 1))}>
                        {t('member.page.prev')}
                      </Button>
                      <span>
                        {t('member.page.status', {
                          from: String(rosterIdx * PAGE_SIZE + 1),
                          to: String(Math.min(roster.length, rosterIdx * PAGE_SIZE + PAGE_SIZE)),
                          total: String(roster.length),
                        })}
                      </span>
                      <Button type="button" variant="ghost" disabled={rosterIdx >= rosterPages - 1} onClick={() => setRosterPage((p) => p + 1)}>
                        {t('member.page.next')}
                      </Button>
                    </div>
                  ) : null}
                </>
              )}
            </>
          )}
        </section>
      </div>
    </div>
  );
}
