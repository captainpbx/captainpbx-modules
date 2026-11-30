# EndpointWatch

Module id: `endpointwatch` · version 1.1.0

Registration monitoring for an organization's phones and trunks: who is registered, round-trip time, flapping, and location by ASN, with configurable alerts.

## Good to know

- A collector job runs every minute (`captain:endpointwatch:collect` does one pass by hand).
- Snapshots and alerts only include the current tenant's devices, extensions and trunks.
- Location uses the DB-IP Lite database; country blocking belongs to Captain Shield, not here.

## Where it shows up

- Home → EndpointWatch at `/endpointwatch` (organization view), needs `endpointwatch.read`
- Pages: [`EndpointWatchPage.tsx`](frontend/EndpointWatchPage.tsx)

## HTTP API

Base path `/api/v1/endpointwatch`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/endpointwatch/alert-settings` |
| PUT | `/api/v1/endpointwatch/alert-settings` |
| GET | `/api/v1/endpointwatch/alerts` |
| POST | `/api/v1/endpointwatch/alerts/resolve-all` |
| POST | `/api/v1/endpointwatch/alerts/{id}/resolve` |
| GET | `/api/v1/endpointwatch/endpoints/{id}/events` |
| GET | `/api/v1/endpointwatch/endpoints/{id}/reg-history` |
| GET | `/api/v1/endpointwatch/monitor/history` |
| GET | `/api/v1/endpointwatch/monitor/snapshot` |
| GET | `/api/v1/endpointwatch/monitor/summary` |
| POST | `/api/v1/endpointwatch/refresh` |
| GET | `/api/v1/endpointwatch/trunks/live` |
| GET | `/api/v1/endpointwatch/trunks/{id}/history` |
| GET | `/api/v1/endpointwatch/trunks/{id}/pattern` |
| GET | `/api/v1/endpointwatch/trunks/{id}/peak` |

## Data

Tables: `endpointwatch_alert_settings`, `endpointwatch_alert_state`, `endpointwatch_alerts_active`, `endpointwatch_endpoint_events`, `endpointwatch_endpoint_samples`, `endpointwatch_reg_history`, `endpointwatch_trunk_hourly`, `endpointwatch_trunk_reg_history`, `endpointwatch_trunk_samples`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)
- Adds Captain Watch widgets (`WidgetProvider`)

## Requirements

- Depends on: [`core`](../core/), [`devices`](../devices/), [`extensions`](../extensions/), [`trunks`](../trunks/)
- Permissions: `endpointwatch.read`, `endpointwatch.write`, `endpointwatch.admin`
- Console: `captain endpointwatch:collect`

## Layout

```
endpointwatch/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: console, http, jobs, service, widget
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite EndpointWatch
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
