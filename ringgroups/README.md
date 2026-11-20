# Ring groups

Module id: `ringgroups` · version 0.1.1

Ring several extensions at once or in turn (ring all, hunt, memory hunt), with optional recording, music on hold, Alert-Info and an announcement, then route somewhere else on no answer.

## Good to know

- Ring groups register as a destination type.
- Members are extensions; the picker searches the directory.

## Where it shows up

- Voice → Ring groups at `/ringgroups` (organization view), needs `ringgroups.read`
- Pages: [`RinggroupsPage.tsx`](frontend/RinggroupsPage.tsx)

## HTTP API

Base path `/api/v1/ringgroups`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/ringgroups`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/ringgroups` |
| POST | `/api/v1/ringgroups` |
| DELETE | `/api/v1/ringgroups/{id}` |
| GET | `/api/v1/ringgroups/{id}` |
| PATCH, PUT | `/api/v1/ringgroups/{id}` |

## Data

Tables: `ringgroup_members`, `ringgroups`.

Migrations are YAML files in [`database/`](database/) (2 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/)
- Permissions: `ringgroups.read`, `ringgroups.write`

## Layout

```
ringgroups/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Ringgroups
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
