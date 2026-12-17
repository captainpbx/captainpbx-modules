import { type ButtonHTMLAttributes, type KeyboardEvent as ReactKeyboardEvent, useEffect, useId, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, HelpTip, useViewOnly } from '@captaincore/ui';
import { formatAnnounceDuration, type PhoneAnnounce } from './portalGreet';
import type { PortalCall } from './types';
import { blfLamp, mergeBlfPresence, type PresenceSnap } from './usePortalPresence';

const KEYS = [
  { d: '1', l: '' },
  { d: '2', l: 'ABC' },
  { d: '3', l: 'DEF' },
  { d: '4', l: 'GHI' },
  { d: '5', l: 'JKL' },
  { d: '6', l: 'MNO' },
  { d: '7', l: 'PQRS' },
  { d: '8', l: 'TUV' },
  { d: '9', l: 'WXYZ' },
  { d: '*', l: '' },
  { d: '0', l: '+' },
  { d: '#', l: '' },
] as const;

const HOLD_MS = 500;
const MAX_HITS = 8;
/** Matches between the field and the keys while a number is typed. */
const MAX_NUMBER_HITS = 2;

type Presence = { extension_id?: string; state?: string; talk?: string | null; custom_label?: string | null };

export type FavItem = {
  ref: string;
  blf_eligible?: boolean;
  contact: { name?: string; number?: string; extension_id?: string } | null;
  presence?: Presence | null;
};

type DirContact = {
  ref?: string;
  name?: string;
  number?: string;
  primary_number?: string;
  extension_id?: string | null;
  presence?: Presence | null;
};

type Hit = { key: string; name: string; number: string; lamp: string };

