# Captain Bulk

Module id: `bulk` · version 0.1.1

Captain Bulk: import and export configuration as spreadsheets. Each module that wants bulk support contributes a sheet (extensions, ring groups, routes and so on), and Bulk runs the import or export as a background job with progress and a log.

## Good to know

- Sheets come from modules through Core's `BulkSheetProvider` port, so new modules join without changes here.
- Each sheet declares its fields and record types, so an import is checked against the same rules as the UI before anything is written.
- Runs are queued on the job worker; the page polls the run status.
- `captain:bulk` exposes the same operations on the command line.

## Where it shows up

- System → Captain Bulk at `/captain-bulk`, needs `bulk.read`
- Pages: [`BulkPage.tsx`](frontend/BulkPage.tsx)

## HTTP API

Base path `/api/v1/bulk`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| POST | `/api/v1/bulk/export` |
| POST | `/api/v1/bulk/import` |
| GET | `/api/v1/bulk/jobs` |
| GET | `/api/v1/bulk/jobs/{id}/download` |
| GET | `/api/v1/bulk/jobs/{id}/logs` |
| GET | `/api/v1/bulk/packs` |
| POST | `/api/v1/bulk/preview` |
| GET | `/api/v1/bulk/sheets` |
| GET | `/api/v1/bulk/tenants` |
| POST | `/api/v1/bulk/verify` |

## Data

Tables: `bulk_jobs`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `bulk.read`, `bulk.write`
- Console: `captain bulk`

## Layout

```
bulk/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, console, http, service
  frontend/          React pages and styles
  database/          YAML migrations
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
