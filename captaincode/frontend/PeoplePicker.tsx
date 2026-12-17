import { useEffect, useMemo, useRef, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Button } from '@captaincore/ui';
import type { Person, PersonRole, Pick } from './codeTypes';

const PAGE_SIZE = 50;
const RANGE_SPAN = 2000;

/** "1001-1099", "1001, 1005 1010" → numbers; anything else → null (then it is a name search). */
function numberList(query: string): string[] | null {
  const tokens = query.split(/[\s,;]+/).map((x) => x.trim()).filter(Boolean);
  if (tokens.length === 0) {
    return null;
  }
  const out: string[] = [];
  for (const token of tokens) {
    const range = token.match(/^(\d{2,8})-(\d{2,8})$/);
    if (range) {
      const start = Number(range[1]);
      const end = Number(range[2]);
      if (end < start || end - start > RANGE_SPAN) {
        return null;
      }
      for (let n = start; n <= end; n += 1) {
        out.push(String(n).padStart(range[1].length, '0'));
      }
    } else if (/^\d{2,8}$/.test(token)) {
      out.push(token);
    } else {
      return null;
    }
  }
  return tokens.length > 1 || out.length > 1 ? out : null;
}

function matches(e: Pick, q: string, list: Set<string> | null): boolean {
  if (list) {
    return list.has(e.number);
  }
  const n = q.trim().toLowerCase();
  return n === '' || e.number.includes(n) || e.name.toLowerCase().includes(n);
}

/**
 * Choose people for a role in bulk, built for organizations with 1,000+ extensions (same style as
 * choosing queue agents): teams first (one click covers a department), then extensions with search by
 * name or number, number ranges (1001-1099) and lists (1001, 1005), select the page or every match,
 * and a chosen list with its own search, paging and bulk remove.
 */
