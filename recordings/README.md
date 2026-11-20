# Call recordings

Module id: `recordings` · version 0.2.1

Call recordings: a report with summary charts, filters and playback, archive settings, and own-only playback in the portal. Whether a call is recorded is set on extensions, routes, queues, ring groups and IVRs.

## Good to know

- Recordings are indexed when written, so the report never walks the disk.
- Archive and retention run as background jobs.
- Portal users can only play their own recordings.

## Where it shows up

- Media → Call recordings at `/recordings` (organization view), needs `recordings.read`
- Pages: [`PortalRecordingsPage.tsx`](frontend/PortalRecordingsPage.tsx), [`RecordingsPage.tsx`](frontend/RecordingsPage.tsx)

## HTTP API

Base path `/api/v1/recordings`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/recordings`.

| Method | Path |
| --- | --- |
| DELETE | `/api/v1/recordings` |
| GET | `/api/v1/recordings` |
| GET | `/api/v1/recordings/cloud` |
| PUT, POST | `/api/v1/recordings/cloud` |
| GET | `/api/v1/recordings/export` |
| GET | `/api/v1/recordings/files` |
| POST | `/api/v1/recordings/index` |
| GET | `/api/v1/recordings/settings` |
| PUT, POST | `/api/v1/recordings/settings` |
| GET | `/api/v1/recordings/summary` |
| GET | `/api/v1/recordings/tars` |
| POST | `/api/v1/recordings/tars/archive` |
| DELETE | `/api/v1/recordings/tars/{id}` |
| GET | `/api/v1/recordings/{linkedid}` |
| GET | `/api/v1/recordings/{linkedid}/download` |

## Data

Tables: `recordings_cloud_settings`, `recordings_items`, `recordings_settings`, `recordings_tars`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`cdr`](../cdr/)
- Permissions: `recordings.read`, `recordings.write`, `recordings.admin`

## Layout

```
recordings/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: datapack, http, jobs, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Recordings
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
