# Extensions

Module id: `extensions` · version 1.1.0

Extensions are the telephony identity of a person or seat. Creating one also creates the linked user and its first SIP device. This module owns the number, caller ID, voicemail switch, call forwarding, follow-me, recording policy and the extension's feature codes.

## Good to know

- `POST /api/v1/extensions/bulk` creates many extensions from a template (`{number}`, `{reverse}`, `{last4}`, `{rand4}`).
- Changes mark Apply pending; the header button runs Sync & Apply.
- Web portal handoff opens the user portal for that extension in a new window (permission `extensions.portal_open`).
- Feature state such as DND and call forwarding is restored into AstDB after an Asterisk restart.

## Where it shows up

- Voice → Extensions at `/extensions` (organization view), needs `extensions.read`
- Pages: [`ExtensionsPage.tsx`](frontend/ExtensionsPage.tsx)

## HTTP API

Base path `/api/v1/extensions`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/extensions`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/extensions` |
| POST | `/api/v1/extensions` |
| POST | `/api/v1/extensions/bulk` |
| POST | `/api/v1/extensions/bulk-delete` |
| GET | `/api/v1/extensions/registrations` |
| DELETE | `/api/v1/extensions/{id}` |
| GET | `/api/v1/extensions/{id}` |
| PATCH | `/api/v1/extensions/{id}` |
| POST | `/api/v1/extensions/{id}/portal-open` |
| GET | `/api/v1/extensions/{id}/sip-secret` |
| POST | `/api/v1/extensions/{id}/sip-secret` |
| PUT | `/api/v1/extensions/{id}/sip-secret` |
| GET | `/api/v1/extensions/{id}/web-password` |

## Data

Tables: `extensions_extensions`.

Migrations are YAML files in [`database/`](database/) (7 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Implements Core `ImportTarget` kind `extension` (`create_user`/`create_device` false, `touchApply=false`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes feature codes (`FeatureCodeProvider`)
- Restores feature state into AstDB after an Asterisk restart (`FeatureStateRehydrate`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `extensions.read`, `extensions.write`, `extensions.self.write`, `extensions.portal_open`

## Layout

```
extensions/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, events, http, importing, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Extensions
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
