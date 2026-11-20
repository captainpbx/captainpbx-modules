import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { AppFooter } from '@captaincore/Footer';
import {
  IconEye,
  IconEyeOff,
  IconLock,
  IconUser,
} from '@captaincore/icons';
import { applyPreferenceBag, brandTitle, readBrandTagline } from '@captaincore/theme';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import './login.css';

export type AuthUser = {
  id: string;
  username: string;
  email: string | null;
  is_platform_admin: boolean;
  platform_readonly?: boolean;
  permissions?: string[];
};

type Props = {
  onLoggedIn: (user: AuthUser) => void;
};

const REMEMBER_KEY = 'captain-remember-login';
const SETUP_LOGIN_KEY = 'captain-setup-login';

async function readBody(res: Response): Promise<{ json: Record<string, unknown>; raw: string }> {
  const raw = await res.text();
  try {
    return { json: JSON.parse(raw) as Record<string, unknown>, raw };
  } catch {
    return { json: {}, raw };
  }
}

function truncate(text: string, max = 2400): string {
  const trimmed = text.trim();
  if (trimmed.length <= max) return trimmed;
  return `${trimmed.slice(0, max)}…`;
}

function stripHtml(raw: string): string {
  return raw
    .replace(/<script[\s\S]*?<\/script>/gi, ' ')
    .replace(/<style[\s\S]*?<\/style>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function loginFailureDisplay(
  status: number,
  body: Record<string, unknown>,
  raw: string,
  t: (key: string) => string,
): { summary: string; detail: string | null } {
  if (status === 429) {
    return { summary: t('error.tooMany'), detail: null };
  }
  if (body.error === 'csrf') {
    return { summary: t('error.csrf'), detail: null };
  }

  const message = typeof body.message === 'string' ? body.message.trim() : '';
  const exception = typeof body.exception === 'string' ? body.exception : '';
  const file = typeof body.file === 'string' ? body.file : '';
  const line = typeof body.line === 'number' ? body.line : null;
  const trace = Array.isArray(body.trace)
    ? body.trace.filter((row): row is string => typeof row === 'string').slice(0, 25)
    : [];

  if (status >= 500) {
    const summary = message !== '' ? message : t('error.failed');
    const parts: string[] = [];
    if (exception) {
      parts.push(line !== null && file ? `${exception} at ${file}:${line}` : exception);
    } else if (file) {
      parts.push(line !== null ? `${file}:${line}` : file);
    }
    if (trace.length) {
      parts.push(trace.join('\n'));
    }
    if (parts.length === 0 && raw) {
      const plain = stripHtml(raw);
      if (plain && plain !== summary) {
        parts.push(truncate(plain));
      }
    }
    return { summary, detail: parts.length ? truncate(parts.join('\n\n')) : null };
  }

  if (message !== '') {
    return { summary: message, detail: null };
  }

  return { summary: t('error.invalid'), detail: null };
}

export function LoginPage({ onLoggedIn }: Props) {
  const t = useT('auth');
  const [login, setLogin] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [errorDetail, setErrorDetail] = useState<string | null>(null);
  const [hint, setHint] = useState<string | null>(null);
  const [setupComplete, setSetupComplete] = useState(false);
  const [busy, setBusy] = useState(false);
  const title = brandTitle();
  const tagline = readBrandTagline();

  useEffect(() => {
    void axFetch('/api/v1/auth/csrf', undefined, 'admin');
    try {
      const setupUser = window.sessionStorage.getItem(SETUP_LOGIN_KEY);
      if (setupUser) {
        window.sessionStorage.removeItem(SETUP_LOGIN_KEY);
        window.localStorage.removeItem(REMEMBER_KEY);
        setLogin(setupUser);
        setRemember(false);
        setSetupComplete(true);
        return;
      }
      const saved = window.localStorage.getItem(REMEMBER_KEY);
      if (saved) {
        setLogin(saved);
        setRemember(true);
      }
    } catch {
      /* private mode */
    }
  }, []);

  async function onSubmit(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    setErrorDetail(null);
    setHint(null);
    try {
      const csrfRes = await axFetch('/api/v1/auth/csrf', undefined, 'admin');
      const csrfParsed = await readBody(csrfRes);
      if (!csrfRes.ok) {
        const fail = loginFailureDisplay(csrfRes.status, csrfParsed.json, csrfParsed.raw, t);
        setError(fail.summary);
        setErrorDetail(fail.detail);
        return;
      }
      const token = typeof csrfParsed.json.token === 'string' ? csrfParsed.json.token : '';
      const res = await axFetch(
        '/api/v1/auth/login',
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': token,
          },
          body: JSON.stringify({ login, password }),
        },
        'admin',
      );
      const parsed = await readBody(res);
      if (!res.ok) {
        const fail = loginFailureDisplay(res.status, parsed.json, parsed.raw, t);
        setError(fail.summary);
        setErrorDetail(fail.detail);
        return;
      }
      const user = parsed.json.user as AuthUser | undefined;
      if (!user?.username) {
        setError(t('error.invalid'));
        return;
      }
      try {
        if (remember) {
          window.localStorage.setItem(REMEMBER_KEY, login);
        } else {
          window.localStorage.removeItem(REMEMBER_KEY);
        }
      } catch {
        /* private mode */
      }
      applyPreferenceBag(parsed.json.preferences);
      onLoggedIn(user);
    } catch (err) {
      setError(t('error.failed'));
      setErrorDetail(err instanceof Error ? err.message : String(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="login-page">
      <div className="login-bg" aria-hidden="true">
        <img src="/brand/login-bg.png" alt="" />
      </div>
      <div className="login-stage">
        <main className="login-card">
          <div className="login-brand" aria-label={title}>
            <img className="login-logo" src="/brand/logo-lockup.png" alt="CaptainPBX" />
          </div>
          <h1>{t('welcome', { title })}</h1>
          <p className="login-tagline">{tagline}</p>
          {setupComplete ? <p className="login-setup-complete">{t('setup_complete')}</p> : null}
          <form className="login-form" onSubmit={onSubmit}>
            <div className="login-field">
              <label htmlFor="captain-login">{t('username')}</label>
              <span className="login-field-box">
                <IconUser className="login-field-icon" />
                <input
                  id="captain-login"
                  name="login"
                  autoComplete="username"
                  placeholder={t('placeholder.username')}
                  value={login}
                  onChange={(e) => setLogin(e.target.value)}
                  required
                />
              </span>
              <p className="login-hint">{t('login.hint')}</p>
            </div>
            <div className="login-field">
              <label htmlFor="captain-password">{t('password')}</label>
              <span className="login-field-box">
                <IconLock className="login-field-icon" />
                <input
                  id="captain-password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="current-password"
                  placeholder={t('password')}
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  required
                />
                <button
                  type="button"
                  className="login-eye"
                  aria-label={showPassword ? t('hidePassword') : t('showPassword')}
                  onClick={() => setShowPassword((v) => !v)}
                >
                  {showPassword ? <IconEyeOff /> : <IconEye />}
                </button>
              </span>
            </div>
            <div className="login-row">
              <label className="login-remember">
                <input type="checkbox" checked={remember} onChange={(e) => setRemember(e.target.checked)} />
                {t('remember')}
              </label>
              <button
                type="button"
                className="login-forgot"
                onClick={() => setHint(t('forgotHint'))}
              >
                {t('forgot')}
              </button>
            </div>
            {error ? (
              <div className="login-error" role="alert">
                <p className="login-error-summary">{error}</p>
                {errorDetail ? <pre className="login-error-detail">{errorDetail}</pre> : null}
              </div>
            ) : null}
            {hint ? <p className="login-hint">{hint}</p> : null}
            <button type="submit" className="btn btn-primary login-submit" disabled={busy}>
              {busy ? t('signingIn') : t('login')}
            </button>
          </form>
        </main>
      </div>
      <AppFooter />
    </div>
  );
}
