# Call Analytics

Module id: `cdr` · version 1.0.1

Call Analytics: tenant-aware call records and reports. The event ingest service writes CDR and CEL data, and this module provides the call list, filters, MOS quality figures and the report catalog with CSV, JSON and PDF export.

## Good to know

- Records are always filtered by the current tenant on the server.
- Call quality uses RTCP statistics captured at hangup.
- Reports run against indexed summary data, so large date ranges stay fast.

## Where it shows up

- Insights → Call Analytics at `/call-analytics` (organization view), needs `cdr.read`
- Pages: [`CdrPage.tsx`](frontend/CdrPage.tsx), [`CdrReportsPage.tsx`](frontend/CdrReportsPage.tsx)

## HTTP API

Base path `/api/v1/cdr`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/cdr`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/cdr` |
| GET | `/api/v1/cdr/calls` |
| GET | `/api/v1/cdr/calls/{id}` |
| GET | `/api/v1/cdr/calls/{id}/flow` |
| GET | `/api/v1/cdr/calls/{id}/recording` |
| GET | `/api/v1/cdr/charts` |
| GET | `/api/v1/cdr/events` |
| GET | `/api/v1/cdr/export` |
| GET | `/api/v1/cdr/filters/dids` |
| GET | `/api/v1/cdr/reports` |
| GET | `/api/v1/cdr/summary` |

## Data

Tables: `cdr_events`, `cdr_link_aliases`, `cdr_records`, `cdr_report_daily`.

Migrations are YAML files in [`database/`](database/) (5 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `cdr.read`, `cdr.export`, `cdr.reports.read`

## Layout

```
cdr/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, events, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CDR
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
