import { useCallback, useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { useToast } from '@captaincore/ui';
import { GridFooter, PAGE_SIZES, SearchBox } from './grid';
import { backupTitle, field, mappedName, type Item } from './rows';

const STORE = 'captainimport.grid.size';

function savedSize(): number {
  const n = Number(window.localStorage.getItem(STORE) ?? 50);
  return PAGE_SIZES.includes(n) ? n : 50;
}

/** One short line under a team, only when it changes what happens; never a status pill or notes list. */
function teamHint(item: Item): string | null {
  const codes = (item.issues ?? []).map((i) => i.code);
  if (codes.includes('builtin_group')) {
    return 'teams.hint.everyone';
  }
  if (codes.includes('duplicate_team_name')) {
    return 'teams.hint.duplicate';
  }
  if (codes.includes('seeded_team_match')) {
    return 'teams.hint.existing';
  }
  return null;
}

function included(item: Item): boolean {
  if (item.decision?.include === false) {
    return false;
  }
  if (item.decision?.include === true) {
    return true;
  }
  return item.status !== 'skip' && item.status !== 'skipped';
}

/** Teams step: each user manager group and the team it becomes. Tick to import, type to rename. */
export function TeamsList({ jobId, viewOnly, onChanged }: { jobId: string; viewOnly: boolean; onChanged: () => Promise<void> }) {
  const t = useT('captainimport');
  const toast = useToast();
  const [items, setItems] = useState<Item[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(savedSize);
  const [q, setQ] = useState('');
  const [all, setAll] = useState(0);
  const [saving, setSaving] = useState('');

  const load = useCallback(async () => {
    const params = new URLSearchParams({ step: 'teams', page: String(page), per_page: String(perPage) });
    if (q.trim() !== '') {
      params.set('q', q.trim());
    }
    const res = await api('GET', `/api/v1/captainimport/jobs/${jobId}/items?${params.toString()}`);
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    setItems(Array.isArray(res.data.items) ? (res.data.items as Item[]) : []);
    setTotal(Number(res.data.total ?? 0));
    setAll(Number((res.data.facets as { all?: number } | undefined)?.all ?? res.data.total ?? 0));
  }, [jobId, page, perPage, q, toast]);

  useEffect(() => {
    void load();
  }, [load]);

  async function save(item: Item, body: Record<string, unknown>, url?: string): Promise<void> {
    setSaving(item.source_key);
    try {
      const res = url
        ? await api('POST', url, body)
        : await api('POST', `/api/v1/captainimport/jobs/${jobId}/decisions`, { source_key: item.source_key, ...body });
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      await load();
      await onChanged();
    } finally {
      setSaving('');
    }
  }

  return (
    <div className="ci-grid ci-teams">
      {all > 10 ? (
        <div className="ci-toolbar">
          <SearchBox
            value={q}
            placeholder={t('teams.search')}
            help={t('help.grid_search')}
            onSearch={(next) => {
              setQ(next);
              setPage(1);
            }}
          />
        </div>
      ) : null}
      <div className="ci-table-wrap">
        <table className="ci-table">
          <thead>
            <tr>
              <th scope="col" className="ci-col-check">
                {t('teams.col.import')}
              </th>
              <th scope="col">{t('teams.col.group')}</th>
              <th scope="col" aria-hidden="true" className="ci-col-arrow" />
              <th scope="col">{t('teams.col.team')}</th>
            </tr>
          </thead>
          <tbody>
            {items.length === 0 ? (
              <tr>
                <td colSpan={4}>
                  <div className="ci-empty">{t('grid.none_filtered')}</div>
                </td>
              </tr>
            ) : (
              items.map((item) => {
                const on = included(item);
                const group = backupTitle(item);
                const name = mappedName(item, String(item.decision?.name ?? '').trim());
                const hint = teamHint(item);
                const busy = saving === item.source_key;
                // Rows the importer itself leaves out (the built-in everyone group) cannot be brought back.
                const fixedOut = item.status === 'skip';
                return (
                  <tr key={item.source_key} className={`ci-row${on ? '' : ' is-off'}`}>
                    <td className="ci-col-check">
                      <input
                        type="checkbox"
                        checked={on}
                        disabled={viewOnly || busy || fixedOut}
                        aria-label={t('teams.import_one', { name: group })}
                        title={fixedOut ? t(hint ?? 'teams.not_imported') : t('help.teams_import')}
                        onChange={(e) =>
                          void save(item, { source_keys: [item.source_key], skip: !e.target.checked }, `/api/v1/captainimport/jobs/${jobId}/steps/teams/skip`)
                        }
                      />
                    </td>
                    <td>
                      <div className="ci-title">{group}</div>
                      {hint ? <div className="ci-sub">{t(hint)}</div> : null}
                    </td>
                    <td className="ci-col-arrow" aria-hidden="true">
                      →
                    </td>
                    <td>
                      {on ? (
                        <TeamName
                          value={name}
                          label={t('teams.rename', { name: group })}
                          disabled={viewOnly || busy}
                          onCommit={(next) => void save(item, { name: next })}
                        />
                      ) : (
                        <span className="ci-dim">{t('teams.not_imported')}</span>
                      )}
                      {on && field(item.payload ?? {}, 'description') !== '' ? <div className="ci-sub">{field(item.payload ?? {}, 'description')}</div> : null}
                    </td>
                  </tr>
                );
              })
            )}
          </tbody>
        </table>
      </div>
      <GridFooter
        page={page}
        perPage={perPage}
        total={total}
        onPage={setPage}
        onPerPage={(n) => {
          window.localStorage.setItem(STORE, String(n));
          setPerPage(n);
          setPage(1);
        }}
      />
    </div>
  );
}

function TeamName({ value, label, disabled, onCommit }: { value: string; label: string; disabled: boolean; onCommit: (next: string) => void }) {
  const [text, setText] = useState(value);
  useEffect(() => setText(value), [value]);
  return (
    <input
      className="ci-inline-input"
      aria-label={label}
      title={label}
      value={text}
      disabled={disabled}
      onChange={(e) => setText(e.target.value)}
      onKeyDown={(e) => {
        if (e.key === 'Enter') {
          (e.target as HTMLInputElement).blur();
        }
      }}
      onBlur={() => {
        const next = text.trim();
        if (next !== '' && next !== value.trim()) {
          onCommit(next);
        } else {
          setText(value);
        }
      }}
    />
  );
}
