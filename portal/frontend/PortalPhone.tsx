import { createContext, useCallback, useContext, useMemo, useRef, useState, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { Invitation, Inviter, Registerer, SessionState, UserAgent, type Session } from 'sip.js';
import { api } from '@captaincore/api';
import { playRingback, playRingtone, stopRingtone, unlockRingtone } from './ringtone';
import { partyLabel } from './format';
import { applyPhoneLoad, jitterMs } from './portalLoadTune';
import { inviteDialOptions } from './portalGreet';

function sessionInt(session: Record<string, unknown>, key: string): number {
  const n = Number(session[key]);
  return Number.isFinite(n) && n >= 0 ? n : 0;
}

export type PhoneStatus = 'offline' | 'enabling' | 'registered' | 'reconnecting';

export type Incoming = { from: string; waiting: boolean };

export type LiveCall = {
  peer: string;
  startedAt: number;
  muted: boolean;
  held: boolean;
  consulting: string | null;
  dialing: boolean;
  played: string | null;
};

export type PhoneLine = {
  id: string;
  peer: string;
  startedAt: number;
  muted: boolean;
  held: boolean;
  waiting: boolean;
  consulting: string | null;
  dialing: boolean;
  played: string | null;
  /** The echo test of Test audio; its own window shows it, not the call panel. */
  test?: boolean;
};

type InternalLeg = PhoneLine & { session: Session };

type PhoneApi = {
  status: PhoneStatus;
  error: string;
  needsApply: boolean;
  incoming: Incoming | null;
  call: LiveCall | null;
  calls: PhoneLine[];
  waitingCount: number;
  otherTab: boolean;
  enable: () => Promise<void>;
  errorDetail: string;
  /** Gives the id of the new call, or null when it could not be placed. */
  dial: (number: string, opts?: { greetId?: string; greetLabel?: string; test?: boolean }) => Promise<string | null>;
  audioStats: (id: string) => Promise<Array<Record<string, unknown>> | null>;
  answer: () => Promise<void>;
  decline: () => Promise<void>;
  ignoreRing: () => void;
  hangup: () => Promise<void>;
  hangupCall: (id: string) => Promise<void>;
  switchTo: (id: string) => Promise<void>;
  setMuted: (muted: boolean) => void;
  setHeld: (held: boolean) => Promise<void>;
  consult: (number: string) => Promise<void>;
  completeConsult: () => Promise<void>;
  cancelConsult: () => Promise<void>;
  blindTransfer: (number: string) => Promise<void>;
  park: (lotExtension?: string) => Promise<void>;
  sendDtmf: (tone: string) => Promise<void>;
};

const PhoneContext = createContext<PhoneApi | null>(null);

const LOCK = 'captain-portal-phone';

type TransportHooks = {
  onConnect?: () => void;
  onDisconnect?: (error?: Error) => void;
};

function remoteName(session: Session): string {
  const uri = session.remoteIdentity?.uri;
  const user = uri?.user ? String(uri.user) : '';
  const display = String(session.remoteIdentity?.displayName ?? '').trim();
  return partyLabel(display, user) || (uri ? uri.toString() : 'Unknown');
}

function attachAudio(session: Session): boolean {
  const handler = session.sessionDescriptionHandler as { remoteMediaStream?: MediaStream } | undefined;
  const stream = handler?.remoteMediaStream;
  if (!stream || stream.getAudioTracks().length === 0) {
    stream?.addEventListener('addtrack', () => {
      attachAudio(session);
    }, { once: true });
    return false;
  }
  let el = document.getElementById('captain-portal-remote-audio') as HTMLAudioElement | null;
  if (!el) {
    el = document.createElement('audio');
    el.id = 'captain-portal-remote-audio';
    el.autoplay = true;
    el.setAttribute('playsinline', 'true');
    document.body.appendChild(el);
  }
  el.srcObject = stream;
  void el.play().catch(() => {
    /* autoplay may wait until the next click; in-call buttons still play */
  });
  return true;
}

async function applyHold(session: Session, held: boolean, iceGatheringTimeout: number): Promise<void> {
  await session.invite({
    sessionDescriptionHandlerOptions: { hold: held, iceGatheringTimeout },
  });
}

/**
 * Tear down a SIP session correctly for its state.
 * Outbound ringing is Establishing - BYE is invalid there; CANCEL is required
 * so Asterisk aborts Dial() and the B-party stops ringing.
 */
export async function endSipSession(session: Session): Promise<void> {
  const state = session.state;
  if (state === SessionState.Terminated || state === SessionState.Terminating) {
    return;
  }
  try {
    if (session instanceof Invitation) {
      if (state === SessionState.Established) {
        await session.bye();
      } else {
        await session.reject();
      }
      return;
    }
    if (session instanceof Inviter) {
      if (state === SessionState.Established) {
        await session.bye();
      } else {
        await session.cancel();
      }
      return;
    }
    await session.bye();
  } catch {
    try {
      session.dispose();
    } catch {
      /* already gone */
    }
  }
}

function toLive(leg: InternalLeg): LiveCall {
  return {
    peer: leg.peer,
    startedAt: leg.startedAt,
    muted: leg.muted,
    held: leg.held,
    consulting: leg.consulting,
    dialing: leg.dialing,
    played: leg.played,
  };
}

function toLine(leg: InternalLeg): PhoneLine {
  const { session: _session, ...line } = leg;
  return line;
}

export function PortalPhoneProvider({ children, dnd = false }: { children: ReactNode; dnd?: boolean }) {
  const t = useT('portal');
  const [status, setStatus] = useState<PhoneStatus>('offline');
  const [error, setError] = useState('');
  const [errorDetail, setErrorDetail] = useState('');
  const [needsApply, setNeedsApply] = useState(false);
  const [incoming, setIncoming] = useState<Incoming | null>(null);
  const [call, setCall] = useState<LiveCall | null>(null);
  const [calls, setCalls] = useState<PhoneLine[]>([]);
  const [otherTab, setOtherTab] = useState(false);
  const uaRef = useRef<UserAgent | null>(null);
  const registererRef = useRef<Registerer | null>(null);
  const wantPhoneRef = useRef(false);
  const registerRetryRef = useRef(0);
  const registerBusyRef = useRef(false);
  const sipHostRef = useRef('localhost');
  const iceTimeoutRef = useRef(0);
  const legsRef = useRef<Map<string, InternalLeg>>(new Map());
  const activeIdRef = useRef<string | null>(null);
  const seqRef = useRef(0);
  const consultRef = useRef<Session | null>(null);
  const lockOwnedRef = useRef(false);
  const dndRef = useRef(dnd);
  dndRef.current = dnd;

  const publish = useCallback(() => {
    const list = [...legsRef.current.values()].map(toLine);
    setCalls(list);
    const active = activeIdRef.current ? legsRef.current.get(activeIdRef.current) : undefined;
    setCall(active && !active.waiting ? toLive(active) : null);
    const waiters = [...legsRef.current.values()].filter((leg) => leg.waiting);
    const busy = [...legsRef.current.values()].some((leg) => !leg.waiting);
    const outboundRing = [...legsRef.current.values()].some((leg) => leg.dialing);
    setIncoming(waiters[0] ? { from: waiters[0].peer, waiting: busy } : null);
    if (waiters.length === 0 && !outboundRing) {
      stopRingtone();
    }
  }, []);

  const activeLeg = (): InternalLeg | undefined => {
    const id = activeIdRef.current;
    return id ? legsRef.current.get(id) : undefined;
  };

  const holdLeg = async (leg: InternalLeg): Promise<void> => {
    if (leg.waiting || leg.held) {
      return;
    }
    try {
      await applyHold(leg.session, true, iceTimeoutRef.current);
    } catch {
      /* hold not supported on this session */
    }
    leg.held = true;
    if (consultRef.current) {
      try {
        await endSipSession(consultRef.current);
      } catch {
        /* already gone */
      }
      consultRef.current = null;
      leg.consulting = null;
    }
  };

  const resumeLeg = async (leg: InternalLeg): Promise<void> => {
    if (leg.waiting) {
      return;
    }
    try {
      if (leg.held) {
        await applyHold(leg.session, false, iceTimeoutRef.current);
      }
    } catch {
      /* ignore */
    }
    leg.held = false;
    activeIdRef.current = leg.id;
    attachAudio(leg.session);
  };

  const dropLeg = (id: string): void => {
    legsRef.current.delete(id);
    if (activeIdRef.current === id) {
      const next = [...legsRef.current.values()].find((leg) => !leg.waiting);
      activeIdRef.current = next?.id ?? null;
    }
  };

  const watchSession = (leg: InternalLeg): void => {
    leg.session.stateChange.addListener((state) => {
      const current = legsRef.current.get(leg.id);
      if (!current) {
        return;
      }
      if (state === SessionState.Established) {
        current.waiting = false;
        current.dialing = false;
        stopRingtone();
        if (!current.held && activeIdRef.current === current.id) {
          attachAudio(current.session);
        }
        publish();
      }
      if (state === SessionState.Terminated) {
        dropLeg(leg.id);
        const next = activeIdRef.current ? legsRef.current.get(activeIdRef.current) : undefined;
        if (next && !next.waiting && next.held) {
          void resumeLeg(next).then(publish);
          return;
        }
        publish();
      }
    });
  };

  const addLeg = (session: Session, peer: string, waiting: boolean, dialing = false, played: string | null = null): InternalLeg => {
    const id = `leg-${++seqRef.current}`;
    const leg: InternalLeg = {
      id,
      session,
      peer,
      startedAt: Date.now(),
      muted: false,
      held: false,
      waiting,
      consulting: null,
      dialing,
      played,
    };
    legsRef.current.set(id, leg);
    watchSession(leg);
    return leg;
  };

  const onInvite = useCallback(
    (invitation: Invitation) => {
      if (dndRef.current) {
        try {
          void invitation.reject({ statusCode: 486, reasonPhrase: 'Busy Here' });
        } catch {
          /* ignore */
        }
        return;
      }
      const busy = [...legsRef.current.values()].some((leg) => !leg.waiting);
      const leg = addLeg(invitation, remoteName(invitation), true);
      if (!busy) {
        activeIdRef.current = null;
      }
      void playRingtone();
      publish();
      if (document.hidden && typeof Notification !== 'undefined' && Notification.permission === 'granted') {
        try {
          const n = new Notification(leg.peer, {
            body: busy ? t('phone.waiting') : t('phone.incoming'),
            tag: 'captain-portal-invite',
          });
          n.onclick = () => window.focus();
        } catch {
          /* ignore */
        }
      }
    },
    [publish],
  );

  const enable = useCallback(
    async () => {
      setError('');
      setErrorDetail('');
      setStatus('enabling');
      try {
        await unlockRingtone();
        const media = navigator.mediaDevices;
        if (!media?.getUserMedia) {
          setStatus('offline');
          setError('mic_missing');
          return;
        }
        const stream = await media.getUserMedia({ audio: true, video: false });
        stream.getTracks().forEach((t) => t.stop());
      } catch (err) {
        const name = err instanceof DOMException ? err.name : '';
        setStatus('offline');
        setError(name === 'NotFoundError' ? 'mic_missing' : 'mic_denied');
        return;
      }
      if (typeof Notification !== 'undefined' && Notification.permission === 'default') {
        try {
          const ask = Notification.requestPermission;
          if (typeof ask === 'function') {
            await ask.call(Notification);
          }
        } catch {
          /* always-on alerts; browser may still deny */
        }
      }
      if (navigator.locks && !lockOwnedRef.current) {
        const got = await new Promise<boolean>((resolve) => {
          void navigator.locks.request(LOCK, { ifAvailable: true }, async (lock) => {
            if (lock === null) {
              resolve(false);
              return;
            }
            lockOwnedRef.current = true;
            resolve(true);
            await new Promise<void>((done) => {
              window.addEventListener(
                'pagehide',
                () => {
                  lockOwnedRef.current = false;
                  done();
                },
                { once: true },
              );
            });
          });
        });
        if (!got) {
          setOtherTab(true);
          setStatus('offline');
          setError('other_tab');
          return;
        }
        setOtherTab(false);
      }
      const res = await api('POST', '/api/v1/portal/phone/session', {});
      const session = (res.data.session ?? res.data) as Record<string, unknown>;
      if (!res.ok) {
        setStatus('offline');
        setError('session_failed');
        setErrorDetail(typeof res.data.message === 'string' ? res.data.message : '');
        return;
      }
      const pendingApply = Boolean(session.needs_apply);
      setNeedsApply(pendingApply);
      if (pendingApply) {
        setStatus('offline');
        setError('needs_apply');
        return;
      }
      const sip = (session.sip ?? {}) as Record<string, string>;
      const ice = Array.isArray(session.ice_servers) ? (session.ice_servers as RTCIceServer[]) : [];
      const uri = UserAgent.makeURI(String(sip.uri ?? ''));
      const wss = String(session.wss_url ?? '');
      if (!uri || wss === '') {
        setStatus('offline');
        setError('session_failed');
        return;
      }
      sipHostRef.current = uri.host;
      iceTimeoutRef.current = sessionInt(session, 'ice_gathering_timeout_ms');
      applyPhoneLoad(session);
      const startupJitter = sessionInt(session, 'startup_jitter_ms');
      if (startupJitter > 0) {
        await new Promise((resolve) => window.setTimeout(resolve, jitterMs(0, startupJitter)));
      }
      wantPhoneRef.current = true;
      window.clearTimeout(registerRetryRef.current);
      if (uaRef.current) {
        void uaRef.current.stop();
      }
      const recMin = sessionInt(session, 'reconnect_delay_ms');
      const recMax = Math.max(recMin, sessionInt(session, 'reconnect_max_ms'));
      const keepAlive = sessionInt(session, 'keepalive_seconds');
      const ua = new UserAgent({
        uri,
        displayName: String(sip.display_name ?? ''),
        authorizationUsername: String(sip.authorization_username ?? ''),
        authorizationPassword: String(sip.password ?? ''),
        reconnectionAttempts: Math.max(1, sessionInt(session, 'reconnect_attempts')),
        reconnectionDelay: Math.max(1, Math.round(jitterMs(recMin, recMax) / 1000) || 1),
        transportOptions: {
          server: wss,
          ...(keepAlive > 0 ? { keepAliveInterval: keepAlive } : {}),
        },
        sessionDescriptionHandlerFactoryOptions: {
          iceGatheringTimeout: iceTimeoutRef.current,
          constraints: { audio: true, video: false },
          peerConnectionConfiguration: { iceServers: ice },
        },
        delegate: { onInvite },
      });
      uaRef.current = ua;
      const scheduleRegister = (registerer: Registerer): void => {
        if (!wantPhoneRef.current || registerBusyRef.current) {
          return;
        }
        registerBusyRef.current = true;
        setStatus('reconnecting');
        void registerer
          .register()
          .then(() => {
            registerBusyRef.current = false;
            if (wantPhoneRef.current) {
              setStatus('registered');
              setError('');
            }
          })
          .catch(() => {
            registerBusyRef.current = false;
            if (!wantPhoneRef.current) {
              return;
            }
            setStatus('reconnecting');
            window.clearTimeout(registerRetryRef.current);
            registerRetryRef.current = window.setTimeout(() => scheduleRegister(registerer), jitterMs(recMin, recMax));
          });
      };
      try {
        await ua.start();
        const expires = sessionInt(session, 'register_expires');
        const registerer = new Registerer(ua, expires > 0 ? { expires } : {});
        registererRef.current = registerer;
        let hadRegistered = false;
        registerer.stateChange.addListener((state) => {
          if (String(state) === 'Registered') {
            hadRegistered = true;
            setStatus('registered');
            setError('');
          }
          if (String(state) === 'Unregistered' && wantPhoneRef.current && hadRegistered) {
            setStatus('reconnecting');
            scheduleRegister(registerer);
          }
        });
        const transport = ua.transport as unknown as TransportHooks;
        transport.onConnect = () => {
          if (wantPhoneRef.current) {
            scheduleRegister(registerer);
          }
        };
        transport.onDisconnect = () => setStatus((s) => (s === 'offline' ? s : 'reconnecting'));
        scheduleRegister(registerer);
      } catch {
        setStatus('offline');
        setError('session_failed');
      }
    },
    [onInvite],
  );

  const acceptWaiting = async (leg: InternalLeg): Promise<void> => {
    const current = activeLeg();
    if (current && current.id !== leg.id && !current.waiting) {
      await holdLeg(current);
    }
    activeIdRef.current = leg.id;
    if (leg.session instanceof Invitation && leg.waiting) {
      await (leg.session as Invitation).accept({
        sessionDescriptionHandlerOptions: { iceGatheringTimeout: iceTimeoutRef.current },
      });
    }
    leg.waiting = false;
    stopRingtone();
    publish();
  };

  const switchTo = useCallback(
    async (id: string) => {
      const target = legsRef.current.get(id);
      if (!target) {
        return;
      }
      if (target.waiting) {
        await acceptWaiting(target);
        return;
      }
      const current = activeLeg();
      if (current && current.id !== target.id && !current.waiting) {
        await holdLeg(current);
      }
      await resumeLeg(target);
      publish();
    },
    [publish],
  );

  const dial = useCallback(
    async (number: string, opts?: { greetId?: string; greetLabel?: string; test?: boolean }): Promise<string | null> => {
      const ua = uaRef.current;
      const digits = number.replace(/[^\d*#+]/g, '');
      if (!ua || digits === '') {
        return null;
      }
      const target = UserAgent.makeURI(`sip:${digits}@${sipHostRef.current}`);
      if (!target) {
        return null;
      }
      const current = activeLeg();
      if (current && !current.waiting) {
        await holdLeg(current);
      }
      const inviter = new Inviter(ua, target, { earlyMedia: false });
      const headers = inviteDialOptions(opts?.greetId, iceTimeoutRef.current);
      const played = headers.extraHeaders ? (opts?.greetLabel ?? '').trim() || null : null;
      const leg = addLeg(inviter, digits, false, true, played);
      leg.test = opts?.test === true;
      activeIdRef.current = leg.id;
      publish();
      void playRingback();
      try {
        await inviter.invite(headers);
      } catch {
        /* CANCEL or far-end reject while still ringing */
      }
      return leg.id;
    },
    [publish],
  );

  const setHeld = useCallback(
    async (held: boolean) => {
      const leg = activeLeg();
      if (!leg || leg.waiting) {
        return;
      }
      if (held) {
        await holdLeg(leg);
      } else {
        await resumeLeg(leg);
      }
      publish();
    },
    [publish],
  );

  const answer = useCallback(async () => {
    const waiter = [...legsRef.current.values()].find((leg) => leg.waiting);
    if (!waiter) {
      return;
    }
    await acceptWaiting(waiter);
  }, [publish]);

  const decline = useCallback(async () => {
    const waiter = [...legsRef.current.values()].find((leg) => leg.waiting);
    if (!waiter) {
      return;
    }
    legsRef.current.delete(waiter.id);
    publish();
    try {
      await (waiter.session as Invitation).reject();
    } catch {
      /* already gone */
    }
  }, [publish]);

  const ignoreRing = useCallback(() => {
    stopRingtone();
  }, []);

  const hangupCall = useCallback(
    async (id: string) => {
      const leg = legsRef.current.get(id);
      if (!leg) {
        return;
      }
      if (consultRef.current && activeIdRef.current === id) {
        try {
          await endSipSession(consultRef.current);
        } catch {
          /* already gone */
        }
        consultRef.current = null;
      }
      try {
        await endSipSession(leg.session);
      } catch {
        /* already gone */
      }
      dropLeg(id);
      const next = activeIdRef.current ? legsRef.current.get(activeIdRef.current) : undefined;
      if (next && !next.waiting) {
        await resumeLeg(next);
      }
      publish();
    },
    [publish],
  );

  const hangup = useCallback(async () => {
    const id = activeIdRef.current ?? [...legsRef.current.values()].find((leg) => !leg.waiting)?.id;
    if (id) {
      await hangupCall(id);
    }
  }, [hangupCall]);

  const digitsFor = (number: string): string => number.replace(/[^\d*#+]/g, '');

  const consult = useCallback(
    async (number: string) => {
      const ua = uaRef.current;
      const leg = activeLeg();
      const digits = digitsFor(number);
      if (!ua || !leg || leg.waiting || digits === '') {
        return;
      }
      await applyHold(leg.session, true, iceTimeoutRef.current);
      leg.held = true;
      const target = UserAgent.makeURI(`sip:${digits}@${sipHostRef.current}`);
      if (!target) {
        return;
      }
      const inviter = new Inviter(ua, target, { earlyMedia: true });
      consultRef.current = inviter;
      inviter.stateChange.addListener((state) => {
        if (state === SessionState.Established) {
          attachAudio(inviter);
          const current = legsRef.current.get(leg.id);
          if (current) {
            current.consulting = digits;
            publish();
          }
        }
        if (state === SessionState.Terminated && consultRef.current === inviter) {
          consultRef.current = null;
          const current = legsRef.current.get(leg.id);
          if (current) {
            current.consulting = null;
            publish();
          }
        }
      });
      leg.consulting = digits;
      publish();
      try {
        await inviter.invite({
          sessionDescriptionHandlerOptions: { iceGatheringTimeout: iceTimeoutRef.current },
        });
      } catch {
        /* CANCEL while consult is still ringing */
      }
    },
    [publish],
  );

  const completeConsult = useCallback(async () => {
    const leg = activeLeg();
    const session = leg?.session as (Session & { refer?: (target: Session) => Promise<void> }) | undefined;
    const consultSession = consultRef.current;
    if (!leg || !session?.refer || !consultSession) {
      return;
    }
    try {
      if (leg.held) {
        await applyHold(session, false, iceTimeoutRef.current);
        attachAudio(session);
      }
      leg.held = false;
      await session.refer(consultSession);
    } catch {
      return;
    }
    consultRef.current = null;
    leg.consulting = null;
    try {
      await endSipSession(consultSession);
    } catch {
      /* already gone */
    }
    try {
      await endSipSession(session);
    } catch {
      /* already gone */
    }
    dropLeg(leg.id);
    publish();
  }, [publish]);

  const cancelConsult = useCallback(async () => {
    const consultSession = consultRef.current;
    consultRef.current = null;
    if (consultSession) {
      try {
        await endSipSession(consultSession);
      } catch {
        /* already gone */
      }
    }
    const leg = activeLeg();
    if (leg) {
      try {
        await applyHold(leg.session, false, iceTimeoutRef.current);
        attachAudio(leg.session);
      } catch {
        /* ignore */
      }
      leg.consulting = null;
      leg.held = false;
    }
    publish();
  }, [publish]);

  const referTo = useCallback(async (digits: string) => {
    const session = activeLeg()?.session as (Session & { refer?: (target: ReturnType<typeof UserAgent.makeURI>) => Promise<void> }) | undefined;
    if (!session?.refer || digits === '') {
      return;
    }
    const target = UserAgent.makeURI(`sip:${digits}@${sipHostRef.current}`);
    if (!target) {
      return;
    }
    await session.refer(target);
  }, []);

  const blindTransfer = useCallback(
    async (number: string) => {
      await referTo(digitsFor(number));
    },
    [referTo],
  );

  const sendDtmf = useCallback(async (tone: string) => {
    const digits = [...tone.trim().toUpperCase()].filter((ch) => /^[0-9A-D#*]$/.test(ch));
    if (digits.length === 0) {
      return;
    }
    const leg = activeLeg();
    if (!leg || leg.waiting) {
      return;
    }
    const session = leg.session;
    const tones = digits.join('');
    const sdh = session.sessionDescriptionHandler as
      | { sendDtmf?: (tones: string, options?: { duration: number; interToneGap: number }) => boolean }
      | undefined;
    try {
      if (sdh?.sendDtmf?.(tones, { duration: 200, interToneGap: 120 })) {
        await new Promise((resolve) => window.setTimeout(resolve, digits.length * 320 + 80));
        return;
      }
    } catch {
      /* fall through to INFO */
    }
    for (const digit of digits) {
      try {
        await session.info({
          requestOptions: {
            body: {
              contentDisposition: 'render',
              contentType: 'application/dtmf-relay',
              content: `Signal=${digit}\r\nDuration=200`,
            },
          },
        });
      } catch {
        /* ignore DTMF failures - call continues */
      }
      if (digits.length > 1) {
        await new Promise((resolve) => window.setTimeout(resolve, 80));
      }
    }
  }, []);

  const park = useCallback(async (lotExtension?: string) => {
    let lot = digitsFor(lotExtension ?? '');
    if (lot === '') {
      const res = await api('GET', '/api/v1/portal/parked-calls');
      if (res.ok && res.data && typeof res.data === 'object') {
        const data = res.data as { lot_extension?: string; slots?: Array<{ lot_extension?: string }> };
        lot = digitsFor(String(data.lot_extension ?? data.slots?.[0]?.lot_extension ?? ''));
      }
    }
    if (lot === '') {
      throw new Error('park_unavailable');
    }
    const session = activeLeg()?.session as (Session & { refer?: (target: ReturnType<typeof UserAgent.makeURI>) => Promise<void> }) | undefined;
    if (!session?.refer || session.state !== SessionState.Established) {
      throw new Error('park_unavailable');
    }
    const target = UserAgent.makeURI(`sip:${lot}@${sipHostRef.current}`);
    if (!target) {
      throw new Error('park_unavailable');
    }
    await session.refer(target);
    try {
      await hangup();
    } catch {
      /* REFER already dropped the local leg */
    }
  }, [hangup]);

  const setMuted = useCallback(
    (muted: boolean) => {
      const leg = activeLeg();
      if (!leg) {
        return;
      }
      const handler = leg.session.sessionDescriptionHandler as { peerConnection?: RTCPeerConnection } | undefined;
      handler?.peerConnection?.getSenders().forEach((sender) => {
        if (sender.track && sender.track.kind === 'audio') {
          sender.track.enabled = !muted;
        }
      });
      leg.muted = muted;
      publish();
    },
    [publish],
  );

  const audioStats = useCallback(async (id: string): Promise<Array<Record<string, unknown>> | null> => {
    const handler = legsRef.current.get(id)?.session.sessionDescriptionHandler as { peerConnection?: RTCPeerConnection } | undefined;
    try {
      const report = await handler?.peerConnection?.getStats();
      const rows: Array<Record<string, unknown>> = [];
      report?.forEach((row: Record<string, unknown>) => rows.push(row));
      return report ? rows : null;
    } catch {
      return null;
    }
  }, []);

  const waitingCount = calls.filter((line) => line.waiting).length;

  const value = useMemo<PhoneApi>(
    () => ({
      status,
      error,
      errorDetail,
      needsApply,
      incoming,
      call,
      calls,
      waitingCount,
      otherTab,
      enable,
      dial,
      audioStats,
      answer,
      decline,
      ignoreRing,
      hangup,
      hangupCall,
      switchTo,
      setMuted,
      setHeld,
      consult,
      completeConsult,
      cancelConsult,
      blindTransfer,
      park,
      sendDtmf,
    }),
    [
      status,
      error,
      errorDetail,
      needsApply,
      incoming,
      call,
      calls,
      waitingCount,
      otherTab,
      enable,
      dial,
      audioStats,
      answer,
      decline,
      ignoreRing,
      hangup,
      hangupCall,
      switchTo,
      setMuted,
      setHeld,
      consult,
      completeConsult,
      cancelConsult,
      blindTransfer,
      park,
      sendDtmf,
    ],
  );

  return <PhoneContext.Provider value={value}>{children}</PhoneContext.Provider>;
}

export function usePortalPhone(): PhoneApi {
  const ctx = useContext(PhoneContext);
  if (!ctx) {
    throw new Error('usePortalPhone requires PortalPhoneProvider');
  }
  return ctx;
}
