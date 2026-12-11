# Outbound routes

Module id: `outbound` · version 1.1.0

Outbound routes: ordered dial patterns that rewrite the number and try a sequence of trunks with failover, plus the caller ID policy for each route.

## Good to know

- Trunks are picked through Core's `TrunkDirectory` port.
- Patterns are checked in order; the first match wins.
- A pattern can also be limited to callers whose extension number matches `match_cid` (dial-pattern letters, e.g. `4XXX`). Routes that share a dial pattern are tried in route order, and the first one that fits the caller is used.
- Calling Policy can restrict which routes a user may use.
- Non-emergency trunk Dial flags include `${CAPTAIN_GREET_OPT}` (`U(greet^out)`) so an answer greeting (Sounds) can play to the far party after they pick up. Emergency routes are unchanged.

## Where it shows up

- Routes → Outbound at `/outbound` (organization view), needs `outbound.read`
- Pages: [`OutboundPage.tsx`](frontend/OutboundPage.tsx)

## HTTP API

Base path `/api/v1/outbound-routes`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/outbound`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/outbound-routes` |
| POST | `/api/v1/outbound-routes` |
| POST | `/api/v1/outbound-routes/alert-preview` |
| PUT | `/api/v1/outbound-routes/order` |
| DELETE | `/api/v1/outbound-routes/{id}` |
| GET | `/api/v1/outbound-routes/{id}` |
| PATCH | `/api/v1/outbound-routes/{id}` |

## Data

Tables: `outbound_patterns`, `outbound_route_trunks`, `outbound_routes`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`trunks`](../trunks/)
- Permissions: `outbound.read`, `outbound.write`

## Layout

```
outbound/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, http, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
