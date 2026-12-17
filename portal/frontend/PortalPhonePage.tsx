import { type PointerEvent as ReactPointerEvent, type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, Badge, Button, EmptyState, Field, Page, useToast, useViewOnly } from '@captaincore/ui';
import { IconHeadset } from '@captaincore/icons';
import { LimitsHelp, capsFromApi, DEFAULT_DIR_CAPS, fillLimits, type DirCaps } from '@modules/directory/frontend/LimitsHelp';
import '@modules/directory/frontend/directory.css';
import { formatWhen } from './format';
import { PortalCallTable } from './PortalCallTable';
import { PortalAudioTest } from './PortalAudioTest';
import { usePortalPhone } from './PortalPhone';
import { useAnnouncements } from './useAnnouncements';
import { formatAnnounceDuration, type PhoneAnnounce } from './portalGreet';
import { pickupParkedCall } from './pickupParked';
import { notifyVoicemailChanged, VOICEMAIL_CHANGED } from './voicemailEvents';
import { ParkedCallsPanel } from '@modules/parking/frontend/ParkedCallsPanel';
import { usePortalParkedCalls } from './usePortalParkedCalls';
import type { ParkedOccupant } from '@modules/parking/frontend/useParkedCalls';
import {
  PHONE_GRID_COLS,
  PHONE_MAX_H,
  PHONE_MAX_W,
  PHONE_MAX_Y,
  PHONE_MIN_H,
  PHONE_MIN_W,
  defaultPhoneLayout,
  mergePhoneLayout,
  resolvePhoneOverlaps,
  type PhoneTileId,
  type PhoneTileLayout,
} from './portalPhoneLayout';
import type { PortalHome, PortalVm } from './types';
import { TileResizeHandles, type TileResizeAxis } from './TileResizeHandles';
import { blfLamp, blfLampTitle, mergeBlfPresence, type PresenceSnap } from './usePortalPresence';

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

type FavItem = {
  ref: string;
  blf_eligible?: boolean;
  contact: { name?: string; number?: string; extension_id?: string } | null;
  presence?: { extension_id?: string; state?: string; talk?: string | null; custom_label?: string | null } | null;
};

type Props = {
  home: PortalHome;
  prefill?: string;
  presenceByExt?: Record<string, PresenceSnap>;
  onGoVoicemail?: () => void;
};

function clamp(n: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, n));
}

