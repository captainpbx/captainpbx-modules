# Feature Codes

Module id: `featurecodes` · version 1.1.0

Per-tenant feature codes: star codes for voicemail, DND, forwarding, pickup, parking and so on, plus the in-call transfer keys. Admins can change the digits or turn a code off, and collisions are rejected.

## Good to know

- Every module contributes its codes through Core's `FeatureCodeProvider` port; this page lists and overrides them.
- In-call codes (attended and blind transfer) are written to `features_captain.conf`.

## Where it shows up

- Voice → Feature Codes at `/feature-codes` (organization view), needs `featurecodes.read`
- Pages: [`FeatureCodesPage.tsx`](frontend/FeatureCodesPage.tsx)

## HTTP API

Base path `/api/v1/featurecodes`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/featurecodes` |
| PATCH | `/api/v1/featurecodes/{id}` |
| POST | `/api/v1/featurecodes/{id}/reset` |

## Data

Tables: `featurecodes_overrides`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `features_captain.conf`

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Contributes feature codes (`FeatureCodeProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/)
- Permissions: `featurecodes.read`, `featurecodes.write`

## Layout

```
featurecodes/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (en)
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
