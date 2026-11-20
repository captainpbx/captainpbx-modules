const ANSWERED = new Set(['ANSWERED', 'ANSWER']);
const MISSED = new Set(['NO ANSWER', 'BUSY', 'CANCEL', 'FAILED', 'CONGESTION']);

export type RecordingPlayRow = {
  playable?: boolean;
  status?: string;
  bytes?: number;
  billsec?: number;
  disposition?: string;
};

export function recordingPlayable(row: RecordingPlayRow): boolean {
  if (typeof row.playable === 'boolean') {
    return row.playable;
  }
  if ((row.status ?? 'ready') !== 'ready') {
    return false;
  }
  if ((row.bytes ?? 0) <= 0) {
    return false;
  }
  if ((row.billsec ?? 0) > 0) {
    return true;
  }
  const disp = (row.disposition ?? '').toUpperCase();

  return ANSWERED.has(disp);
}

export function recordingPlayLabelKey(row: RecordingPlayRow): string {
  const status = row.status ?? '';
  if (status && status !== 'ready') {
    return `status.${status}`;
  }
  if ((row.bytes ?? 0) <= 0) {
    return 'status.empty';
  }
  const disp = (row.disposition ?? '').toUpperCase();
  if (MISSED.has(disp) || (row.billsec ?? 0) <= 0) {
    return 'status.unanswered';
  }

  return 'status.empty';
}
