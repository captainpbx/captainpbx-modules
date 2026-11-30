# Paging

Module id: `paging` · version 1.1.0

Page groups and intercom. Staff can speak to many auto-answer phones or speakers at once, or announce a parked call.

## Good to know

- Transferred live callers are rejected by default so outside callers cannot reach the speakers.
- Page groups are available as a destination.

## Where it shows up

- Voice → Paging at `/paging` (organization view), needs `paging.read`
- Pages: [`PagingPage.tsx`](frontend/PagingPage.tsx)

## HTTP API

Base path `/api/v1/paging`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/paging` |
| POST | `/api/v1/paging` |
| DELETE | `/api/v1/paging/{id}` |
| GET | `/api/v1/paging/{id}` |
| PATCH, PUT | `/api/v1/paging/{id}` |

## Data

Tables: `page_group_members`, `page_groups`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes feature codes (`FeatureCodeProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/)
- Permissions: `paging.read`, `paging.write`

## Layout

```
paging/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (en)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Paging
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
