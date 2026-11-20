import { Invitation, Inviter, SessionState, type Session } from 'sip.js';
import { describe, expect, it, vi } from 'vitest';
import { endSipSession } from './PortalPhone';

function fakeInviter(state: SessionState, methods: { cancel: () => Promise<void>; bye: () => Promise<void> }): Session {
  const session = Object.create(Inviter.prototype) as Inviter;
  Object.defineProperty(session, 'state', { get: () => state });
  session.cancel = methods.cancel;
  session.bye = methods.bye;
  session.dispose = vi.fn();
  return session;
}

function fakeInvitation(state: SessionState, methods: { reject: () => Promise<void>; bye: () => Promise<void> }): Session {
  const session = Object.create(Invitation.prototype) as Invitation;
  Object.defineProperty(session, 'state', { get: () => state });
  session.reject = methods.reject;
  session.bye = methods.bye;
  session.dispose = vi.fn();
  return session;
}

describe('endSipSession', () => {
  it('sends CANCEL for an outbound call that has not been answered', async () => {
    const cancel = vi.fn(async () => undefined);
    const bye = vi.fn(async () => undefined);
    await endSipSession(fakeInviter(SessionState.Establishing, { cancel, bye }));
    expect(cancel).toHaveBeenCalledTimes(1);
    expect(bye).not.toHaveBeenCalled();
  });

  it('sends BYE after the outbound call is established', async () => {
    const cancel = vi.fn(async () => undefined);
    const bye = vi.fn(async () => undefined);
    await endSipSession(fakeInviter(SessionState.Established, { cancel, bye }));
    expect(bye).toHaveBeenCalledTimes(1);
    expect(cancel).not.toHaveBeenCalled();
  });

  it('rejects an inbound ringing call', async () => {
    const reject = vi.fn(async () => undefined);
    const bye = vi.fn(async () => undefined);
    await endSipSession(fakeInvitation(SessionState.Establishing, { reject, bye }));
    expect(reject).toHaveBeenCalledTimes(1);
    expect(bye).not.toHaveBeenCalled();
  });
});
