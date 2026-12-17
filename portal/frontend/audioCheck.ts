/** One look at the sound of a call, from the browser's own call statistics. */
export type AudioReading = {
  /** Microphone loudness 0..1, null when this browser does not say. */
  mic: number | null;
  /** Packets that came from the phone system. */
  received: number;
  /** The phone system reported that it got our packets. */
  heard: boolean;
  /** Round trip in milliseconds. */
  delayMs: number | null;
};

export type RowState = 'waiting' | 'ok' | 'bad';

export type AudioCheck = {
  mic: RowState | 'unknown';
  up: RowState;
  down: RowState;
  micLevel: number;
  delayMs: number | null;
};

/** Reports about our packets come about every five seconds, so a fault is certain only after two of them. */
export const GIVE_UP_MS = 12_000;
const MIC_HEARD = 0.01;
const MIN_PACKETS = 10;

export const EMPTY_CHECK: AudioCheck = { mic: 'waiting', up: 'waiting', down: 'waiting', micLevel: 0, delayMs: null };

export function readAudio(report: Iterable<Record<string, unknown>>): AudioReading {
  const out: AudioReading = { mic: null, received: 0, heard: false, delayMs: null };
  for (const row of report) {
    const kind = row.kind ?? row.mediaType;
    if (kind !== 'audio') {
      continue;
    }
    if (row.type === 'media-source' && typeof row.audioLevel === 'number') {
      out.mic = row.audioLevel;
    }
    if (row.type === 'inbound-rtp') {
      out.received += Number(row.packetsReceived) || 0;
    }
    if (row.type === 'remote-inbound-rtp') {
      out.heard = true;
      if (typeof row.roundTripTime === 'number') {
        out.delayMs = Math.round(row.roundTripTime * 1000);
      }
    }
  }
  return out;
}

/** What worked once stays good; a direction without sound turns bad after a fair wait. */
export function nextCheck(prev: AudioCheck, now: AudioReading, connectedMs: number): AudioCheck {
  const late = connectedMs >= GIVE_UP_MS;
  const direction = (was: RowState, works: boolean): RowState => (works || was === 'ok' ? 'ok' : late ? 'bad' : 'waiting');
  return {
    mic: prev.mic === 'ok' || (now.mic !== null && now.mic >= MIC_HEARD) ? 'ok' : now.mic === null ? 'unknown' : 'waiting',
    up: direction(prev.up, now.heard),
    down: direction(prev.down, now.received >= MIN_PACKETS),
    micLevel: now.mic ?? 0,
    delayMs: now.delayMs ?? prev.delayMs,
  };
}

/** The one sentence under the rows. */
export function verdict(check: AudioCheck): 'good' | 'none' | 'up' | 'down' | 'mic' | 'checking' {
  if (check.up === 'bad' && check.down === 'bad') return 'none';
  if (check.up === 'bad') return 'up';
  if (check.down === 'bad') return 'down';
  if (check.up === 'ok' && check.down === 'ok') return check.mic === 'waiting' ? 'mic' : 'good';
  return 'checking';
}
