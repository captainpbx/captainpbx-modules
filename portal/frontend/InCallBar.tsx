import { type PointerEvent as ReactPointerEvent, type ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { useToast } from '@captaincore/ui';
import { ParkedCallsPanel } from '@modules/parking/frontend/ParkedCallsPanel';
import { LimitsHelp, capsFromApi, DEFAULT_DIR_CAPS, type DirCaps } from '@modules/directory/frontend/LimitsHelp';
import '@modules/directory/frontend/directory.css';
import { usePortalParkedCalls } from './usePortalParkedCalls';
import { partyLabel } from './format';
import { pickupParkedCall } from './pickupParked';
import { usePortalPhone, type PhoneLine } from './PortalPhone';

const STORAGE = 'captain-portal-call-widget';
const MIN_W = 300;
const MIN_H = 300;

type Box = { x: number; y: number; w: number; h: number };

function fmt(ms: number): string {
  const s = Math.floor(ms / 1000);
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

function lineState(line: PhoneLine, t: (key: string) => string): string {
  if (line.waiting) {
    return t('phone.waiting');
  }
  if (line.dialing) {
    return t('phone.dialing');
  }
  if (line.consulting) {
    return t('phone.consulting');
  }
  if (line.held) {
    return t('phone.held');
  }
  return t('phone.talking');
}

type DirContact = { name?: string; number?: string; primary_number?: string };
type FavRow = { ref: string; contact: DirContact | null };
type XferHit = { key: string; name: string; number: string; source: 'fav' | 'dir' };

function contactNumber(row: DirContact | null | undefined): string {
  return String(row?.number || row?.primary_number || '').trim();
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

function peerInitials(peer: string): string {
  const clean = (peer.split('|')[0] ?? peer).trim();
  if (clean === '') {
    return '?';
  }
  const parts = clean.split(/[\s@._-]+/).filter(Boolean);
  if (parts.length >= 2) {
    return `${parts[0]![0] ?? ''}${parts[1]![0] ?? ''}`.toUpperCase().slice(0, 2);
  }
  return clean.slice(0, 2).toUpperCase();
}

function defaultBox(): Box {
  const w = Math.min(380, Math.max(MIN_W, window.innerWidth - 24));
  const h = Math.min(340, Math.max(MIN_H, window.innerHeight - 24));
  return {
    x: Math.max(8, window.innerWidth - w - 16),
    y: Math.max(8, window.innerHeight - h - 16),
    w,
    h,
  };
}

function clampBox(box: Box): Box {
  const maxW = Math.max(MIN_W, window.innerWidth - 16);
  const maxH = Math.max(MIN_H, window.innerHeight - 16);
  const w = Math.min(Math.max(box.w, MIN_W), maxW);
  const h = Math.min(Math.max(box.h, MIN_H), maxH);
  return {
    w,
    h,
    x: Math.min(Math.max(box.x, 8), Math.max(8, window.innerWidth - w - 8)),
    y: Math.min(Math.max(box.y, 8), Math.max(8, window.innerHeight - h - 8)),
  };
}

function loadBox(): Box {
  try {
    const raw = window.localStorage.getItem(STORAGE);
    if (!raw) {
      return defaultBox();
    }
    const parsed = JSON.parse(raw) as Partial<Box>;
    if (typeof parsed.x !== 'number' || typeof parsed.y !== 'number' || typeof parsed.w !== 'number' || typeof parsed.h !== 'number') {
      return defaultBox();
    }
    return clampBox({ x: parsed.x, y: parsed.y, w: parsed.w, h: parsed.h });
  } catch {
    return defaultBox();
  }
}

function IconMic({ muted }: { muted?: boolean }) {
  if (muted) {
    return (
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path
          fill="currentColor"
          d="M4.27 3 3 4.27l6.01 6.01V12c0 1.66 1.34 3 3 3 .23 0 .45-.04.66-.1l1.72 1.72c-.73.32-1.53.51-2.38.51-3.31 0-6-2.69-6-6H4c0 3.53 2.61 6.43 6 6.92V21h2v-3.08c.79-.11 1.54-.34 2.23-.68l4.5 4.5L20 19.73 4.27 3zM12 4c.55 0 1 .45 1 1v4.18l2.93 2.93A2.99 2.99 0 0 0 15 12V5c0-1.66-1.34-3-3-3S9 3.34 9 5v.18l2 2V5c0-.55.45-1 1-1z"
        />
      </svg>
    );
  }
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M12 14c1.66 0 3-1.34 3-3V5c0-1.66-1.34-3-3-3S9 3.34 9 5v6c0 1.66 1.34 3 3 3zm5-3c0 2.76-2.24 5-5 5s-5-2.24-5-5H5c0 3.53 2.61 6.43 6 6.92V21h2v-3.08c3.39-.49 6-3.39 6-6.92h-2z"
      />
    </svg>
  );
}

function IconPause({ resume }: { resume?: boolean }) {
  if (resume) {
    return (
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path fill="currentColor" d="M8 5v14l11-7L8 5z" />
      </svg>
    );
  }
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path fill="currentColor" d="M6 5h4v14H6V5zm8 0h4v14h-4V5z" />
    </svg>
  );
}

function IconTransfer() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M6.99 11H3v2h3.99v3L11 12 6.99 8v3zm11.02 2H21v-2h-3.99V8L13 12l4.01 4v-3z"
      />
    </svg>
  );
}

