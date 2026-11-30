# Captain Watch

Module id: `systemwatch` · version 1.1.0

Captain Watch is the home page after sign-in: a board of widgets for system health, processes, disk, the Asterisk connection, alerts and a shared notepad. Each user arranges their own layout.

## Good to know

- Modules add widgets through Core's `WidgetProvider` port.
- A collector job samples metrics; `captain:systemwatch:collect` runs one pass by hand.
- Platform view: system health across the top, then alerts and processes, disk and the Asterisk connection, and the platform notepad.
- Organization view: endpoints, that organization's own alerts (never platform alerts or another organization's), and an organization notepad.
- Reset layout returns to the default arrangement. A new default layout version resets saved layouts once.
- View-only admins can still refresh, rearrange and open alerts; changes stay locked.

## Where it shows up

- Home → Captain Watch at `/systemwatch`, needs `systemwatch.read`
- Pages: [`SystemWatchPage.tsx`](frontend/SystemWatchPage.tsx)

## HTTP API

Base path `/api/v1/systemwatch`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/systemwatch`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/systemwatch` |
| GET | `/api/v1/systemwatch/notes` |
| POST | `/api/v1/systemwatch/notes` |
| DELETE | `/api/v1/systemwatch/notes/{id}` |
| PATCH | `/api/v1/systemwatch/notes/{id}` |
| POST | `/api/v1/systemwatch/refresh` |
| GET | `/api/v1/systemwatch/widgets` |
| GET | `/api/v1/systemwatch/widgets/{id}` |

## Data

Tables: `pulse_notes`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)
- Adds Captain Watch widgets (`WidgetProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `systemwatch.read`
- Platform module: always installed and cannot be disabled.
- Console: `captain systemwatch:collect`

## Layout

```
systemwatch/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: console, http, jobs, service, widget
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite SystemWatch
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