export function PortalPhonePage({ home, prefill = '', presenceByExt = {}, onGoVoicemail }: Props) {
  const t = useT('portal');
  const tp = useT('parking');
  const toast = useToast();
  const phone = usePortalPhone();
  const parked = usePortalParkedCalls();
  const announces = useAnnouncements();
  const [pickupBusy, setPickupBusy] = useState(false);
  const [digits, setDigits] = useState(prefill);
  const [testing, setTesting] = useState(false);
  const [favorites, setFavorites] = useState<FavItem[]>([]);
  const [favCaps, setFavCaps] = useState<DirCaps>(DEFAULT_DIR_CAPS);
  const [layout, setLayout] = useState<PhoneTileLayout[]>(defaultPhoneLayout);
  const [dragging, setDragging] = useState<PhoneTileId | null>(null);
  const [layoutReady, setLayoutReady] = useState(false);
  const layoutRef = useRef(layout);
  const gridRef = useRef<HTMLDivElement | null>(null);
  layoutRef.current = layout;
  const closeTest = useCallback(() => setTesting(false), []);
  const ext = home.extension;
  const inCallForPreview = phone.call !== null;
  useEffect(() => {
    if (inCallForPreview) {
      announces.stopPreview();
    }
  }, [inCallForPreview, announces.stopPreview]);

  useEffect(() => {
    if (prefill !== '') {
      setDigits(prefill);
    }
  }, [prefill]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const res = await api('GET', '/api/v1/auth/preferences');
      if (cancelled) {
        return;
      }
      if (!res.ok || !res.data.preferences || typeof res.data.preferences !== 'object') {
        setLayoutReady(true);
        return;
      }
      const bag = res.data.preferences as { portal_phone_layout?: unknown };
      const next = mergePhoneLayout(bag.portal_phone_layout);
      setLayout(next);
      layoutRef.current = next;
      setLayoutReady(true);
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    void (async () => {
      const res = await api('GET', '/api/v1/directory/favorites');
      if (!res.ok) {
        return;
      }
      const list = Array.isArray(res.data.items) ? (res.data.items as FavItem[]) : [];
      setFavorites(list);
      setFavCaps(capsFromApi(res.data as Record<string, unknown>));
    })();
  }, []);

  function persist(next: PhoneTileLayout[]): void {
    setLayout(next);
    layoutRef.current = next;
    if (!layoutReady) {
      return;
    }
    // Save immediately - debounce after pointer-up lost rearranges on logout/navigation.
    void api('PUT', '/api/v1/auth/preferences', { portal_phone_layout: next });
  }

  function gridMetrics(): { colW: number; rowPitch: number } {
    const grid = gridRef.current;
    if (!grid) {
      return { colW: 80, rowPitch: 84 };
    }
    const styles = getComputedStyle(grid);
    const rowH = parseFloat(styles.gridAutoRows) || 72;
    const gap = parseFloat(styles.rowGap) || 0;
    return { colW: grid.clientWidth / PHONE_GRID_COLS, rowPitch: rowH + gap };
  }

  function onMovePointerDown(e: ReactPointerEvent<HTMLElement>, id: PhoneTileId): void {
    if (e.button !== 0) {
      return;
    }
    const tile = layoutRef.current.find((row) => row.id === id);
    if (!tile || !gridRef.current) {
      return;
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const originX = tile.x;
    const originY = tile.y;
    let started = false;

    function move(ev: PointerEvent): void {
      const dx = ev.clientX - startX;
      const dy = ev.clientY - startY;
      if (!started) {
        if (Math.hypot(dx, dy) < 8) {
          return;
        }
        started = true;
        setDragging(id);
      }
      ev.preventDefault();
      const { colW, rowPitch } = gridMetrics();
      const x = clamp(originX + Math.round(dx / colW), 0, PHONE_GRID_COLS - tile.w);
      const y = clamp(originY + Math.round(dy / rowPitch), 0, PHONE_MAX_Y);
      const next = layoutRef.current.map((row) => (row.id === id ? { ...row, x, y } : row));
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      setDragging(null);
      if (started) {
        persist(resolvePhoneOverlaps(layoutRef.current, id));
      }
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  function onResizePointerDown(e: ReactPointerEvent<HTMLSpanElement>, id: PhoneTileId, axis: TileResizeAxis): void {
    e.preventDefault();
    e.stopPropagation();
    const tile = layoutRef.current.find((row) => row.id === id);
    if (!tile) {
      return;
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const startW = tile.w;
    const startH = tile.h;
    const startCol = tile.x;
    const origin = layoutRef.current.map((row) => ({ ...row }));

    function move(ev: PointerEvent): void {
      const { colW, rowPitch } = gridMetrics();
      const w =
        axis === 'y' ? startW : clamp(startW + Math.round((ev.clientX - startX) / colW), PHONE_MIN_W, PHONE_MAX_W);
      const h =
        axis === 'x' ? startH : clamp(startH + Math.round((ev.clientY - startY) / rowPitch), PHONE_MIN_H, PHONE_MAX_H);
      const x = clamp(startCol, 0, PHONE_GRID_COLS - w);
      const draft = origin.map((row) => (row.id === id ? { ...row, w, h, x } : { ...row }));
      const next = resolvePhoneOverlaps(draft, id);
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      persist(resolvePhoneOverlaps(layoutRef.current, id));
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  if (!ext) {
    return (
      <Page title={t('page.phone')}>
        <Alert>{t('home.no_extension')}</Alert>
      </Page>
    );
  }

  const live = phone.status === 'registered' || phone.status === 'reconnecting';
  const inCall = phone.call !== null;
  const display = digits;
  const statusLabel =
    phone.status === 'reconnecting'
      ? t('status.reconnecting')
      : phone.status === 'enabling'
        ? t('status.enabling')
        : live
          ? t('status.registered')
          : t('status.offline');

  function callOut(num: string): void {
    void phone.dial(num, announces.pick ? { greetId: announces.pick.id, greetLabel: announces.pick.name } : undefined);
  }

  function pickNumber(num: string): void {
    if (!num || inCall) {
      return;
    }
    setDigits(num);
    if (live) {
      callOut(num);
    }
  }

  async function pickupParked(slot: string): Promise<void> {
    setPickupBusy(true);
    try {
      const result = await pickupParkedCall(phone, slot);
      if (result === 'offline') {
        toast.error(tp('live.phone_offline'));
      }
    } finally {
      setPickupBusy(false);
    }
  }

  useEffect(() => {
    if (phone.call && !phone.call.dialing) {
      setDigits('');
    }
  }, [phone.call]);

  return (
    <div className="portal-phone-page">
      <header className="portal-phone-head">
        <div className="portal-phone-head-title">
          <span className="portal-phone-head-icon" aria-hidden="true">
            <IconHeadset />
          </span>
          <h1>{t('page.phone')}</h1>
          <span className={`portal-phone-reg is-${phone.status}`}>
            <span className={`portal-presence-dot is-${live ? 'available' : phone.status === 'offline' ? 'offline' : 'away'}`} />
            <Badge tone={phone.status === 'registered' ? 'ok' : phone.status === 'offline' ? 'muted' : 'warn'}>
              {statusLabel}
            </Badge>
            {!live ? (
              <Button variant="primary" disabled={phone.status === 'enabling'} onClick={() => void phone.enable()}>
                {phone.status === 'enabling' ? t('status.enabling') : t('phone.enable')}
              </Button>
            ) : null}
            {phone.waitingCount > 0 ? (
              <Badge tone="warn">{t('phone.waiting_count', { count: String(phone.waitingCount) })}</Badge>
            ) : null}
          </span>
        </div>
        <span className="portal-phone-head-tools">
          {home.echo_code ? (
            <Button title={t('audio.help')} disabled={inCall || phone.waitingCount > 0} onClick={() => setTesting(true)}>
              {t('audio.title')}
            </Button>
          ) : null}
          <Button variant="ghost" onClick={() => persist(defaultPhoneLayout())}>
            {t('tile.reset')}
          </Button>
        </span>
      </header>
      {testing && home.echo_code ? <PortalAudioTest code={home.echo_code} onClose={closeTest} /> : null}

      {phone.needsApply || phone.error === 'needs_apply' ? <Alert tone="warning">{t('phone.needs_apply')}</Alert> : null}
      {phone.error === 'mic_denied' ? <Alert tone="danger">{t('phone.mic_denied')}</Alert> : null}
      {phone.error === 'mic_missing' ? <Alert tone="danger">{t('phone.mic_missing')}</Alert> : null}
      {phone.error === 'other_tab' || phone.otherTab ? <Alert tone="warning">{t('phone.other_tab')}</Alert> : null}
      {phone.error === 'session_failed' ? (
        <Alert tone="danger">
          {t('phone.session_failed')}
          {phone.errorDetail ? ` ${phone.errorDetail}` : ''}
        </Alert>
      ) : null}

      <div
        ref={gridRef}
        className={`portal-tiles portal-phone-stage${dragging ? ' is-rearranging' : ''}`}
        aria-label={t('phone.board')}
      >
        {layout.map((tile) => (
          <article
            key={tile.id}
            data-phone-tile={tile.id}
            className={`portal-tile portal-phone-tile${dragging === tile.id ? ' is-dragging' : ''}`}
            style={{
              gridColumn: `${tile.x + 1} / span ${tile.w}`,
              gridRow: `${tile.y + 1} / span ${tile.h}`,
            }}
          >
            {tile.id === 'pad' ? (
              <PadTile
                display={display}
                digits={digits}
                favorites={favorites}
                inCall={inCall}
                connected={Boolean(phone.call && !phone.call.dialing)}
                peer={phone.call?.peer ?? ''}
                live={live}
                onDigits={setDigits}
                onDtmf={(tone) => void phone.sendDtmf(tone)}
                onDial={callOut}
                onHangup={() => void phone.hangup()}
                onHold={() => void phone.setHeld(!phone.call?.held)}
                held={Boolean(phone.call?.held)}
                announces={announces.items}
                greet={announces.pick}
                onGreet={(id) => announces.setPickId(id)}
                onPreview={() => announces.preview()}
                onMove={(e) => onMovePointerDown(e, tile.id)}
              />
            ) : null}
            {tile.id === 'favorites' ? (
              <FavoritesTile
                favorites={favorites}
                caps={favCaps}
                presenceByExt={presenceByExt}
                inCall={inCall}
                onPick={pickNumber}
                onMove={(e) => onMovePointerDown(e, tile.id)}
              />
            ) : null}
            {tile.id === 'recents' ? (
              <RecentsTile
                myNumber={ext.number}
                inCall={inCall}
                onPick={pickNumber}
                onMove={(e) => onMovePointerDown(e, tile.id)}
              />
            ) : null}
            {tile.id === 'voicemail' ? (
              <VoicemailTile
                inCall={inCall}
                onPick={pickNumber}
                onGoVoicemail={onGoVoicemail}
                onMove={(e) => onMovePointerDown(e, tile.id)}
              />
            ) : null}
            {tile.id === 'parked' ? (
              <ParkedTile
                slots={parked.slots}
                calls={parked.calls}
                pickupBusy={pickupBusy}
                onPickup={(slot) => void pickupParked(slot)}
                onMove={(e) => onMovePointerDown(e, tile.id)}
              />
            ) : null}
            <TileResizeHandles onResize={(event, axis) => onResizePointerDown(event, tile.id, axis)} />
          </article>
        ))}
      </div>
    </div>
  );
}

function PhoneTileHead({
  title,
  extra,
  onMove,
}: {
  title: string;
  extra?: ReactNode;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  return (
    <header className="portal-tile-head" onPointerDown={onMove}>
      <button type="button" className="portal-tile-grip" aria-label={title}>
        <span aria-hidden="true" />
        <span aria-hidden="true" />
        <span aria-hidden="true" />
      </button>
      <h2>{title}</h2>
      <div className="portal-tile-actions" onPointerDown={(e) => e.stopPropagation()}>
        {extra}
      </div>
    </header>
  );
}

function ParkedTile({
  slots,
  calls,
  pickupBusy,
  onPickup,
  onMove,
}: {
  slots: ParkedOccupant[];
  calls: ParkedOccupant[];
  pickupBusy: boolean;
  onPickup: (slot: string) => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  const occupied = calls.length;
  return (
    <>
      <PhoneTileHead
        title={t('tile.parked')}
        extra={occupied > 0 ? <Badge tone="ok">{occupied}</Badge> : undefined}
        onMove={onMove}
      />
      <div className="portal-tile-body">
        <ParkedCallsPanel variant="tile" slots={slots} calls={calls} pickupBusy={pickupBusy} onPickup={onPickup} />
      </div>
    </>
  );
}

function sanitizeDial(value: string): string {
  return value.replace(/[^\d*#＋+A-Da-d]/g, '').replace(/＋/g, '+');
}

function dialableNumber(raw: string): string {
  return raw.replace(/[^\d*#+A-Da-d]/g, '');
}

function matchQuery(name: string, number: string, q: string): boolean {
  if (q === '') {
    return true;
  }
  const needle = q.toLowerCase();
  return name.toLowerCase().includes(needle) || number.toLowerCase().includes(needle);
}

type PadHit = { key: string; name: string; number: string; source: 'fav' | 'dir' };

type PadDirContact = { ref?: string; name?: string; number?: string; primary_number?: string };

function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) {
    return false;
  }
  const tag = target.tagName;
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
    return true;
  }
  return target.isContentEditable;
}

function PadTile({
  display,
  digits,
  favorites,
  inCall,
  connected,
  peer,
  live,
  held,
  onDigits,
  onDtmf,
  onDial,
  onHangup,
  onHold,
  onMove,
  announces = [],
  greet = null,
  onGreet,
  onPreview,
}: {
  display: string;
  digits: string;
  favorites: FavItem[];
  inCall: boolean;
  connected: boolean;
  peer: string;
  live: boolean;
  held: boolean;
  onDigits: (value: string | ((prev: string) => string)) => void;
  onDtmf: (tone: string) => void;
  onDial: (number: string) => void;
  onHangup: () => void;
  onHold: () => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
  announces?: PhoneAnnounce[];
  greet?: PhoneAnnounce | null;
  onGreet?: (id: string | null) => void;
  onPreview?: () => void;
}) {
  const t = useT('portal');
  const viewOnly = useViewOnly();
  const inputRef = useRef<HTMLInputElement>(null);
  const [dirHits, setDirHits] = useState<PadDirContact[]>([]);
  const idle = !inCall && !connected;

  useEffect(() => {
    if (!idle) {
      setDirHits([]);
      return;
    }
    const q = digits.trim();
    if (q.length < 1) {
      setDirHits([]);
      return;
    }
    const timer = window.setTimeout(() => {
      const params = new URLSearchParams({ limit: '8', q });
      void api('GET', '/api/v1/directory/contacts?' + params.toString()).then((res) => {
        if (!res.ok) {
          setDirHits([]);
          return;
        }
        setDirHits(Array.isArray(res.data.items) ? (res.data.items as PadDirContact[]) : []);
      });
    }, 180);
    return () => window.clearTimeout(timer);
  }, [digits, idle]);

  const hits = useMemo((): PadHit[] => {
    if (!idle) {
      return [];
    }
    const q = digits.trim();
    if (q === '') {
      return [];
    }
    const seen = new Set<string>();
    const out: PadHit[] = [];
    for (const row of favorites) {
      const number = String(row.contact?.number || '').trim();
      const name = String(row.contact?.name ?? '').trim();
      if (number === '' || seen.has(number) || !matchQuery(name, number, q)) {
        continue;
      }
      seen.add(number);
      out.push({ key: 'fav:' + row.ref, name, number, source: 'fav' });
    }
    for (const row of dirHits) {
      const number = String(row.number || row.primary_number || '').trim();
      const name = String(row.name ?? '').trim();
      if (number === '' || seen.has(number) || !matchQuery(name, number, q)) {
        continue;
      }
      seen.add(number);
      out.push({ key: 'dir:' + (row.ref || number), name, number, source: 'dir' });
    }
    return out.slice(0, 8);
  }, [digits, dirHits, favorites, idle]);

  function resolveDialNumber(): string {
    const q = digits.trim();
    const typed = dialableNumber(q);
    const qCompact = q.replace(/\s+/g, '');
    if (typed !== '' && typed === qCompact) {
      return typed;
    }
    const exact = hits.find(
      (h) => h.number === q || h.name.toLowerCase() === q.toLowerCase(),
    );
    if (exact) {
      return exact.number;
    }
    if (hits.length === 1) {
      return hits[0]!.number;
    }
    return typed;
  }

  function pressTone(tone: string): void {
    if (connected) {
      onDtmf(tone);
      onDigits((d) => d + tone);
      return;
    }
    if (inCall) {
      return;
    }
    onDigits((d) => d + tone);
  }

  function dialNow(): void {
    const num = resolveDialNumber();
    if (num === '' || !live) {
      return;
    }
    onDigits(num);
    onDial(num);
  }

  function pickHit(hit: PadHit): void {
    onDigits(hit.number);
    if (live) {
      onDial(hit.number);
    }
  }

  useEffect(() => {
    function onKeyDown(e: KeyboardEvent): void {
      if (e.ctrlKey || e.metaKey || e.altKey) {
        return;
      }
      const inOurInput = inputRef.current !== null && document.activeElement === inputRef.current;
      if (connected && !inOurInput) {
        return;
      }
      if (isEditableTarget(e.target) && !inOurInput) {
        return;
      }
      if (e.key === 'Backspace') {
        if (inOurInput) {
          return;
        }
        e.preventDefault();
        if (!inCall) {
          onDigits((d) => d.slice(0, -1));
        }
        return;
      }
      if (e.key === 'Escape') {
        if (!inCall) {
          onDigits('');
        }
        return;
      }
      if (e.key === 'Enter' && idle && live) {
        e.preventDefault();
        dialNow();
        return;
      }
      if (inOurInput && !/^[0-9*#+]$/.test(e.key) && e.key !== '+') {
        return;
      }
      let tone = '';
      if (/^[0-9*#]$/.test(e.key)) {
        tone = e.key;
      } else if (e.key === '+' && !inCall) {
        tone = '+';
      }
      if (tone === '') {
        return;
      }
      e.preventDefault();
      pressTone(tone);
    }
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [digits, inCall, connected, live, idle, hits, onDial, onDigits, onDtmf]);

  const canCall = live && !viewOnly && resolveDialNumber() !== '';

  return (
    <>
      <PhoneTileHead title={t('phone.pad')} onMove={onMove} />
      <div className="portal-tile-body portal-phone-pad-wrap">
        <div className="portal-phone-display">
          <input
            ref={inputRef}
            value={display}
            onChange={(e) => {
              if (connected) {
                const next = sanitizeDial(e.target.value);
                if (next.length > digits.length) {
                  const added = next.slice(digits.length);
                  for (const ch of added) {
                    if (/^[0-9*#A-Da-d]$/.test(ch)) {
                      onDtmf(ch);
                    }
                  }
                }
                onDigits(next.replace(/[^\d*#A-Da-d]/g, ''));
                return;
              }
              if (inCall) {
                return;
              }
              onDigits(e.target.value);
            }}
            inputMode={idle ? 'search' : 'tel'}
            autoComplete="off"
            aria-label={connected ? t('phone.dtmf') : inCall ? t('phone.dialing') : t('phone.search_or_dial')}
            placeholder={
              connected ? peer || t('phone.dtmf') : inCall ? t('phone.dialing') : t('phone.search_or_dial')
            }
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                if (idle && live) {
                  dialNow();
                }
                return;
              }
              if (connected && (e.key === 'Backspace' || /^[0-9*#+]$/.test(e.key))) {
                e.preventDefault();
              }
            }}
          />
          <button
            type="button"
            className="portal-phone-back"
            disabled={digits === ''}
            aria-label={t('phone.backspace')}
            onClick={() => onDigits((d) => d.slice(0, -1))}
          >
            ⌫
          </button>
        </div>
        {idle && hits.length > 0 ? (
          <ul className="portal-phone-hits" role="listbox" aria-label={t('phone.search_results')}>
            {hits.map((hit) => (
              <li key={hit.key}>
                <button type="button" role="option" className="portal-phone-hit" onClick={() => pickHit(hit)}>
                  <strong>{hit.name || hit.number}</strong>
                  {hit.name ? <span className="portal-phone-hit-num">{hit.number}</span> : null}
                  <span className="portal-phone-hit-src">
                    {hit.source === 'fav' ? t('phone.xfer_source_fav') : t('phone.xfer_source_dir')}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        ) : null}
        <div className="portal-pad">
          <div className="portal-pad-grid">
            {KEYS.map((key) => (
              <button
                key={key.d}
                type="button"
                className="portal-pad-key"
                onClick={() => pressTone(key.d)}
                onContextMenu={(e) => {
                  if (key.d === '0' && !inCall) {
                    e.preventDefault();
                    pressTone('+');
                  }
                }}
              >
                <span>{key.d}</span>
                <small>{key.l || '\u00a0'}</small>
              </button>
            ))}
          </div>
        </div>
        {announces.length > 0 && idle ? (
          <div className="portal-phone-greet">
            <Field name="play_before" label={t('phone.play_before')} help={t('phone.play_help')}>
              <div className="portal-phone-greet-row">
                <select
                  value={greet?.id ?? ''}
                  aria-label={t('phone.play_before')}
                  onChange={(e) => onGreet?.(e.target.value === '' ? null : e.target.value)}
                >
                  <option value="">{t('phone.play_none')}</option>
                  {announces.map((row) => (
                    <option key={row.id} value={row.id}>
                      {row.name} ({formatAnnounceDuration(row.duration_ms)})
                    </option>
                  ))}
                </select>
                <Button
                  type="button"
                  variant="ghost"
                  disabled={!greet}
                  aria-label={t('phone.preview')}
                  onClick={() => onPreview?.()}
                >
                  ▶
                </Button>
              </div>
            </Field>
            {greet ? (
              <div className="portal-phone-greet-chip">
                <Badge>{t('phone.plays_chip', { name: greet.name })}</Badge>
                <Button type="button" variant="ghost" aria-label={t('phone.play_none')} onClick={() => onGreet?.(null)}>
                  ×
                </Button>
              </div>
            ) : null}
          </div>
        ) : null}
        <div className="portal-phone-cta">
          {connected ? (
            <>
              <button type="button" className={`portal-phone-hold${held ? ' is-on' : ''}`} onClick={onHold}>
                {held ? t('phone.resume') : t('phone.hold')}
              </button>
              <button type="button" className="portal-phone-hang" onClick={onHangup}>
                {t('phone.hangup')}
              </button>
            </>
          ) : inCall ? (
            <button type="button" className="portal-phone-hang" onClick={onHangup}>
              {t('phone.hangup')}
            </button>
          ) : (
            <button type="button" className="portal-phone-call" disabled={!canCall || viewOnly} onClick={() => dialNow()}>
              {greet ? t('phone.call_play') : t('phone.call')}
            </button>
          )}
          <Button variant="ghost" disabled={digits === '' || inCall} onClick={() => onDigits('')}>
            {t('phone.clear')}
          </Button>
        </div>
      </div>
    </>
  );
}

function FavoritesTile({
  favorites,
  caps,
  presenceByExt,
  inCall,
  onPick,
  onMove,
}: {
  favorites: FavItem[];
  caps: DirCaps;
  presenceByExt: Record<string, PresenceSnap>;
  inCall: boolean;
  onPick: (num: string) => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  const td = useT('directory');
  return (
    <>
      <PhoneTileHead title={t('phone.favorites')} extra={<small>{t('phone.blf')}</small>} onMove={onMove} />
      <div className="portal-tile-body">
      <LimitsHelp t={td} caps={caps} count={favorites.length} compact />
      {favorites.length === 0 ? (
        <EmptyState title={fillLimits(td('favorites.empty'), caps)} />
      ) : (
        <ul className="portal-phone-fav-list">
          {favorites.map((row) => {
            const eid = String(row.contact?.extension_id || row.presence?.extension_id || '').toUpperCase();
            const livePresence = eid ? presenceByExt[eid] : undefined;
            const merged = mergeBlfPresence(livePresence, row.presence);
            const lamp = blfLamp(merged);
            const title = blfLampTitle(merged, {
              ringing: t('phone.blf_ringing'),
              inCall: t('phone.in_call'),
              hold: t('phone.held'),
              fallback: t('phone.blf'),
            });
            const number = row.contact?.number ?? '';
            return (
              <li key={row.ref}>
                <button type="button" onClick={() => onPick(number)} disabled={!number || inCall}>
                  <span
                    className={`portal-blf-lamp${row.blf_eligible && lamp ? ` is-${lamp}` : ' is-none'}`}
                    title={title}
                    aria-hidden="true"
                  />
                  <strong>{row.contact?.name ?? row.ref}</strong>
                  <small>{number}</small>
                </button>
              </li>
            );
          })}
        </ul>
      )}
      </div>
    </>
  );
}

function RecentsTile({
  myNumber,
  inCall,
  onPick,
  onMove,
}: {
  myNumber: string;
  inCall: boolean;
  onPick: (num: string) => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  return (
    <>
      <PhoneTileHead title={t('phone.recents')} onMove={onMove} />
      <div className="portal-tile-body">
        <PortalCallTable
          myNumber={myNumber}
          perPage={10}
          compact
          emptyTitle={t('phone.no_recents')}
          onDial={onPick}
          dialDisabled={inCall}
        />
      </div>
    </>
  );
}

function callerDigits(row: PortalVm): string {
  const angled = row.caller_id.match(/<([^>]+)>/);
  const raw = (angled?.[1] ?? row.caller_id ?? '').trim();
  return raw.replace(/[^\d*#+]/g, '');
}

function VoicemailTile({
  inCall,
  onPick,
  onGoVoicemail,
  onMove,
}: {
  inCall: boolean;
  onPick: (num: string) => void;
  onGoVoicemail?: () => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  const [rows, setRows] = useState<PortalVm[]>([]);
  const marked = useRef<Set<string>>(new Set());

  const load = useCallback(async () => {
    const res = await api('GET', '/api/v1/voicemail/messages?folder=inbox');
    if (!res.ok) {
      setRows([]);
      return;
    }
    const items = Array.isArray(res.data.messages) ? (res.data.messages as PortalVm[]) : [];
    const apiIds = new Set(items.map((m) => m.id));
    for (const id of [...marked.current]) {
      if (!apiIds.has(id)) {
        marked.current.delete(id);
      }
    }
    setRows(items.filter((m) => !marked.current.has(m.id)));
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    function onVoicemail(): void {
      void load();
    }
    window.addEventListener('captain:voicemail:deposited', onVoicemail);
    window.addEventListener(VOICEMAIL_CHANGED, onVoicemail);
    return () => {
      window.removeEventListener('captain:voicemail:deposited', onVoicemail);
      window.removeEventListener(VOICEMAIL_CHANGED, onVoicemail);
    };
  }, [load]);

  async function markHeardOnListenEnd(row: PortalVm): Promise<void> {
    if (marked.current.has(row.id)) {
      return;
    }
    marked.current.add(row.id);
    const res = await api('POST', `/api/v1/voicemail/messages/${row.id}/read`, {});
    if (!res.ok) {
      marked.current.delete(row.id);
      return;
    }
    setRows((prev) => {
      const next = prev.filter((m) => m.id !== row.id);
      notifyVoicemailChanged({ unread: next.length });
      return next;
    });
  }

  const unread = rows.length;

  return (
    <>
      <PhoneTileHead
        title={t('tile.voicemail')}
        extra={
          <>
            {unread > 0 ? <Badge tone="ok">{unread}</Badge> : null}
            {onGoVoicemail ? (
              <button type="button" className="portal-tile-link" onClick={onGoVoicemail}>
                {t('home.open_voicemail')}
              </button>
            ) : null}
          </>
        }
        onMove={onMove}
      />
      <div className="portal-tile-body">
        {rows.length === 0 ? (
          <EmptyState title={t('vm.empty')}>
            {t('vm.empty_hint')}
          </EmptyState>
        ) : (
          <ul className="portal-media-list">
            {rows.map((row) => {
              const number = callerDigits(row);
              return (
                <li key={row.id} className={row.is_new ? 'is-new' : undefined}>
                  <div className="portal-media-meta">
                    <strong>{row.caller_name || row.caller_id || t('vm.unknown')}</strong>
                    <small>
                      {row.caller_id && row.caller_name ? `${row.caller_id} · ` : ''}
                      {formatWhen(row.received_at)}
                    </small>
                  </div>
                  <div className="portal-media-end">
                    {row.audio_url ? (
                      <AudioPlayer
                        fetchUrl={row.audio_url}
                        durationMs={row.duration_ms}
                        className="portal-tile-player"
                        onEnded={() => void markHeardOnListenEnd(row)}
                      />
                    ) : (
                      <small>{t('vm.no_audio')}</small>
                    )}
                    {number !== '' ? (
                      <button
                        type="button"
                        className="portal-tile-link"
                        disabled={inCall}
                        onClick={() => onPick(number)}
                      >
                        {t('phone.call')}
                      </button>
                    ) : null}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </div>
    </>
  );
}
