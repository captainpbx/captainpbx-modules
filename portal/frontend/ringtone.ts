let ctx: AudioContext | null = null;
let timer: number | null = null;

function audio(): AudioContext {
  if (ctx === null || ctx.state === 'closed') {
    ctx = new AudioContext();
  }
  return ctx;
}

export async function unlockRingtone(): Promise<void> {
  const ac = audio();
  if (ac.state === 'suspended') {
    await ac.resume();
  }
}

export function stopRingtone(): void {
  if (timer !== null) {
    window.clearInterval(timer);
    timer = null;
  }
}

function tone(ac: AudioContext, freq: number, start: number, dur: number, level = 0.07): void {
  const osc = ac.createOscillator();
  const gain = ac.createGain();
  osc.type = 'sine';
  osc.frequency.value = freq;
  gain.gain.setValueAtTime(level, start);
  gain.gain.setValueAtTime(level, start + dur - 0.04);
  gain.gain.linearRampToValueAtTime(0.0001, start + dur);
  osc.connect(gain);
  gain.connect(ac.destination);
  osc.start(start);
  osc.stop(start + dur + 0.02);
}

/** Incoming alert: two bursts, pause, repeat. */
export async function playRingtone(): Promise<void> {
  stopRingtone();
  await unlockRingtone();
  const ac = audio();
  const ring = (): void => {
    const t0 = ac.currentTime;
    for (const freq of [440, 480]) {
      tone(ac, freq, t0, 0.4);
      tone(ac, freq, t0 + 0.55, 0.4);
    }
  };
  ring();
  timer = window.setInterval(ring, 4000);
}

/** Outbound ringback (caller hears this while the far end rings). */
export async function playRingback(): Promise<void> {
  stopRingtone();
  await unlockRingtone();
  const ac = audio();
  const ring = (): void => {
    const t0 = ac.currentTime;
    for (const freq of [440, 480]) {
      tone(ac, freq, t0, 2.0, 0.06);
    }
  };
  ring();
  timer = window.setInterval(ring, 6000);
}

export async function testRingtone(): Promise<void> {
  await playRingtone();
  window.setTimeout(() => stopRingtone(), 2200);
}
