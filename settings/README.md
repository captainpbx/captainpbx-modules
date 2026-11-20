# Settings

Module id: `settings` · version 1.0.1

Platform branding and database retention, plus the maintenance page. Timezone and language are host settings and live in Captain Bridge.

## Good to know

- Retention settings drive the purge job (`captain:db:purge`).

## Where it shows up

- Platform → Settings at `/settings`, needs `settings.read`
- System → Maintenance at `/settings/maintenance`, needs `settings.write`
- Pages: [`MaintenancePage.tsx`](frontend/MaintenancePage.tsx), [`SettingsPage.tsx`](frontend/SettingsPage.tsx)

## HTTP API

Base path `/api/v1/settings`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/settings`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/settings` |
| PUT | `/api/v1/settings` |
| POST | `/api/v1/settings/maintenance/reclaim` |
| GET | `/api/v1/telemetry/snapshot` |

## Data

Tables: `settings_platform`, `settings_retention`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`core`](../core/), [`tenants`](../tenants/)
- Permissions: `settings.read`, `settings.write`, `settings.branding.write`

## Layout

```
settings/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Settings
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
