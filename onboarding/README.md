# Onboarding

Module id: `onboarding` · version 1.1.0

The first-login setup wizard for platform administrators. It retires the seed account, applies the firewall (or reminds you later), creates the first organization and optionally the first extension.

## Good to know

- The wizard is reachable at `/setup` and has no menu entry.
- If the system agent is not ready yet, the wizard still loads and lets you retry the firewall step.

## Where it shows up

- Pages: [`OnboardingPage.tsx`](frontend/OnboardingPage.tsx)

## HTTP API

Base path `/api/v1/onboarding`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| POST | `/api/v1/onboarding/complete` |
| GET | `/api/v1/onboarding/license` |
| POST | `/api/v1/onboarding/license` |
| POST | `/api/v1/onboarding/locale` |
| POST | `/api/v1/onboarding/remind-shield` |
| POST | `/api/v1/onboarding/replace-admin` |
| POST | `/api/v1/onboarding/restart` |
| POST | `/api/v1/onboarding/shield-setup` |
| POST | `/api/v1/onboarding/skip-extension` |
| GET | `/api/v1/onboarding/status` |

## Data

Tables: `onboarding_state`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`core`](../core/), [`auth`](../auth/), [`tenants`](../tenants/), [`users`](../users/), [`captainshield`](../captainshield/), [`captainsystem`](../captainsystem/), [`settings`](../settings/), [`asterisk`](../asterisk/)
- Permissions: `onboarding.read`, `onboarding.write`

## Layout

```
onboarding/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Onboarding
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
