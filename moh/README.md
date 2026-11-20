# Music on Hold

Module id: `moh` · version 0.1.1

Music on hold classes for an organization. Each class holds WAV files that are converted to Asterisk formats on upload and compiled into `musiconhold_captain.conf`.

## Good to know

- Uploads are converted by the system agent's `media.convert` verb.
- Other modules pick a class through Core's `MohClassLookup` port.

## Where it shows up

- Audio → Music on Hold at `/moh` (organization view), needs `moh.read`
- Pages: [`MohPage.tsx`](frontend/MohPage.tsx)

## HTTP API

Base path `/api/v1/moh`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/moh`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/moh/classes` |
| POST | `/api/v1/moh/classes` |
| DELETE | `/api/v1/moh/classes/{id}` |
| PATCH, POST | `/api/v1/moh/classes/{id}` |
| POST | `/api/v1/moh/classes/{id}/files` |
| DELETE | `/api/v1/moh/classes/{id}/files/{fileId}` |

## Data

Tables: `moh_classes`, `moh_files`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `musiconhold_captain.conf`

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Writes Asterisk configuration (`ConfigProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `moh.read`, `moh.write`

## Layout

```
moh/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: config, datapack, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Moh
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
