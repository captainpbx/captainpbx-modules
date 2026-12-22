# IVR

Module id: `ivr` · version 1.1.0

Interactive voice menus with a visual call-flow builder. A flow is drawn as nodes (play, menu, collect digits, route) and published to dialplan. Every step the caller takes is recorded so the reports can show paths and key-press heat maps.

## Good to know

- The builder uses React Flow; a published flow compiles to dialplan on Apply.
- IVRs register as a destination type, so inbound routes and other flows can point at them.
- Scripts and dialplan from Captain Forge are steps too (`agi`, `dialplan`). Their answer picks the line: `is:vip`, `sw:90`, `bt:1:99`, `else`, `failed`. See [`StepRouting.php`](backend/config/StepRouting.php).
- Path events are written by the dialplan and folded into report tables by the event consumer.

## Where it shows up

- Voice → IVR at `/ivr` (organization view), needs `ivr.read`
- Insights → IVR Analytics at `/ivr-analytics` (organization view), needs `ivr.reports`
- Pages: [`IvrPage.tsx`](frontend/IvrPage.tsx), [`IvrReportsPage.tsx`](frontend/IvrReportsPage.tsx)

## HTTP API

Base path `/api/v1/ivr`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/ivr`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/ivr/steps` |
| GET | `/api/v1/ivr/flows` |
| POST | `/api/v1/ivr/flows` |
| DELETE | `/api/v1/ivr/flows/{id}` |
| GET | `/api/v1/ivr/flows/{id}` |
| PATCH, PUT | `/api/v1/ivr/flows/{id}` |
| PUT | `/api/v1/ivr/flows/{id}/graph` |
| POST | `/api/v1/ivr/flows/{id}/publish` |
| GET | `/api/v1/ivr/path-events` |
| GET | `/api/v1/ivr/reports/digits` |
| GET | `/api/v1/ivr/reports/exits` |
| GET | `/api/v1/ivr/reports/funnel` |
| GET | `/api/v1/ivr/reports/path` |
| GET | `/api/v1/ivr/reports/paths` |
| GET | `/api/v1/ivr/reports/sessions` |
| GET | `/api/v1/ivr/reports/summary` |
| GET | `/api/v1/ivr/reports/templates` |
| GET | `/api/v1/ivr/reports/timing` |

## Data

Tables: `ivr_edges`, `ivr_flows`, `ivr_nodes`, `ivr_path_events`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`sounds`](../sounds/), [`moh`](../moh/)
- Permissions: `ivr.read`, `ivr.write`, `ivr.reports`, `ivr.admin`

## Layout

```
ivr/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, events, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Ivr
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