function IconBlindTransfer() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M20 15.5c-1.25 0-2.45-.2-3.57-.57-.35-.12-.74-.03-1.02.24l-2.2 2.2a15.07 15.07 0 0 1-6.59-6.59l2.2-2.2c.27-.28.35-.67.24-1.02A11.36 11.36 0 0 1 8.5 4c0-.55-.45-1-1-1H4c-.55 0-1 .45-1 1 0 9.39 7.61 17 17 17 .55 0 1-.45 1-1v-3.5c0-.55-.45-1-1-1zM16 5l5 4-5 4V10h-5V8h5V5z"
      />
    </svg>
  );
}

function IconAttendedTransfer() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M9 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h9.5c-.31-.64-.5-1.34-.5-2.08 0-1.14.38-2.27 1.07-3.18C10.23 14.26 9.63 14 9 14zm10.5-.5c-.28 0-.5.22-.5.5v1.07A3.49 3.49 0 0 0 16 18.68c0 .28.22.5.5.5h6c.28 0 .5-.22.5-.5 0-1.5-1.06-2.79-2.5-3.11V16c0-.28-.22-.5-.5-.5zm0-1.5c.83 0 1.5-.67 1.5-1.5s-.67-1.5-1.5-1.5-1.5.67-1.5 1.5.67 1.5 1.5 1.5z"
      />
    </svg>
  );
}

function IconPark() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path fill="currentColor" d="M13 3H6v18h2v-7h5c3.31 0 6-2.69 6-6s-2.69-6-6-6zm0 9H8V5h5c1.93 0 3.5 1.57 3.5 3.5S14.93 12 13 12z" />
    </svg>
  );
}

function IconHangup() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M12 9c-1.6 0-3.15.25-4.6.72v3.1c0 .39-.23.74-.56.9-.98.49-1.87 1.12-2.66 1.85-.18.18-.43.28-.7.28-.28 0-.53-.11-.71-.29L.29 13.08a.996.996 0 0 1 0-1.41C3.34 8.19 7.46 6.5 12 6.5s8.66 1.69 11.71 5.17c.39.39.39 1.02 0 1.41l-2.48 2.48c-.18.18-.43.29-.71.29-.27 0-.52-.1-.7-.28-.79-.73-1.68-1.36-2.66-1.85-.33-.16-.56-.51-.56-.9v-3.1C15.15 9.25 13.6 9 12 9z"
      />
    </svg>
  );
}

function IconKeypad() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M12 19c-.83 0-1.5.67-1.5 1.5S11.17 22 12 22s1.5-.67 1.5-1.5S12.83 19 12 19zM6 1c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V2c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V8c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1v-2c0-.55-.45-1-1-1zm6-12c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V2c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V8c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1v-2c0-.55-.45-1-1-1zm6-12c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V2c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1V8c0-.55-.45-1-1-1zm0 6c-.55 0-1 .45-1 1v2c0 .55.45 1 1 1s1-.45 1-1v-2c0-.55-.45-1-1-1z"
      />
    </svg>
  );
}

const DTMF_KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'] as const;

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

