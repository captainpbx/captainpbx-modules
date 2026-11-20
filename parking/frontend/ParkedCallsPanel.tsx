import { Button } from '@captaincore/ui';
import { useT } from '@captaincore/i18n';
import type { ParkedOccupant } from './useParkedCalls';
import './parking.css';

export type ParkedCallsVariant = 'board' | 'dock' | 'banner' | 'admin' | 'tile';

type Props = {
  slots: ParkedOccupant[];
  calls: ParkedOccupant[];
  variant?: ParkedCallsVariant;
  pickupBusy?: boolean;
  onPickup?: (slot: string) => void;
};

function fmtSec(n: number): string {
  const s = Math.max(0, Math.floor(n));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

function party(name: string, number: string): string {
  const n = name.trim();
  const num = number.trim();
  if (n !== '' && num !== '' && n !== num) {
    return `${n} · ${num}`;
  }
  return n || num || '';
}

function groupByLot(slots: ParkedOccupant[]): Array<{ id: string; name: string; slots: ParkedOccupant[] }> {
  const order: string[] = [];
  const byId = new Map<string, { id: string; name: string; slots: ParkedOccupant[] }>();
  for (const slot of slots) {
    const id = slot.lot_id || slot.lot_name || 'lot';
    let group = byId.get(id);
    if (!group) {
      group = { id, name: slot.lot_name || id, slots: [] };
      byId.set(id, group);
      order.push(id);
    }
    group.slots.push(slot);
  }
  return order.map((id) => byId.get(id)!);
}

export function ParkedCallsPanel({ slots, calls, variant = 'board', pickupBusy = false, onPickup }: Props) {
  const t = useT('parking');
  const canPickup = typeof onPickup === 'function';
  const occupied = calls.length > 0 ? calls : slots.filter((row) => row.occupied);
  const mineCount = occupied.filter((row) => row.mine).length;

  if (variant === 'banner') {
    if (occupied.length === 0) {
      return null;
    }
    return (
      <aside className="pk-live pk-live--banner" aria-live="polite">
        <div className="pk-live__banner-copy">
          <strong>{t('live.title')}</strong>
          <span>
            {mineCount > 0
              ? t('live.yours_count', { count: String(mineCount) })
              : t('live.waiting_count', { count: String(occupied.length) })}
          </span>
        </div>
        <ul className="pk-live__list pk-live__list--banner">
          {occupied.map((row) => (
            <li key={row.slot} className={`pk-card${row.mine ? ' is-mine' : ''}`}>
              <span className="pk-card__slot">{row.slot}</span>
              <div className="pk-card__meta">
                <strong>{party(row.caller_name, row.caller_number) || t('live.unknown')}</strong>
                <small>{row.mine ? t('live.you_parked') : t('live.parked_by', { number: row.parker_number || '—' })}</small>
              </div>
              {canPickup ? (
                <Button variant="primary" disabled={pickupBusy} onClick={() => onPickup(row.slot)}>
                  {t('live.pickup')}
                </Button>
              ) : null}
            </li>
          ))}
        </ul>
      </aside>
    );
  }

  if (variant === 'dock') {
    if (occupied.length === 0) {
      return null;
    }
    return (
      <div className="pk-live pk-live--dock" aria-label={t('live.title')}>
        <div className="pk-live__dock-head">{t('live.title')}</div>
        <ul className="pk-live__list">
          {occupied.map((row) => (
            <li key={row.slot} className={`pk-card${row.mine ? ' is-mine' : ''}`}>
              <span className="pk-card__slot">{row.slot}</span>
              <div className="pk-card__meta">
                <strong>{party(row.caller_name, row.caller_number) || t('live.unknown')}</strong>
                <small>
                  {row.mine ? t('live.you_parked') : t('live.parked_by', { number: row.parker_number || '—' })}
                  {' · '}
                  {fmtSec(row.duration)}
                </small>
              </div>
              {canPickup ? (
                <button type="button" className="pk-card__go" disabled={pickupBusy} onClick={() => onPickup(row.slot)}>
                  {t('live.pickup')}
                </button>
              ) : null}
            </li>
          ))}
        </ul>
      </div>
    );
  }

  const lots = groupByLot(slots);
  const emptyLots = lots.length === 0;
  const tile = variant === 'tile';
  const lede = variant === 'admin' ? t('live.admin_lede') : t('live.lede');

  return (
    <section className={`pk-live pk-live--${variant}`} aria-label={t('live.title')}>
      {tile ? null : (
        <header className="pk-live__head">
          <div>
            <h2>{t('live.title')}</h2>
            <p>{lede}</p>
          </div>
          {occupied.length > 0 ? (
            <span className="pk-live__count">
              {mineCount > 0
                ? t('live.yours_count', { count: String(mineCount) })
                : t('live.waiting_count', { count: String(occupied.length) })}
            </span>
          ) : null}
        </header>
      )}
      {emptyLots ? (
        <p className="pk-live__empty">{t('live.no_lot')}</p>
      ) : tile ? null : (
        <div className="pk-orbits">
          {lots.map((lot) => (
            <div key={lot.id} className="pk-orbit">
              <div className="pk-orbit__name">{lot.name}</div>
              <div className="pk-orbit__slots">
                {lot.slots.map((row) => {
                  const label = party(row.caller_name, row.caller_number);
                  const title = row.occupied
                    ? `${t('live.slot')} ${row.slot}: ${label || t('live.unknown')}`
                    : `${t('live.slot')} ${row.slot}: ${t('live.idle')}`;
                  return (
                    <button
                      key={row.slot}
                      type="button"
                      className={`pk-slot${row.occupied ? ' is-busy' : ''}${row.mine ? ' is-mine' : ''}`}
                      disabled={!row.occupied || !canPickup || pickupBusy}
                      title={title}
                      aria-label={title}
                      onClick={() => {
                        if (row.occupied && canPickup) {
                          onPickup(row.slot);
                        }
                      }}
                    >
                      <span className="pk-slot__num">{row.slot}</span>
                      <span className="pk-slot__who">
                        {row.occupied ? label || t('live.busy') : t('live.idle')}
                      </span>
                      {row.mine ? <span className="pk-slot__you">{t('live.you')}</span> : null}
                    </button>
                  );
                })}
              </div>
            </div>
          ))}
        </div>
      )}
      {occupied.length > 0 ? (
        <ul className="pk-live__list">
          {occupied.map((row) => (
            <li key={`list-${row.slot}`} className={`pk-card${row.mine ? ' is-mine' : ''}`}>
              <span className="pk-card__slot">{row.slot}</span>
              <div className="pk-card__meta">
                <strong>{party(row.caller_name, row.caller_number) || t('live.unknown')}</strong>
                <small>
                  {row.mine ? t('live.you_parked') : t('live.parked_by', { number: row.parker_number || '—' })}
                  {' · '}
                  {t('live.held_for', { time: fmtSec(row.duration) })}
                  {row.timeout > 0 ? ` · ${t('live.times_out', { time: fmtSec(row.timeout) })}` : ''}
                </small>
              </div>
              {canPickup ? (
                tile ? (
                  <button type="button" className="pk-card__go" disabled={pickupBusy} onClick={() => onPickup(row.slot)}>
                    {t('live.pickup')}
                  </button>
                ) : (
                  <Button variant="primary" disabled={pickupBusy} onClick={() => onPickup(row.slot)}>
                    {t('live.pickup')}
                  </Button>
                )
              ) : (
                <span className="pk-card__dial">{t('live.dial_slot', { slot: row.slot })}</span>
              )}
            </li>
          ))}
        </ul>
      ) : emptyLots ? null : (
        <p className="pk-live__empty">{t('live.empty')}</p>
      )}
    </section>
  );
}
