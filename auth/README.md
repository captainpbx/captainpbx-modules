# Captain Auth

Module id: `auth` · version 1.0.1

Captain Auth: sign-in for the admin UI and the user portal. It handles local passwords, sessions, CSRF tokens, multi-factor authentication with TOTP, and per-user preferences. SIP secrets are not handled here; those belong to extensions and devices.

## Good to know

- Passwords are hashed with Argon2id and rehashed on sign-in when the cost settings change.
- MFA can be required per role. Portal users can be forced to enroll on next sign-in, and admins see an MFA roster.
- Platform administrators can be created as View only; they see every screen but cannot save.
- Identity sources are pluggable through Core's `IdentityProvider` port, so LDAP or SSO can be added as separate modules.

## Where it shows up

- Platform → Captain Auth at `/captain-auth`, needs `auth.mfa.read`
- Pages: [`CaptainAuthPage.tsx`](frontend/CaptainAuthPage.tsx), [`LoginPage.tsx`](frontend/LoginPage.tsx)

## HTTP API

Base path `/api/v1/auth`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/auth`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/auth/csrf` |
| POST | `/api/v1/auth/login` |
| POST | `/api/v1/auth/logout` |
| GET | `/api/v1/auth/me` |
| POST | `/api/v1/auth/mfa/backup-codes/regenerate` |
| POST | `/api/v1/auth/mfa/enroll/confirm` |
| POST | `/api/v1/auth/mfa/enroll/start` |
| GET | `/api/v1/auth/mfa/status` |
| GET | `/api/v1/auth/mfa/tenant` |
| PUT | `/api/v1/auth/mfa/tenant` |
| GET | `/api/v1/auth/mfa/users` |
| POST | `/api/v1/auth/mfa/users/{userId}/reset` |
| POST | `/api/v1/auth/mfa/verify` |
| POST | `/api/v1/auth/password` |
| GET | `/api/v1/auth/platform-admins` |
| POST | `/api/v1/auth/platform-admins` |
| DELETE | `/api/v1/auth/platform-admins/{id}` |
| PATCH | `/api/v1/auth/platform-admins/{id}` |
| GET | `/api/v1/auth/preferences` |
| PUT | `/api/v1/auth/preferences` |
| GET | `/api/v1/auth/providers` |

## Data

Tables: `auth_account_preferences`, `auth_accounts`, `auth_login_events`, `auth_mfa_backup_codes`, `auth_mfa_tenant_settings`, `auth_mfa_totp`.

Migrations are YAML files in [`database/`](database/) (8 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Provides a sign-in identity source (`IdentityProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `auth.login`, `auth.password.change`, `auth.mfa.read`, `auth.mfa.write`
- Platform module: always installed and cannot be disabled.
- Console: `captain auth:create-platform-admin`

## Layout

```
auth/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: account, console, http, i18n, identity, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Auth
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
