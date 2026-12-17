import { I18nProvider } from '@captaincore/i18n';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { PortalLoginPage } from './PortalLoginPage';

describe('Portal login', () => {
  it('renders the branded portal sign-in card', () => {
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
        <PortalLoginPage onLoggedIn={() => undefined} />
      </I18nProvider>,
    );
    expect(screen.getByRole('heading', { level: 1, name: 'Sign in to your phone' })).toBeInTheDocument();
    expect(screen.getByLabelText(/extension or email/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/^organization$/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/^password$/i)).toBeInTheDocument();
    expect(document.querySelectorAll('.login-field-box').length).toBe(3);
    expect(screen.getByRole('button', { name: 'Sign in' })).toBeInTheDocument();
    expect(document.querySelector('.brand-lockup-img')).toBeInTheDocument();
    expect(document.querySelector('.login-bg img')).toBeNull();
    expect(document.querySelector('.login-bg')).not.toBeNull();
    expect(document.querySelector('.login-floats')).toBeNull();
    vi.unstubAllGlobals();
  });
});
