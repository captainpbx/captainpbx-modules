export type PortalIdentity = {
  id: string;
  username: string;
  email: string | null;
  is_platform_admin: boolean;
  permissions?: string[];
};

export function isPortalPath(path = typeof window === 'undefined' ? '' : window.location.pathname): boolean {
  const raw = path.replace(/\/+$/, '') || '/';
  return raw === '/portal' || raw.startsWith('/portal/');
}

export function isWallboardDisplay(search = typeof window === 'undefined' ? '' : window.location.search): boolean {
  return new URLSearchParams(search).get('display') === '1';
}

export function openWallboardWindow(): Window | null {
  const url = `${window.location.origin}/portal/wallboard?display=1`;
  const win = window.open(url, 'captain-wallboard', 'popup=yes,width=1440,height=900');
  win?.focus();
  return win;
}

export function portalPage(path: string): string {
  const raw = path.replace(/\/+$/, '') || '/portal';
  if (raw === '/portal' || raw === '/portal/home') {
    return '/portal';
  }
  return raw;
}

/** Desk users - not platform or tenant administrators. */
export function isPortalClass(user: PortalIdentity): boolean {
  if (user.is_platform_admin) {
    return false;
  }
  const perms = user.permissions ?? [];
  if (perms.includes('extensions.write') || perms.includes('asterisk.config.apply')) {
    return false;
  }
  return perms.includes('portal.read');
}

/** Who may sit in the portal shell. Platform admin is never a portal user. */
export function canEnterPortal(user: PortalIdentity): boolean {
  if (user.is_platform_admin) {
    return false;
  }
  return (user.permissions ?? []).includes('portal.read');
}

export type PresenceId = 'available' | 'away' | 'busy' | 'dnd' | 'offline';

export function portalPresence(opts: {
  dnd: boolean;
  inCall: boolean;
  phoneStatus: string;
  sipRegistered: boolean;
  /** Server/extension presence when known */
  declared?: PresenceId | string | null;
}): PresenceId {
  if (opts.inCall) {
    return 'busy';
  }
  // Feature DND wins over a stale declared "available" until presence.update catches up.
  if (opts.dnd) {
    return 'dnd';
  }
  const declared = opts.declared;
  if (declared === 'away' || declared === 'busy' || declared === 'dnd' || declared === 'offline' || declared === 'available') {
    return declared;
  }
  if (opts.phoneStatus === 'registered' || opts.sipRegistered) {
    return 'available';
  }
  return 'offline';
}

export function hostLooksPinned(): boolean {
  const host = window.location.hostname.toLowerCase();
  if (host === '' || host === 'localhost') {
    return false;
  }
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(host)) {
    return false;
  }
  return host.includes('.');
}