function IconAnswer() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M6.62 10.79a15.15 15.15 0 0 0 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1C10.4 21 3 13.6 3 4c0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"
      />
    </svg>
  );
}

function DockAct({
  label,
  onClick,
  active,
  tone,
  icon,
  disabled,
}: {
  label: string;
  onClick: () => void;
  active?: boolean;
  tone?: 'danger' | 'success' | 'accent';
  icon: ReactNode;
  disabled?: boolean;
}) {
  return (
    <button
      type="button"
      className={`portal-dock-act${active ? ' is-on' : ''}${tone ? ` portal-dock-act--${tone}` : ''}`}
      onClick={onClick}
      title={label}
      disabled={disabled}
    >
      <span className="portal-dock-act__icon">{icon}</span>
      <span className="portal-dock-act__label">{label}</span>
    </button>
  );
}

export function InCallBar({ parkedBoardVisible = false }: { parkedBoardVisible?: boolean }) {
  const t = useT('portal');
  const tp = useT('parking');
  const td = useT('directory');
  const toast = useToast();
  const phone = usePortalPhone();
  const parked = usePortalParkedCalls();
  const [pickupBusy, setPickupBusy] = useState(false);
  const [parkBusy, setParkBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());
  const [xfer, setXfer] = useState(false);
  const [xferPick, setXferPick] = useState<XferHit | null>(null);
  const [digits, setDigits] = useState('');
  const [favs, setFavs] = useState<FavRow[]>([]);
  const [favCaps, setFavCaps] = useState<DirCaps>(DEFAULT_DIR_CAPS);
  const [dirHits, setDirHits] = useState<DirContact[]>([]);
  const [dtmfEcho, setDtmfEcho] = useState('');
  const [showPad, setShowPad] = useState(true);
  const [box, setBox] = useState<Box>(loadBox);
  const [dragging, setDragging] = useState(false);
  const boxRef = useRef(box);
  const saveTimer = useRef(0);
  boxRef.current = box;

  const established = phone.calls.filter((line) => !line.waiting);
  const waiting = phone.calls.filter((line) => line.waiting);
  const activeId = established.find((line) => !line.held)?.id ?? established[0]?.id ?? null;
  const showLines = phone.calls.length > 1;

  useEffect(() => {
    function onResize(): void {
      persist(boxRef.current);
    }
    window.addEventListener('resize', onResize);
    return () => {
      window.removeEventListener('resize', onResize);
      window.clearTimeout(saveTimer.current);
    };
  }, []);

  useEffect(() => {
    if (!phone.call && established.length === 0) {
      return;
    }
    const id = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(id);
  }, [phone.call, established.length]);

  useEffect(() => {
    if (!phone.call) {
      setXfer(false);
      setXferPick(null);
      setDigits('');
      setFavs([]);
      setDirHits([]);
      setDtmfEcho('');
      setShowPad(true);
    }
  }, [phone.call]);

  useEffect(() => {
    if (!xfer) {
      setFavs([]);
      setDirHits([]);
      return;
    }
    let cancelled = false;
    void api('GET', '/api/v1/directory/favorites').then((res) => {
      if (cancelled || !res.ok) {
        return;
      }
      const list = Array.isArray(res.data.items) ? (res.data.items as FavRow[]) : [];
      setFavs(list);
      setFavCaps(capsFromApi(res.data as Record<string, unknown>));
    });
    return () => {
      cancelled = true;
    };
  }, [xfer]);

  useEffect(() => {
    if (!xfer) {
      return;
    }
    const q = digits.trim();
    if (q === '') {
      setDirHits([]);
      return;
    }
    const timer = window.setTimeout(() => {
      const params = new URLSearchParams({ limit: '8', q });
      void api('GET', '/api/v1/directory/contacts?' + params.toString()).then((res) => {
        if (!res.ok) {
          return;
        }
        setDirHits(Array.isArray(res.data.items) ? (res.data.items as DirContact[]) : []);
      });
    }, 180);
    return () => window.clearTimeout(timer);
  }, [xfer, digits]);

  const xferHits = useMemo((): XferHit[] => {
    const q = digits.trim();
    const seen = new Set<string>();
    const out: XferHit[] = [];
    for (const row of favs) {
      const number = contactNumber(row.contact);
      const name = String(row.contact?.name ?? '').trim();
      if (number === '' || seen.has(number) || !matchQuery(name, number, q)) {
        continue;
      }
      seen.add(number);
      out.push({ key: 'fav:' + row.ref, name, number, source: 'fav' });
    }
    if (q !== '') {
      for (const row of dirHits) {
        const number = contactNumber(row);
        const name = String(row.name ?? '').trim();
        if (number === '' || seen.has(number) || !matchQuery(name, number, q)) {
          continue;
        }
        seen.add(number);
        out.push({ key: 'dir:' + number, name, number, source: 'dir' });
      }
      const typed = dialableNumber(q);
      if (typed !== '' && !seen.has(typed)) {
        out.unshift({ key: 'typed:' + typed, name: '', number: typed, source: 'dir' });
      }
    }
    return out.slice(0, 8);
  }, [digits, dirHits, favs]);

  function closeXfer(): void {
    setXfer(false);
    setXferPick(null);
    setDigits('');
    setDirHits([]);
  }

  function openXfer(): void {
    setDigits('');
    setDirHits([]);
    setXferPick(null);
    setXfer(true);
  }

  function resolveXfer(raw: string): { number: string; name: string } | null {
    const q = raw.trim();
    const typed = dialableNumber(q);
    const lower = q.toLowerCase();
    if (xferPick && (q === '' || matchQuery(xferPick.name, xferPick.number, q) || xferPick.number === typed)) {
      return xferPick;
    }
    const hit =
      xferHits.find(
        (row) => row.number === typed || row.number === q || (lower !== '' && row.name.toLowerCase() === lower),
      ) ?? (xferHits.length === 1 ? xferHits[0] : undefined);
    if (hit) {
      return hit;
    }
    if (typed !== '') {
      return { number: typed, name: '' };
    }
    return null;
  }

  function runXfer(raw: string, kind: 'blind' | 'consult'): void {
    const dest = resolveXfer(raw);
    const n = dest?.number ?? '';
    if (n === '') {
      return;
    }
    const label = partyLabel(dest?.name ?? '', n) || n;
    if (kind === 'consult') {
      void phone.consult(n);
    } else {
      void phone.blindTransfer(n);
      toast.success(t('phone.xfer_sent', { name: label }));
    }
    closeXfer();
  }

  function xferHint(kind: 'blind' | 'consult'): string {
    return kind === 'consult'
      ? `${t('phone.consult')}. ${t('phone.xfer_ask_help')}`
      : `${t('phone.blind')}. ${t('phone.xfer_send_help')}`;
  }

  useEffect(() => {
    if (!phone.call) {
      return;
    }
    function onKeyDown(e: KeyboardEvent): void {
      if (e.ctrlKey || e.metaKey || e.altKey) {
        return;
      }
      if (xfer) {
        if (e.key === 'Escape' && !isEditableTarget(e.target)) {
          e.preventDefault();
          closeXfer();
        }
        return;
      }
      if (isEditableTarget(e.target)) {
        return;
      }
      if (e.key === 'Backspace') {
        e.preventDefault();
        setDtmfEcho((d) => d.slice(0, -1));
        return;
      }
      if (/^[0-9*#]$/.test(e.key)) {
        e.preventDefault();
        void phone.sendDtmf(e.key);
        setDtmfEcho((d) => (d + e.key).slice(-24));
        if (!showPad) {
          setShowPad(true);
        }
      }
    }
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [phone, phone.call, showPad, xfer]);

  function pressDtmf(tone: string): void {
    void phone.sendDtmf(tone);
    setDtmfEcho((d) => (d + tone).slice(-24));
  }

  function persist(next: Box): void {
    const clamped = clampBox(next);
    setBox(clamped);
    boxRef.current = clamped;
    window.clearTimeout(saveTimer.current);
    saveTimer.current = window.setTimeout(() => {
      try {
        window.localStorage.setItem(STORAGE, JSON.stringify(clamped));
      } catch {
        /* ignore quota */
      }
    }, 200);
  }

  function onMovePointerDown(e: ReactPointerEvent<HTMLElement>): void {
    if (e.button !== 0) {
      return;
    }
    try {
      e.currentTarget.setPointerCapture?.(e.pointerId);
    } catch {
      /* jsdom / older browsers */
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const origin = boxRef.current;
    let started = false;

    function move(ev: PointerEvent): void {
      const dx = ev.clientX - startX;
      const dy = ev.clientY - startY;
      if (!started) {
        if (Math.hypot(dx, dy) < 6) {
          return;
        }
        started = true;
        setDragging(true);
      }
      ev.preventDefault();
      persist({ ...origin, x: origin.x + dx, y: origin.y + dy });
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      setDragging(false);
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  function onResizePointerDown(e: ReactPointerEvent<HTMLSpanElement>): void {
    e.preventDefault();
    e.stopPropagation();
    try {
      e.currentTarget.setPointerCapture?.(e.pointerId);
    } catch {
      /* jsdom / older browsers */
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const origin = boxRef.current;

    function move(ev: PointerEvent): void {
      persist({
        ...origin,
        w: origin.w + (ev.clientX - startX),
        h: origin.h + (ev.clientY - startY),
      });
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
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

  if (established.length === 0 && !phone.call) {
    return null;
  }
  // Test audio shows its call in its own window.
  if (phone.calls.length > 0 && phone.calls.every((line) => line.test)) {
    return null;
  }

  const consulting = phone.call?.consulting ?? null;
  const xferDest = resolveXfer(digits);
  const dialing = Boolean(phone.call?.dialing);
  const statusLabel = phone.call
    ? dialing
      ? t('phone.dialing')
      : consulting
        ? t('phone.consulting')
        : phone.call.held
          ? t('phone.held')
          : t('phone.talking')
    : t('phone.lines');
  const heroTone = phone.call?.held ? 'held' : dialing ? 'dialing' : consulting ? 'consult' : phone.call ? 'live' : 'idle';

  return (
    <div
      className={`portal-dock${dragging ? ' is-dragging' : ''}`}
      role="region"
      aria-label={t('phone.in_call')}
      style={{ left: box.x, top: box.y, width: box.w, height: box.h }}
    >
      <header className="portal-dock-head" onPointerDown={onMovePointerDown}>
        <span className="portal-dock-grip" aria-hidden="true">
          <span />
          <span />
          <span />
        </span>
        <div className="portal-dock-head__title">
          <strong>{t('phone.in_call')}</strong>
          {phone.call ? <span className={`portal-dock-head__state is-${heroTone}`}>{statusLabel}</span> : null}
        </div>
        {phone.waitingCount > 0 ? (
          <span className="portal-dock-wait">{t('phone.waiting_count', { count: String(phone.waitingCount) })}</span>
        ) : null}
      </header>

      <div className="portal-dock-body">
        <div className="portal-dock-main">
          {phone.call ? (
            <div className={`portal-dock-hero is-${heroTone}`}>
              <div className="portal-dock-avatar" aria-hidden="true">
                <span>{peerInitials(phone.call.peer)}</span>
                <i className="portal-dock-avatar__pulse" />
              </div>
              <div className="portal-dock-peer">{phone.call.peer}</div>
              <div className="portal-dock-timer">{fmt(now - phone.call.startedAt)}</div>
              {dtmfEcho ? <div className="portal-dock-dtmf" aria-live="polite">{dtmfEcho}</div> : null}
              <div className="portal-dock-chips">
                <span className={`portal-dock-chip is-${heroTone}`}>{statusLabel}</span>
                {phone.call.muted ? <span className="portal-dock-chip is-muted">{t('phone.mute')}</span> : null}
                {consulting ? <span className="portal-dock-chip is-consult">{consulting}</span> : null}
                {phone.call.played ? (
                  <span className="portal-dock-chip">{t('phone.played', { name: phone.call.played })}</span>
                ) : null}
              </div>
            </div>
          ) : (
            <div className="portal-dock-hero is-idle">
              <div className="portal-dock-peer">{t('phone.lines')}</div>
            </div>
          )}

          {showLines ? (
            <ul className="portal-dock-lines" aria-label={t('phone.lines')}>
              {phone.calls.map((line) => {
                const isActive = line.id === activeId && !line.waiting;
                return (
                  <li key={line.id}>
                    <button
                      type="button"
                      className={`portal-dock-line${isActive ? ' is-active' : ''}${line.waiting ? ' is-waiting' : ''}${line.held ? ' is-held' : ''}`}
                      onClick={() => void phone.switchTo(line.id)}
                      disabled={Boolean(consulting) && !line.waiting}
                    >
                      <strong>{line.peer}</strong>
                      <small>{lineState(line, t)}</small>
                    </button>
                    {line.waiting ? (
                      <button type="button" className="portal-dock-ctrl" onClick={() => void phone.hangupCall(line.id)}>
                        {t('phone.decline')}
                      </button>
                    ) : null}
                  </li>
                );
              })}
            </ul>
          ) : null}
        </div>

        {parkedBoardVisible ? null : (
          <ParkedCallsPanel
            variant="dock"
            slots={parked.slots}
            calls={parked.calls}
            pickupBusy={pickupBusy}
            onPickup={(slot) => void pickupParked(slot)}
          />
        )}

        {consulting ? (
          <div className="portal-dock-xfer portal-dock-xfer--live">
            <div className="portal-dock-xfer__kicker">{t('phone.consulting_with', { name: consulting })}</div>
            <p className="portal-dock-xfer__empty">{t('phone.consult_held')}</p>
            <div className="portal-dock-xfer__actions">
              <button type="button" className="portal-dock-ctrl portal-dock-ctrl--primary" onClick={() => void phone.completeConsult()}>
                {t('phone.complete_xfer')}
              </button>
              <button type="button" className="portal-dock-ctrl" onClick={() => void phone.cancelConsult()}>
                {t('phone.return_caller')}
              </button>
            </div>
          </div>
        ) : xfer ? (
          <form
            className="portal-dock-xfer portal-dock-xfer--quick"
            onSubmit={(e) => {
              e.preventDefault();
              runXfer(digits, 'blind');
            }}
          >
            <div className="portal-dock-xfer__kicker">{t('phone.xfer_title')}</div>
            <LimitsHelp t={td} caps={favCaps} count={favs.length} compact />
            <div className="portal-dock-xfer__search">
              <input
                id="portal-dock-xfer-q"
                value={digits}
                onChange={(e) => {
                  setDigits(e.target.value);
                  setXferPick(null);
                }}
                onKeyDown={(e) => {
                  if (e.key === 'Escape') {
                    e.preventDefault();
                    closeXfer();
                  }
                }}
                placeholder={t('phone.xfer_placeholder')}
                aria-label={t('phone.xfer_search')}
                autoComplete="off"
                autoFocus
              />
              <button type="button" className="portal-dock-xfer__close" onClick={closeXfer} aria-label={t('phone.cancel')}>
                {t('phone.cancel')}
              </button>
            </div>
            {xferHits.length > 0 ? (
              <ul className="portal-dock-xfer__hits" role="listbox" aria-label={t('phone.xfer_people')}>
                {xferHits.map((hit) => {
                  const who = hit.name || hit.number;
                  const picked = xferPick?.number === hit.number;
                  return (
                    <li key={hit.key} className={picked ? 'is-picked' : undefined}>
                      <button
                        type="button"
                        role="option"
                        aria-selected={picked}
                        className="portal-dock-xfer__hit"
                        onClick={() => setXferPick(hit)}
                      >
                        <span className="portal-dock-xfer__who">
                          <strong>{hit.name || t('phone.xfer_to')}</strong>
                          <span className="portal-dock-xfer__num">{hit.number}</span>
                        </span>
                      </button>
                      <div className="portal-dock-xfer__go">
                        <button
                          type="button"
                          className="portal-dock-xfer__kind-btn portal-dock-xfer__kind-btn--blind"
                          title={xferHint('blind')}
                          aria-label={t('phone.xfer_blind_for', { name: who })}
                          onClick={() => runXfer(hit.number, 'blind')}
                        >
                          <IconBlindTransfer />
                        </button>
                        <button
                          type="button"
                          className="portal-dock-xfer__kind-btn portal-dock-xfer__kind-btn--attended"
                          title={xferHint('consult')}
                          aria-label={t('phone.xfer_attended_for', { name: who })}
                          onClick={() => runXfer(hit.number, 'consult')}
                        >
                          <IconAttendedTransfer />
                        </button>
                      </div>
                    </li>
                  );
                })}
              </ul>
            ) : digits.trim() !== '' ? (
              <p className="portal-dock-xfer__empty">{t('phone.xfer_no_matches')}</p>
            ) : (
              <p className="portal-dock-xfer__empty">{t('phone.xfer_people_hint')}</p>
            )}
            <div className="portal-dock-xfer__kinds">
              <button
                type="submit"
                className="portal-dock-xfer__kind portal-dock-xfer__kind--blind"
                disabled={!xferDest}
                title={xferDest ? xferHint('blind') : t('phone.xfer_need_dest')}
              >
                <span className="portal-dock-xfer__kind-icon">
                  <IconBlindTransfer />
                </span>
                <span>{t('phone.blind')}</span>
              </button>
              <button
                type="button"
                className="portal-dock-xfer__kind portal-dock-xfer__kind--attended"
                disabled={!xferDest}
                title={xferDest ? xferHint('consult') : t('phone.xfer_need_dest')}
                onClick={() => runXfer(digits, 'consult')}
              >
                <span className="portal-dock-xfer__kind-icon">
                  <IconAttendedTransfer />
                </span>
                <span>{t('phone.consult')}</span>
              </button>
            </div>
          </form>
        ) : (
          <div className="portal-dock-actions">
            {phone.call ? (
              <>
                {dialing ? null : (
                  <>
                    {showPad ? (
                      <div className="portal-dock-pad" aria-label={t('phone.pad')}>
                        {DTMF_KEYS.map((key) => (
                          <button key={key} type="button" className="portal-dock-pad-key" onClick={() => pressDtmf(key)}>
                            {key}
                          </button>
                        ))}
                      </div>
                    ) : null}
                    <div className="portal-dock-actions__row">
                      <DockAct
                        label={t('phone.pad')}
                        active={showPad}
                        icon={<IconKeypad />}
                        onClick={() => setShowPad((v) => !v)}
                      />
                      <DockAct
                        label={phone.call.muted ? t('phone.unmute') : t('phone.mute')}
                        active={phone.call.muted}
                        icon={<IconMic muted={phone.call.muted} />}
                        onClick={() => phone.setMuted(!phone.call?.muted)}
                      />
                      <DockAct
                        label={phone.call.held ? t('phone.resume') : t('phone.hold')}
                        active={phone.call.held}
                        icon={<IconPause resume={phone.call.held} />}
                        onClick={() => void phone.setHeld(!phone.call?.held)}
                      />
                      <DockAct label={t('phone.transfer')} icon={<IconTransfer />} onClick={() => openXfer()} />
                      <DockAct
                        label={parkBusy ? t('phone.parking') : t('phone.park')}
                        icon={<IconPark />}
                        disabled={parkBusy}
                        onClick={() => {
                          if (parkBusy) {
                            return;
                          }
                          setParkBusy(true);
                          toast.info(t('phone.parking'));
                          void (async () => {
                            try {
                              await phone.park(parked.lotExtension);
                              setParkBusy(false);
                              const mine = await parked.refreshUntilMine();
                              toast.success(
                                mine ? t('phone.parked_on', { slot: mine.slot }) : t('phone.parked'),
                              );
                            } catch {
                              setParkBusy(false);
                              toast.error(t('phone.park_unavailable'));
                            }
                          })();
                        }}
                      />
                    </div>
                  </>
                )}
                <button type="button" className="portal-dock-hang" onClick={() => void phone.hangup()}>
                  <IconHangup />
                  <span>{t('phone.hangup')}</span>
                </button>
              </>
            ) : waiting.length > 0 ? (
              <div className="portal-dock-actions__row portal-dock-actions__row--incoming">
                <DockAct
                  label={t('phone.answer')}
                  tone="success"
                  icon={<IconAnswer />}
                  onClick={() => void phone.answer()}
                />
                <DockAct label={t('phone.decline')} tone="danger" icon={<IconHangup />} onClick={() => void phone.decline()} />
              </div>
            ) : null}
          </div>
        )}
        {phone.call && (consulting || xfer) ? (
          <button type="button" className="portal-dock-hang" onClick={() => void phone.hangup()}>
            <IconHangup />
            <span>{t('phone.hangup')}</span>
          </button>
        ) : null}
      </div>

      <span
        className="portal-dock-resize"
        onPointerDown={onResizePointerDown}
        role="separator"
        aria-label={t('phone.resize_widget')}
      />
    </div>
  );
}
