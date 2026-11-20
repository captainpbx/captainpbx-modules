import { useEffect, useRef, useState } from 'react';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { applyPreferenceBag } from '@captaincore/theme';
import type { AuthUser } from '@modules/auth/frontend/LoginPage';
import { BootSplash } from '@captaincore/ui';
import '@modules/auth/frontend/login.css';
import './portal.css';

type Props = {
  ticket: string;
  onLoggedIn: (user: AuthUser) => void;
  onFailed: () => void;
};

async function readBody(res: Response): Promise<Record<string, unknown>> {
  try {
    return (await res.json()) as Record<string, unknown>;
  } catch {
    return {};
  }
}

/**
 * Consumes a one-time admin→portal ticket on the portal session cookie,
 * then hands the signed-in user to the shell. Never reuses the admin cookie.
 */
export function PortalHandoffPage({ ticket, onLoggedIn, onFailed }: Props) {
  const t = useT('portal');
  const [error, setError] = useState<string | null>(null);
  const started = useRef(false);

  useEffect(() => {
    if (started.current) {
      return;
    }
    started.current = true;
    void (async () => {
      try {
        const csrfRes = await axFetch('/api/v1/auth/csrf', undefined, 'portal');
        const csrfBody = await readBody(csrfRes);
        const token = typeof csrfBody.token === 'string' ? csrfBody.token : '';
        const res = await axFetch(
          '/api/v1/portal/handoff',
          {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
            body: JSON.stringify({ ticket }),
          },
          'portal',
        );
        const body = await readBody(res);
        if (!res.ok) {
          setError(
            typeof body.message === 'string' && body.message !== ''
              ? body.message
              : t('handoff.failed'),
          );
          return;
        }
        const user = body.user as AuthUser | undefined;
        if (!user?.username) {
          setError(t('handoff.failed'));
          return;
        }
        const prefs = await axFetch('/api/v1/auth/preferences', undefined, 'portal');
        if (prefs.ok) {
          applyPreferenceBag((await readBody(prefs)).preferences);
        }
        // Drop ticket from the address bar so it is not left in history.
        window.history.replaceState(null, '', '/portal');
        onLoggedIn(user);
      } catch {
        setError(t('handoff.failed'));
      }
    })();
  }, [ticket, onLoggedIn, onFailed, t]);

  if (error) {
    return (
      <div className="login-page portal-login">
        <div className="login-stage">
          <div className="login-card" role="alert">
            <h1>{t('handoff.title')}</h1>
            <p className="login-lede">{error}</p>
            <button type="button" className="login-submit" onClick={() => onFailed()}>
              {t('handoff.back_login')}
            </button>
          </div>
        </div>
      </div>
    );
  }

  return <BootSplash />;
}