/** True while the text can be a phone number. Anything else is a name search. */
export function looksLikeNumber(text: string): boolean {
  return /^[\d*#+().\s-]*$/.test(text);
}

export function dialable(text: string): string {
  return text.replace(/[^\d*#+]/g, '');
}

/** The last number this line called, without the echo test. */
export function lastDialedNumber(calls: PortalCall[], myNumber: string, echoCode = ''): string {
  const row = calls.find((call) => call.source === myNumber && call.destination !== '' && call.destination !== echoCode);
  return row?.destination ?? '';
}

function matches(name: string, number: string, q: string): boolean {
  const needle = q.toLowerCase();
  const digits = dialable(q);
  return (
    name.toLowerCase().includes(needle) ||
    number.toLowerCase().includes(needle) ||
    (looksLikeNumber(q) && digits !== '' && dialable(number).includes(digits))
  );
}

function isEditable(target: EventTarget | null): boolean {
  return (
    target instanceof HTMLElement &&
    (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable)
  );
}

function clock(ms: number): string {
  const s = Math.max(0, Math.floor(ms / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

type HoldButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & { onPress: () => void; onHold: () => void };

/** A button with a second action when it is held down or right-clicked. */
function HoldButton({ onPress, onHold, ...rest }: HoldButtonProps) {
  const timer = useRef(0);
  const held = useRef(false);

  function stop(): void {
    window.clearTimeout(timer.current);
  }

  function hold(): void {
    stop();
    if (!held.current) {
      held.current = true;
      onHold();
    }
  }

  useEffect(() => stop, []);

  return (
    <button
      type="button"
      {...rest}
      onPointerDown={(e) => {
        held.current = false;
        stop();
        if (!e.button) {
          timer.current = window.setTimeout(hold, HOLD_MS);
        }
      }}
      onPointerUp={stop}
      onPointerLeave={stop}
      onPointerCancel={stop}
      onContextMenu={(e) => {
        e.preventDefault();
        hold();
      }}
      onClick={(e) => {
        stop();
        // A click from the keyboard has no pointer behind it, so it is never the end of a hold.
        if (held.current && e.detail !== 0) {
          held.current = false;
          return;
        }
        onPress();
      }}
    />
  );
}

type Props = {
  digits: string;
  favorites: FavItem[];
  presenceByExt: Record<string, PresenceSnap>;
  myNumber: string;
  echoCode?: string;
  lastDialed: string;
  inCall: boolean;
  connected: boolean;
  peer: string;
  startedAt: number;
  live: boolean;
  held: boolean;
  announces: PhoneAnnounce[];
  greet: PhoneAnnounce | null;
  onDigits: (value: string | ((prev: string) => string)) => void;
  onDtmf: (tone: string) => void;
  onDial: (number: string) => void;
  onHangup: () => void;
  onHold: () => void;
  onGreet: (id: string | null) => void;
  onPreview: () => void;
};

export function PortalDialPad({
  digits,
  favorites,
  presenceByExt,
  myNumber,
  echoCode = '',
  lastDialed,
  inCall,
  connected,
  peer,
  startedAt,
  live,
  held,
  announces,
  greet,
  onDigits,
  onDtmf,
  onDial,
  onHangup,
  onHold,
  onGreet,
  onPreview,
}: Props) {
  const t = useT('portal');
  const viewOnly = useViewOnly();
  const listId = useId();
  const rootRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const [found, setFound] = useState<{ q: string; items: DirContact[] }>({ q: '', items: [] });
  const [picked, setPicked] = useState(0);
  const [history, setHistory] = useState('');
  const [now, setNow] = useState(() => Date.now());
  const idle = !inCall;
  const query = digits.trim();
  const byName = idle && query !== '' && !looksLikeNumber(query);

  useEffect(() => {
    let cancelled = false;
    void api('GET', '/api/v1/cdr/calls?page=1&per_page=25').then((res) => {
      if (!cancelled && res.ok && Array.isArray(res.data.items)) {
        setHistory(lastDialedNumber(res.data.items as PortalCall[], myNumber, echoCode));
      }
    });
    return () => {
      cancelled = true;
    };
  }, [myNumber, echoCode]);

  useEffect(() => {
    if (!connected) {
      return;
    }
    setNow(Date.now());
    const tick = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(tick);
  }, [connected]);

  useEffect(() => {
    setPicked(0);
    if (!idle || query === '') {
      return;
    }
    let cancelled = false;
    const timer = window.setTimeout(() => {
      const params = new URLSearchParams({ limit: String(MAX_HITS), q: query });
      void api('GET', '/api/v1/directory/contacts?' + params.toString()).then((res) => {
        if (!cancelled) {
          setFound({ q: query, items: res.ok && Array.isArray(res.data.items) ? (res.data.items as DirContact[]) : [] });
        }
      });
    }, 180);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [query, idle]);

  const hits = useMemo((): Hit[] => {
    if (!idle || query === '') {
      return [];
    }
    const seen = new Set<string>();
    const out: Hit[] = [];
    function add(key: string, rawName: unknown, rawNumber: unknown, extId: unknown, presence?: Presence | null): void {
      const name = String(rawName ?? '').trim();
      const number = String(rawNumber ?? '').trim();
      if (number === '' || seen.has(number) || !matches(name, number, query)) {
        return;
      }
      seen.add(number);
      const eid = String(extId || presence?.extension_id || '').toUpperCase();
      out.push({ key, name, number, lamp: blfLamp(mergeBlfPresence(eid ? presenceByExt[eid] : undefined, presence)) });
    }
    for (const row of favorites) {
      add('fav:' + row.ref, row.contact?.name, row.contact?.number, row.contact?.extension_id, row.presence);
    }
    for (const row of found.items) {
      add('dir:' + (row.ref || row.number), row.name, row.number || row.primary_number, row.extension_id, row.presence);
    }
    return out.slice(0, MAX_HITS);
  }, [idle, query, favorites, found, presenceByExt]);

  const index = Math.min(picked, Math.max(0, hits.length - 1));
  const target = byName ? hits[index] : hits.find((hit) => dialable(hit.number) === dialable(query));
  const number = byName ? (target?.number ?? '') : dialable(query);
  const canCall = live && !viewOnly && number !== '';
  const redial = lastDialed || history;
  const redialName = favorites.find((row) => row.contact?.number === redial)?.contact?.name ?? '';
  const [peerName, peerNumber = ''] = peer.split(' | ');

  function press(tone: string): void {
    if (connected) {
      onDtmf(tone);
    } else if (inCall) {
      return;
    }
    onDigits((prev) => prev + tone);
  }

  function call(num: string): void {
    onDigits(num);
    if (live && !viewOnly && num !== '') {
      onDial(num);
    }
  }

  function dialNow(): void {
    if (canCall) {
      call(number);
    }
  }

  function onInputKey(e: ReactKeyboardEvent<HTMLInputElement>): void {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (idle) {
        dialNow();
      }
      return;
    }
    if (byName && hits.length > 0 && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
      e.preventDefault();
      const step = e.key === 'ArrowDown' ? 1 : -1;
      setPicked((index + step + hits.length) % hits.length);
      return;
    }
    // A tone that was sent cannot be taken back.
    if (connected && e.key === 'Backspace') {
      e.preventDefault();
    }
  }

  function onInput(value: string): void {
    if (idle) {
      onDigits(value);
      return;
    }
    if (!connected) {
      return;
    }
    for (const tone of value.slice(digits.length).replace(/[^\d*#]/g, '')) {
      press(tone);
    }
  }

  function onWindowKey(e: KeyboardEvent): void {
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || inCall) {
      return;
    }
    const ours = document.activeElement === inputRef.current;
    if (e.key === 'Escape' && (ours || !isEditable(e.target))) {
      onDigits('');
      return;
    }
    if (isEditable(e.target)) {
      return;
    }
    if (e.key === 'Backspace') {
      e.preventDefault();
      onDigits((prev) => prev.slice(0, -1));
    } else if (e.key === 'Enter') {
      // Enter on a button elsewhere on the page belongs to that button.
      const onButton = e.target instanceof Element ? e.target.closest('button, a') : null;
      const onKey = onButton !== null && onButton.closest('.portal-pad') !== null && rootRef.current?.contains(onButton);
      if (canCall && (onButton === null || onKey)) {
        e.preventDefault();
        dialNow();
      }
    } else if (/^[0-9*#+]$/.test(e.key)) {
      e.preventDefault();
      press(e.key);
    }
  }

  const latestKey = useRef(onWindowKey);
  latestKey.current = onWindowKey;
  useEffect(() => {
    const listener = (e: KeyboardEvent) => latestKey.current(e);
    window.addEventListener('keydown', listener);
    return () => window.removeEventListener('keydown', listener);
  }, []);

  function hitRow(hit: Hit, role?: { id: string; selected: boolean }) {
    return (
      <button
        key={hit.key}
        type="button"
        id={role?.id}
        role={role ? 'option' : undefined}
        aria-selected={role?.selected}
        tabIndex={role ? -1 : undefined}
        className={`portal-phone-hit${role?.selected ? ' is-picked' : ''}`}
        onClick={() => call(hit.number)}
      >
        <span className={`portal-blf-lamp${hit.lamp ? ` is-${hit.lamp}` : ' is-none'}`} aria-hidden="true" />
        <strong>{hit.name || hit.number}</strong>
        {hit.name ? <small>{hit.number}</small> : null}
      </button>
    );
  }

  const callLabel = target?.name ? t('phone.call_name', { name: target.name }) : greet ? t('phone.call_play') : t('phone.call');
  const fieldLabel = connected ? t('phone.keys_sent') : inCall ? t('phone.dialing') : t('phone.search_or_dial');

  return (
    <div ref={rootRef} className="portal-tile-body portal-dialpad">
      {inCall ? (
        <div className="portal-dialpad-peer">
          <strong title={peer}>{peerName}</strong>
          {peerNumber ? <small>{peerNumber}</small> : null}
          <span>{connected ? (held ? t('phone.held') : clock(now - startedAt)) : t('phone.dialing')}</span>
        </div>
      ) : null}
      <div className="portal-dialpad-field">
        <input
          ref={inputRef}
          value={digits}
          onChange={(e) => onInput(e.target.value)}
          onKeyDown={onInputKey}
          inputMode={idle ? 'search' : 'tel'}
          autoComplete="off"
          role={idle ? 'combobox' : undefined}
          aria-expanded={idle ? byName : undefined}
          aria-controls={byName ? listId : undefined}
          aria-activedescendant={byName && target ? `${listId}-${index}` : undefined}
          aria-label={fieldLabel}
          placeholder={fieldLabel}
        />
        {connected && digits !== '' ? <small aria-hidden="true">{t('phone.keys_sent')}</small> : null}
        {idle && digits !== '' ? (
          <HoldButton
            className="portal-dialpad-delete"
            aria-label={t('phone.backspace')}
            title={t('phone.delete_hint')}
            onPress={() => onDigits((prev) => prev.slice(0, -1))}
            onHold={() => onDigits('')}
          >
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <path d="M9 5h11v14H9l-6-7zM12 9.5l5 5M17 9.5l-5 5" />
            </svg>
          </HoldButton>
        ) : null}
      </div>
      {idle && !byName ? (
        <div className="portal-dialpad-near">
          {query !== '' ? (
            hits.slice(0, MAX_NUMBER_HITS).map((hit) => hitRow(hit))
          ) : redial !== '' ? (
            <button type="button" className="portal-phone-hit" disabled={!live || viewOnly} onClick={() => call(redial)}>
              <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M4 12a8 8 0 1 0 2.5-5.8L4 8.5M4 4v4.5h4.5M12 8v4.5l3 1.5" />
              </svg>
              <strong>{redialName ? t('phone.redial_name', { name: redialName }) : t('phone.redial')}</strong>
              <small>{redial}</small>
            </button>
          ) : null}
        </div>
      ) : null}
      {byName ? (
        <div className="portal-dialpad-results">
          {hits.length > 0 ? (
            <div role="listbox" id={listId} aria-label={t('phone.search_results')}>
              {hits.map((hit, i) => hitRow(hit, { id: `${listId}-${i}`, selected: i === index }))}
            </div>
          ) : found.q === query ? (
            <p role="status">{t('phone.no_match')}</p>
          ) : null}
        </div>
      ) : (
        <div className="portal-pad">
          {KEYS.map((key) =>
            key.d === '0' && idle ? (
              <HoldButton
                key={key.d}
                className="portal-pad-key"
                title={t('phone.zero_hint')}
                onPress={() => press('0')}
                onHold={() => press('+')}
              >
                <span>{key.d}</span>
                <small>{key.l}</small>
              </HoldButton>
            ) : (
              <button key={key.d} type="button" className="portal-pad-key" onClick={() => press(key.d)}>
                <span>{key.d}</span>
                {key.l ? <small>{key.l}</small> : null}
              </button>
            ),
          )}
        </div>
      )}
      <div className="portal-dialpad-actions">
        {connected ? (
          <button type="button" className={`portal-phone-hold${held ? ' is-on' : ''}`} onClick={onHold}>
            {held ? t('phone.resume') : t('phone.hold')}
          </button>
        ) : null}
        {inCall ? (
          <button type="button" className="portal-phone-hang" onClick={onHangup}>
            {t('phone.hangup')}
          </button>
        ) : (
          <button type="button" className="portal-phone-call" disabled={!canCall} onClick={dialNow}>
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z" />
            </svg>
            <span>{callLabel}</span>
          </button>
        )}
      </div>
      {idle && announces.length > 0 ? (
        <div className={`portal-dialpad-greet${greet ? ' is-on' : ''}`}>
          <label htmlFor={`${listId}-greet`}>{t('phone.play_before')}</label>
          <HelpTip label={t('phone.play_before')} help={t('phone.play_help')} />
          <select
            id={`${listId}-greet`}
            value={greet?.id ?? ''}
            onChange={(e) => onGreet(e.target.value === '' ? null : e.target.value)}
          >
            <option value="">{t('phone.play_none')}</option>
            {announces.map((row) => (
              <option key={row.id} value={row.id}>
                {row.name} ({formatAnnounceDuration(row.duration_ms)})
              </option>
            ))}
          </select>
          {greet ? (
            <Button variant="ghost" aria-label={t('phone.preview')} onClick={onPreview}>
              ▶
            </Button>
          ) : null}
        </div>
      ) : null}
      {byName && hits.length > 1 ? <p className="portal-dialpad-hint">{t('phone.hits_hint')}</p> : null}
    </div>
  );
}
