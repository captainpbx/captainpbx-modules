import { LoginPage } from './LoginPage';
import { I18nProvider } from '@captaincore/i18n';
import { render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

describe('Auth login page', () => {
  it('renders the branded login card using the product name', () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        return new Response(JSON.stringify({ token: 't' }), { status: 200 });
      }),
    );
    render(
      <I18nProvider>
        <LoginPage onLoggedIn={() => undefined} />
      </I18nProvider>,
    );
    expect(screen.getByRole('heading', { level: 1, name: 'Welcome to CaptainPBX' })).toBeInTheDocument();
    expect(screen.getByLabelText(/^username$/i)).toBeInTheDocument();
    expect(screen.getByPlaceholderText(/alice@acme/i)).toBeInTheDocument();
    expect(screen.getByText(/username@slug/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/^password$/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Login' })).toBeInTheDocument();
    expect(screen.queryByLabelText('Color theme')).not.toBeInTheDocument();
    expect(screen.getAllByLabelText('CaptainPBX').length).toBeGreaterThan(0);
    expect(document.querySelector('.brand-lockup-img')).toBeInTheDocument();
    expect(document.querySelector('.login-bg img')).toBeNull();
    expect(document.querySelector('.login-bg')).not.toBeNull();
    expect(document.querySelector('.login-floats')).toBeNull();
    vi.unstubAllGlobals();
  });

  it('prefills the new administrator after setup and ignores a remembered seed login', async () => {
    window.sessionStorage.setItem('captain-setup-login', 'opsadmin');
    window.localStorage.setItem('captain-remember-login', 'captain');
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        return new Response(JSON.stringify({ token: 't' }), { status: 200 });
      }),
    );
    render(
      <I18nProvider>
        <LoginPage onLoggedIn={() => undefined} />
      </I18nProvider>,
    );
    await waitFor(() => {
      expect(screen.getByLabelText(/^username$/i)).toHaveValue('opsadmin');
    });
    expect(screen.getByText(/sign in with your new administrator/i)).toBeInTheDocument();
    expect(window.sessionStorage.getItem('captain-setup-login')).toBeNull();
    expect(window.localStorage.getItem('captain-remember-login')).toBeNull();
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.localStorage.clear();
  });
});
