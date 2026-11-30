# Logs

Module id: `logs` · version 1.1.0

A system log viewer for platform administrators: Asterisk, web server, jobs and database logs, read through the system agent. Call details belong in Call Analytics, not here.

## Good to know

- Log access goes through `logs.tail` and `logs.download` on the system agent.
- Only platform administrators can open it; it is not shown in tenant view.

## Where it shows up

- Insights → Logs at `/logs`, needs `logs.platform`
- Pages: [`LogsPage.tsx`](frontend/LogsPage.tsx)

## HTTP API

Base path `/api/v1/logs`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/logs/activity` |
| GET | `/api/v1/logs/download` |
| GET | `/api/v1/logs/sources` |
| GET | `/api/v1/logs/tail` |
| GET | `/api/v1/logs/trace` |

## Data

Tables: `logs_activity_events`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`tenants`](../tenants/), [`core`](../core/), [`cdr`](../cdr/), [`ivr`](../ivr/)
- Permissions: `logs.read`, `logs.platform`, `logs.admin`

## Layout

```
logs/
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
sudo -u captain ./vendor/bin/phpunit --testsuite Logs
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
