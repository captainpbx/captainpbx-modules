# Captain Vault

Module id: `vault` · version 0.1.1

Captain Vault: backup and restore. Backups are encrypted, can be scheduled, and can be copied to off-box destinations. A restore brings the appliance back from any stored backup.

## Good to know

- Each module contributes its own data through Core's `DataPackContributor` port.
- Backup and restore run as background jobs with progress shown on the page.
- `captain:vault` offers the same operations on the console.

## Where it shows up

- System → Captain Vault at `/captain-vault`, needs `vault.read`
- Pages: [`VaultPage.tsx`](frontend/VaultPage.tsx)

## HTTP API

Base path `/api/v1/vault`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| POST | `/api/v1/vault/backup` |
| GET | `/api/v1/vault/destinations` |
| POST | `/api/v1/vault/destinations` |
| DELETE | `/api/v1/vault/destinations/{id}` |
| PATCH, PUT | `/api/v1/vault/destinations/{id}` |
| POST | `/api/v1/vault/destinations/{id}/test` |
| GET | `/api/v1/vault/packs` |
| DELETE | `/api/v1/vault/remote` |
| GET | `/api/v1/vault/remote` |
| GET | `/api/v1/vault/remote/download` |
| POST | `/api/v1/vault/restore` |
| DELETE | `/api/v1/vault/runs` |
| GET | `/api/v1/vault/runs` |
| DELETE | `/api/v1/vault/runs/{id}` |
| GET | `/api/v1/vault/runs/{id}` |
| GET | `/api/v1/vault/runs/{id}/logs` |
| GET | `/api/v1/vault/schedules` |
| POST | `/api/v1/vault/schedules` |
| DELETE | `/api/v1/vault/schedules/{id}` |
| PATCH, PUT | `/api/v1/vault/schedules/{id}` |

## Data

Tables: `vault_destinations`, `vault_runs`, `vault_schedules`.

Migrations are YAML files in [`database/`](database/) (2 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `vault.read`, `vault.write`
- Console: `captain vault`

## Layout

```
vault/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: console, http, jobs, service
  frontend/          React pages and styles
  database/          YAML migrations
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
