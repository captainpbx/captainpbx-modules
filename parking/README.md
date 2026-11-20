# Parking

Module id: `parking` · version 0.1.1

Call parking lots and slots. A call can be transferred to the lot, picked up by dialing or pressing the BLF key for its slot, and returns to the person who parked it (then to a destination) on timeout.

## Good to know

- Generates `res_parking_captain.conf` and the parking dialplan.
- `captain:parking:ensure-default` creates the default lot for an organization.

## Where it shows up

- Voice → Parking at `/parking` (organization view), needs `parking.read`
- Pages: [`ParkingPage.tsx`](frontend/ParkingPage.tsx)

## HTTP API

Base path `/api/v1/parking`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/parking` |
| POST | `/api/v1/parking` |
| GET | `/api/v1/parking/occupied` |
| DELETE | `/api/v1/parking/{id}` |
| GET | `/api/v1/parking/{id}` |
| PATCH, PUT | `/api/v1/parking/{id}` |
| GET | `/api/v1/portal/parked-calls` |

## Data

Tables: `parking_lot_spaces`, `parking_lots`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `res_parking_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes feature codes (`FeatureCodeProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`moh`](../moh/)
- Permissions: `parking.read`, `parking.write`
- Console: `captain parking:ensure-default`

## Layout

```
parking/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, console, datapack, destination, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (en)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Parking
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