export function PeoplePicker({ role, people, onChange, extensions, teams, readOnly }: {
  role: PersonRole;
  people: Person[];
  onChange: (next: Person[]) => void;
  extensions: Pick[];
  teams: { id: string; name: string }[];
  readOnly?: boolean;
}) {
  const t = useT('captaincode');
  const mine = people.filter((p) => p.role === role);
  const chosenTeams = new Set(mine.filter((p) => p.kind === 'team').map((p) => p.ref_id));
  const chosenExt = new Set(mine.filter((p) => p.kind === 'extension').map((p) => p.ref_id));
  const others = people.filter((p) => p.role !== role);

  const [find, setFind] = useState('');
  const [picked, setPicked] = useState<Set<string>>(new Set());
  const [page, setPage] = useState(0);
  const [rosterFind, setRosterFind] = useState('');
  const [rosterPicked, setRosterPicked] = useState<Set<string>>(new Set());
  const [rosterPage, setRosterPage] = useState(0);
  const pageCheck = useRef<HTMLInputElement>(null);

  const byId = useMemo(() => new Map(extensions.map((e) => [e.id, e])), [extensions]);
  const teamSize = useMemo(() => {
    const m = new Map<string, number>();
    for (const e of extensions) {
      if (e.team_id) {
        m.set(e.team_id, (m.get(e.team_id) ?? 0) + 1);
      }
    }
    return m;
  }, [extensions]);
  const coveredByTeam = (e: Pick) => !!e.team_id && chosenTeams.has(e.team_id);

  const list = numberList(find);
  const available = extensions.filter((e) => !chosenExt.has(e.id) && matches(e, find, list ? new Set(list) : null));
  const pages = Math.max(1, Math.ceil(available.length / PAGE_SIZE));
  const pageIdx = Math.min(page, pages - 1);
  const shown = available.slice(pageIdx * PAGE_SIZE, pageIdx * PAGE_SIZE + PAGE_SIZE);
  const pageIds = shown.map((e) => e.id);
  const pageAll = pageIds.length > 0 && pageIds.every((id) => picked.has(id));
  const pageSome = pageIds.some((id) => picked.has(id));

  const rosterList = numberList(rosterFind);
  const roster = [...chosenExt].map((id) => byId.get(id)).filter((e): e is Pick => !!e).filter((e) => matches(e, rosterFind, rosterList ? new Set(rosterList) : null));
  const rosterPages = Math.max(1, Math.ceil(roster.length / PAGE_SIZE));
  const rosterIdx = Math.min(rosterPage, rosterPages - 1);
  const rosterShown = roster.slice(rosterIdx * PAGE_SIZE, rosterIdx * PAGE_SIZE + PAGE_SIZE);

  const total = new Set([...extensions.filter(coveredByTeam).map((e) => e.id), ...chosenExt]).size;

  useEffect(() => {
    if (pageCheck.current) {
      pageCheck.current.indeterminate = pageSome && !pageAll;
    }
  }, [pageSome, pageAll]);

  function emit(nextTeams: Set<string>, nextExt: Set<string>): void {
    onChange([
      ...others,
      ...[...nextTeams].map((ref_id) => ({ role, kind: 'team' as const, ref_id })),
      ...[...nextExt].map((ref_id) => ({ role, kind: 'extension' as const, ref_id })),
    ]);
  }

  function addPicked(): void {
    const next = new Set(chosenExt);
    picked.forEach((id) => next.add(id));
    emit(chosenTeams, next);
    setPicked(new Set());
  }

  return (
    <div className="cc-picker">
      <p className="cc-picker__summary">
        <strong>{t('picker.total', { n: total })}</strong> · {t('picker.parts', { teams: chosenTeams.size, ext: chosenExt.size })}
      </p>

      {teams.length ? (
        <fieldset className="cc-picker__teams" disabled={readOnly}>
          <legend>{t('picker.teams')}</legend>
          {teams.map((team) => (
            <label key={team.id} className={`cc-team${chosenTeams.has(team.id) ? ' is-on' : ''}`}>
              <input
                type="checkbox"
                checked={chosenTeams.has(team.id)}
                onChange={() => {
                  const next = new Set(chosenTeams);
                  next.has(team.id) ? next.delete(team.id) : next.add(team.id);
                  emit(next, chosenExt);
                }}
              />
              <span>{team.name}</span>
              <span className="cc-muted">{t('picker.team_size', { n: teamSize.get(team.id) ?? 0 })}</span>
            </label>
          ))}
        </fieldset>
      ) : null}

      <div className="cc-picker__panes">
        <section className="cc-picker__pane">
          <h5>{t('picker.add_title')}</h5>
          <input
            type="search"
            value={find}
            placeholder={t('picker.find_ph')}
            aria-label={t('picker.find_ph')}
            disabled={readOnly}
            onChange={(e) => {
              setFind(e.target.value);
              setPage(0);
            }}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                if (picked.size) {
                  addPicked();
                }
              }
            }}
          />
          {shown.length ? (
            <div className="cc-inline cc-picker__bar">
              <label>
                <input ref={pageCheck} type="checkbox" checked={pageAll} disabled={readOnly} onChange={() => {
                  const next = new Set(picked);
                  pageIds.forEach((id) => (pageAll ? next.delete(id) : next.add(id)));
                  setPicked(next);
                }} /> {t('picker.select_page')}
              </label>
              {available.length > shown.length ? (
                <Button type="button" variant="ghost" disabled={readOnly} onClick={() => setPicked(new Set(available.map((e) => e.id)))}>
                  {t('picker.select_all', { n: available.length })}
                </Button>
              ) : null}
              <Button variant="primary" type="button" disabled={readOnly || picked.size === 0} onClick={addPicked}>
                {picked.size ? t('picker.add_n', { n: picked.size }) : t('picker.add')}
              </Button>
            </div>
          ) : null}
          <ul className="cc-picker__list">
            {shown.length === 0 ? <li className="cc-muted">{find ? t('picker.none_found') : t('picker.all_chosen')}</li> : null}
            {shown.map((e) => (
              <li key={e.id}>
                <label className={picked.has(e.id) ? 'is-picked' : undefined}>
                  <input type="checkbox" checked={picked.has(e.id)} disabled={readOnly} onChange={() => {
                    const next = new Set(picked);
                    next.has(e.id) ? next.delete(e.id) : next.add(e.id);
                    setPicked(next);
                  }} />
                  <strong>{e.number}</strong> <span>{e.name}</span>
                  {coveredByTeam(e) ? <span className="cc-muted"> · {t('picker.via_team')}</span> : null}
                </label>
              </li>
            ))}
          </ul>
          {pages > 1 ? (
            <div className="cc-inline cc-picker__pager">
              <Button type="button" variant="ghost" disabled={pageIdx === 0} onClick={() => setPage(pageIdx - 1)}>{t('picker.prev')}</Button>
              <span>{t('picker.range', { from: pageIdx * PAGE_SIZE + 1, to: Math.min(available.length, (pageIdx + 1) * PAGE_SIZE), total: available.length })}</span>
              <Button type="button" variant="ghost" disabled={pageIdx >= pages - 1} onClick={() => setPage(pageIdx + 1)}>{t('picker.next')}</Button>
            </div>
          ) : null}
        </section>

        <section className="cc-picker__pane">
          <h5>{t('picker.chosen_title', { n: chosenExt.size })}</h5>
          {chosenExt.size === 0 ? <p className="cc-muted">{t('picker.chosen_none')}</p> : (
            <>
              <input type="search" value={rosterFind} placeholder={t('picker.find_ph')} aria-label={t('picker.find_chosen')} onChange={(e) => { setRosterFind(e.target.value); setRosterPage(0); }} />
              {rosterPicked.size ? (
                <div className="cc-inline cc-picker__bar">
                  <Button type="button" variant="ghost" disabled={readOnly} onClick={() => {
                    const next = new Set(chosenExt);
                    rosterPicked.forEach((id) => next.delete(id));
                    emit(chosenTeams, next);
                    setRosterPicked(new Set());
                  }}>
                    {t('picker.remove_n', { n: rosterPicked.size })}
                  </Button>
                </div>
              ) : null}
              <ul className="cc-picker__list">
                {rosterShown.map((e) => (
                  <li key={e.id}>
                    <label className={rosterPicked.has(e.id) ? 'is-picked' : undefined}>
                      <input type="checkbox" checked={rosterPicked.has(e.id)} disabled={readOnly} onChange={() => {
                        const next = new Set(rosterPicked);
                        next.has(e.id) ? next.delete(e.id) : next.add(e.id);
                        setRosterPicked(next);
                      }} />
                      <strong>{e.number}</strong> <span>{e.name}</span>
                    </label>
                  </li>
                ))}
              </ul>
              {rosterPages > 1 ? (
                <div className="cc-inline cc-picker__pager">
                  <Button type="button" variant="ghost" disabled={rosterIdx === 0} onClick={() => setRosterPage(rosterIdx - 1)}>{t('picker.prev')}</Button>
                  <span>{t('picker.range', { from: rosterIdx * PAGE_SIZE + 1, to: Math.min(roster.length, (rosterIdx + 1) * PAGE_SIZE), total: roster.length })}</span>
                  <Button type="button" variant="ghost" disabled={rosterIdx >= rosterPages - 1} onClick={() => setRosterPage(rosterIdx + 1)}>{t('picker.next')}</Button>
                </div>
              ) : null}
            </>
          )}
        </section>
      </div>
    </div>
  );
}
