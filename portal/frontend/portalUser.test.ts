import { describe, expect, it } from 'vitest';
import { canEnterPortal, isPortalClass, isPortalPath, portalPage, portalPresence } from './portalUser';

describe('portalUser', () => {
  it('treats /portal and nested paths as portal', () => {
    expect(isPortalPath('/portal')).toBe(true);
    expect(isPortalPath('/portal/phone')).toBe(true);
    expect(isPortalPath('/systemwatch')).toBe(false);
  });

  it('normalizes home aliases', () => {
    expect(portalPage('/portal/')).toBe('/portal');
    expect(portalPage('/portal/home')).toBe('/portal');
    expect(portalPage('/portal/calls')).toBe('/portal/calls');
  });

  it('classifies desk users, not admins', () => {
    expect(
      isPortalClass({
        id: '1',
        username: '1001',
        email: null,
        is_platform_admin: false,
        permissions: ['portal.read', 'cdr.read'],
      }),
    ).toBe(true);
    expect(
      isPortalClass({
        id: '1',
        username: 'admin',
        email: null,
        is_platform_admin: true,
        permissions: ['portal.read'],
      }),
    ).toBe(false);
    expect(
      isPortalClass({
        id: '1',
        username: 'boss',
        email: null,
        is_platform_admin: false,
        permissions: ['portal.read', 'extensions.write'],
      }),
    ).toBe(false);
  });

  it('never lets a platform admin into the portal shell', () => {
    expect(
      canEnterPortal({
        id: '1',
        username: 'admin',
        email: null,
        is_platform_admin: true,
        permissions: ['portal.read'],
      }),
    ).toBe(false);
    expect(
      canEnterPortal({
        id: '1',
        username: 'alice',
        email: null,
        is_platform_admin: false,
        permissions: ['portal.read'],
      }),
    ).toBe(true);
  });

  it('derives presence from line and phone state', () => {
    expect(portalPresence({ dnd: false, inCall: true, phoneStatus: 'registered', sipRegistered: true })).toBe('busy');
    expect(portalPresence({ dnd: true, inCall: false, phoneStatus: 'registered', sipRegistered: true })).toBe('dnd');
    expect(portalPresence({ dnd: false, inCall: false, phoneStatus: 'registered', sipRegistered: false })).toBe('available');
    expect(portalPresence({ dnd: false, inCall: false, phoneStatus: 'offline', sipRegistered: false })).toBe('offline');
    expect(
      portalPresence({
        dnd: false,
        inCall: false,
        phoneStatus: 'offline',
        sipRegistered: false,
        declared: 'away',
      }),
    ).toBe('away');
    expect(
      portalPresence({
        dnd: true,
        inCall: false,
        phoneStatus: 'registered',
        sipRegistered: true,
        declared: 'available',
      }),
    ).toBe('dnd');
  });
});
