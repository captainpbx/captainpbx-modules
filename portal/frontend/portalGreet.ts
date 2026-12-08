export type PhoneAnnounce = { id: string; name: string; duration_ms: number };

const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/;

export function greetExtraHeaders(greetId?: string | null): string[] | undefined {
  const id = (greetId ?? '').trim().toUpperCase();
  if (!ULID.test(id)) {
    return undefined;
  }

  return ['X-Captain-Greet: ' + id];
}

export function formatAnnounceDuration(ms: number): string {
  const sec = Math.max(0, Math.round(ms / 1000));

  return '0:' + String(sec).padStart(2, '0');
}

export function inviteDialOptions(
  greetId: string | undefined,
  iceGatheringTimeout: number,
): { extraHeaders?: string[]; sessionDescriptionHandlerOptions: { iceGatheringTimeout: number } } {
  const extraHeaders = greetExtraHeaders(greetId);
  const sessionDescriptionHandlerOptions = { iceGatheringTimeout };
  if (!extraHeaders) {
    return { sessionDescriptionHandlerOptions };
  }

  return { extraHeaders, sessionDescriptionHandlerOptions };
}
