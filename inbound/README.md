# Inbound routes

Module id: `inbound` · version 1.1.0

Inbound routes match a DID and optionally a caller ID and send the call to a destination: an extension, IVR, queue, ring group, business-hours profile and so on.

## Good to know

- Destinations come from Core's destination registry, so new destination types appear without changes here.
- Also writes the anonymous PJSIP endpoint used for unidentified inbound SIP when an organization allows it.
- Routes are compiled to dialplan on Apply.

## Where it shows up

- Routes → Inbound at `/inbound` (organization view), needs `inbound.read`
- Pages: [`InboundPage.tsx`](frontend/InboundPage.tsx)

## HTTP API

Base path `/api/v1/inbound-routes`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/inbound`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/inbound-routes` |
| POST | `/api/v1/inbound-routes` |
| DELETE | `/api/v1/inbound-routes/{id}` |
| GET | `/api/v1/inbound-routes/{id}` |
| PATCH | `/api/v1/inbound-routes/{id}` |

## Data

Tables: `inbound_routes`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `pjsip_anonymous_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`trunks`](../trunks/), [`extensions`](../extensions/)
- Permissions: `inbound.read`, `inbound.write`

## Layout

```
inbound/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Inbound
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
