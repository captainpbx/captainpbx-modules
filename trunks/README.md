# Trunks

Module id: `trunks` · version 1.1.0

SIP carrier trunks for an organization: credentials or IP authentication, registration, outbound proxy and NAT options, compiled to PJSIP endpoint, AOR, auth, identify and registration objects.

## Good to know

- Generates `pjsip_trunks_captain.conf`. Secrets are stored encrypted.
- Credential trunks that send calls always register; the REGISTER object always has `line=yes`.
- Deleting a trunk detaches it from outbound routes first; Apply then removes the live objects and reloads PJSIP.
- Other modules find trunks through Core's `TrunkDirectory` port.

## Where it shows up

- Routes → Trunks at `/trunks` (organization view), needs `trunks.read`
- Pages: [`TrunksPage.tsx`](frontend/TrunksPage.tsx)

## HTTP API

Base path `/api/v1/trunks`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/trunks`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/trunks` |
| POST | `/api/v1/trunks` |
| DELETE | `/api/v1/trunks/{id}` |
| GET | `/api/v1/trunks/{id}` |
| PATCH | `/api/v1/trunks/{id}` |
| POST | `/api/v1/trunks/{id}/secret` |
| PUT | `/api/v1/trunks/{id}/secret` |

## Data

Tables: `trunks_trunks`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `pjsip_trunks_captain.conf`

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `trunks.read`, `trunks.write`

## Layout

```
trunks/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, http, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Routes
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
