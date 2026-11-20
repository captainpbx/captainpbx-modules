import { type FormEvent, useEffect, useState } from 'react';
import { AppFooter } from '@captaincore/Footer';
import { IconEye, IconEyeOff, IconLock, IconTenants, IconUser } from '@captaincore/icons';
import { applyPreferenceBag, readBrandName, readBrandProduct } from '@captaincore/theme';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import type { AuthUser } from '@modules/auth/frontend/LoginPage';
import { hostLooksPinned } from './portalUser';
import '@modules/auth/frontend/login.css';
import './portal.css';

type Props = {
  onLoggedIn: (user: AuthUser) => void;
};

async function readBody(res: Response): Promise<Record<string, unknown>> {
  try {
    return (await res.json()) as Record<string, unknown>;
  } catch {
    return {};
  }
}

export function PortalLoginPage({ onLoggedIn }: Props) {
  const t = useT('portal');
  const pinned = hostLooksPinned();
  const [login, setLogin] = useState('');
  const [tenant, setTenant] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const name = readBrandName();
  const product = readBrandProduct();
  const title = product !== '' ? `${name} ${product}` : name;
  const digitsOnly = /^[0-9]{2,8}$/.test(login.trim());

  useEffect(() => {
    void axFetch('/api/v1/auth/csrf', undefined, 'portal');
  }, []);

  async function onSubmit(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const csrfRes = await axFetch('/api/v1/auth/csrf', undefined, 'portal');
      const csrfBody = await readBody(csrfRes);
      const token = typeof csrfBody.token === 'string' ? csrfBody.token : '';
      const payload: Record<string, string> = { password };
      const loginValue = login.trim();
      const tenantValue = tenant.trim();
      if (tenantValue !== '') {
        payload.tenant = tenantValue;
        if (loginValue.includes('@')) {
          payload.login = loginValue;
        } else {
          payload.extension = loginValue;
        }
      } else {
        payload.login = loginValue;
      }
      const res = await axFetch(
        '/api/v1/portal/login',
        {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
          body: JSON.stringify(payload),
        },
        'portal',
      );
      const body = await readBody(res);
      if (!res.ok) {
        setError(typeof body.message === 'string' && body.message !== '' ? body.message : t('login.error'));
        return;
      }
      const user = body.user as AuthUser | undefined;
      if (!user?.username) {
        setError(t('login.error'));
        return;
      }
      const prefs = await axFetch('/api/v1/auth/preferences', undefined, 'portal');
      if (prefs.ok) {
        const prefBody = await readBody(prefs);
        applyPreferenceBag(prefBody.preferences);
      }
      onLoggedIn(user);
    } catch {
      setError(t('login.failed'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="login-page portal-login">
      <div className="login-bg" aria-hidden="true">
        <img src="/brand/login-bg.png" alt="" />
      </div>
      <div className="login-stage">
        <main className="login-card">
          <div className="login-brand" aria-label={title}>
            <img className="login-logo" src="/brand/logo-lockup.png" alt="CaptainPBX" />
          </div>
          <h1>{t('login.title')}</h1>
          <p className="login-tagline">{t('login.lede')}</p>
          <form className="login-form" onSubmit={onSubmit}>
            <div className="login-field">
              <label htmlFor="portal-login">{t('login.extension')}</label>
              <span className="login-field-box">
                <IconUser className="login-field-icon" />
                <input
                  id="portal-login"
                  name="login"
                  autoComplete="username"
                  placeholder={t('login.hint_at')}
                  value={login}
                  onChange={(e) => setLogin(e.target.value)}
                  required
                />
              </span>
            </div>
            <div className="login-field">
              <label htmlFor="portal-tenant">{t('login.tenant')}</label>
              <span className="login-field-box">
                <IconTenants className="login-field-icon" />
                <input
                  id="portal-tenant"
                  name="tenant"
                  autoComplete="organization"
                  placeholder={t('login.tenant_ph')}
                  value={tenant}
                  onChange={(e) => setTenant(e.target.value)}
                  required={digitsOnly && !pinned}
                />
              </span>
            </div>
            <div className="login-field">
              <label htmlFor="portal-password">{t('login.password')}</label>
              <span className="login-field-box">
                <IconLock className="login-field-icon" />
                <input
                  id="portal-password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="current-password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  required
                />
                <button
                  type="button"
                  className="login-eye"
                  aria-label={showPassword ? t('login.hide_password') : t('login.show_password')}
                  onClick={() => setShowPassword((v) => !v)}
                >
                  {showPassword ? <IconEyeOff /> : <IconEye />}
                </button>
              </span>
            </div>
            {error ? (
              <div className="login-error" role="alert">
                <p className="login-error-summary">{error}</p>
              </div>
            ) : null}
            <p className="login-hint">{pinned ? t('login.hint_host') : t('login.hint_at')}</p>
            <button type="submit" className="btn btn-primary login-submit" disabled={busy}>
              {busy ? t('login.signing') : t('login.submit')}
            </button>
          </form>
        </main>
      </div>
      <AppFooter />
    </div>
  );
}
