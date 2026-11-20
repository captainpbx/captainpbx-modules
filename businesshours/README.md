# Business Hours

Module id: `businesshours` · version 0.1.1

Opening hours for an organization. A profile holds weekly schedules and holiday overrides and routes the call to one destination when open and another when closed. Inbound routes, IVRs and other modules pick a profile through the shared destination picker.

## Good to know

- Profiles appear in the destination picker as type `businesshours`.
- Time checks run in the dialplan, so routing keeps working without the web stack.
- Holiday overrides win over the weekly schedule.

## Where it shows up

- Voice → Business Hours at `/businesshours` (organization view), needs `businesshours.read`
- Pages: [`BusinessHoursPage.tsx`](frontend/BusinessHoursPage.tsx)

## HTTP API

Base path `/api/v1/businesshours`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/businesshours`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/businesshours/clock` |
| GET | `/api/v1/businesshours/profiles` |
| POST | `/api/v1/businesshours/profiles` |
| DELETE | `/api/v1/businesshours/profiles/{id}` |
| PATCH | `/api/v1/businesshours/profiles/{id}` |
| POST | `/api/v1/businesshours/profiles/{id}/override` |
| GET | `/api/v1/businesshours/schedules` |
| POST | `/api/v1/businesshours/schedules` |
| DELETE | `/api/v1/businesshours/schedules/{id}` |
| PATCH | `/api/v1/businesshours/schedules/{id}` |

## Data

Tables: `businesshours_profiles`, `businesshours_schedule_intervals`, `businesshours_schedules`.

Migrations are YAML files in [`database/`](database/) (2 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes feature codes (`FeatureCodeProvider`)
- Restores feature state into AstDB after an Asterisk restart (`FeatureStateRehydrate`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `businesshours.read`, `businesshours.write`

## Layout

```
businesshours/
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
sudo -u captain ./vendor/bin/phpunit --testsuite BusinessHours
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
