import type { PhoneApi } from './PortalPhone';

export async function pickupParkedCall(
  phone: Pick<PhoneApi, 'status' | 'call' | 'hangup' | 'dial'>,
  slot: string,
): Promise<'offline' | 'ok'> {
  if (phone.status !== 'registered' && phone.status !== 'reconnecting') {
    return 'offline';
  }
  if (phone.call) {
    await phone.hangup();
    await new Promise((resolve) => window.setTimeout(resolve, 250));
  }
  await phone.dial(slot);
  return 'ok';
}
