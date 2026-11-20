/** Portal mailbox list / nav badge should refresh after hear / unhear / delete. */
export const VOICEMAIL_CHANGED = 'captain:voicemail:changed';

export type VoicemailChangedDetail = {
  /** New / inbox count - same number as the New folder badge. */
  unread?: number;
};

export function notifyVoicemailChanged(detail: VoicemailChangedDetail = {}): void {
  window.dispatchEvent(new CustomEvent(VOICEMAIL_CHANGED, { detail }));
}
