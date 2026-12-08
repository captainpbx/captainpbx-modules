# Captain Import

Module id: `captainimport` · version 1.1.0

Bring a previous phone system into one organization. The operator walks a wizard: each step shows Captain names for what was found, waits for Approve, then applies in a background job through Core import ports owned by the target modules.

This module never writes another module's tables and never names the source product.

The module places no calls. Imported call history is stored as records only.

## Good to know

- Source: a backup archive, a file already on this server, SSH pull, or separate database dumps plus media.
- Writes go through Core `ImportTarget` / `ImportMediaTarget`.
- Host work (SSH, rsync, mysqldump, tar) is system agent verbs, never PHP `shell_exec`.

## Where it shows up

- System → Captain Import at `/captain-import`, needs `captainimport.read`
- Pages: [`frontend/CaptainImportPage.tsx`](frontend/CaptainImportPage.tsx)

## HTTP API

Base path `/api/v1/captainimport`. Session cookie plus CSRF on writes; API tokens use `Authorization: Bearer`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/captainimport/jobs` |
| POST | `/api/v1/captainimport/jobs` |
| GET | `/api/v1/captainimport/jobs/{id}` |
| POST | `/api/v1/captainimport/jobs/{id}/cancel` |
| POST | `/api/v1/captainimport/jobs/{id}/uploads` |
| GET | `/api/v1/captainimport/uploads/{id}` |
| PUT | `/api/v1/captainimport/uploads/{id}/chunks/{index}` |
| POST | `/api/v1/captainimport/uploads/{id}/complete` |
| GET | `/api/v1/captainimport/inbox` (platform admin) |
| POST | `/api/v1/captainimport/jobs/{id}/scan` `{source: upload\|inbox, file?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/map` `teams\|people\|desks\|contacts\|favorites` |
| GET | `/api/v1/captainimport/jobs/{id}/items?step=&page=&per_page=&status=&q=` |
| POST | `/api/v1/captainimport/jobs/{id}/decisions` `{source_key, include?, mode?, number?, person_ref?, owner_ref?, tenant_admin?, drop_email?, email?, username?, link_login?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/validate` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/approve` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/retry` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/undo` |

## Data

Tables: `captainimport_jobs`, `captainimport_uploads`, `captainimport_upload_chunks`, `captainimport_steps`, `captainimport_items`, `captainimport_decisions`, `captainimport_ledger`, `captainimport_logs`.

Working files live under `/var/lib/captainpbx/import/<jobId>/` and are not part of Captain Vault.

Staging SQLite: Contact Manager `configs.data` is `contactmanager_flat` (group by `groupname`+`grouptype`). `configs.favorite.id` is the owner uid when `user` is absent. Contacts map `counts_json` includes `staff_rows`.

## Hooks into Captain Core

- Implements Core `JobTypeProvider` / `JobHandler`
- Owns wizard mapping; writes go through Core `ImportTarget` in groups, users, extensions, devices, voicemail, directory
- Contributes job metadata to Captain Vault (`DataPackContributor`) — not staging archives

## Requirements

- Depends on: [`core`](../core/), [`tenants`](../tenants/), [`users`](../users/)
- Permissions: `captainimport.read`, `captainimport.write`, `captainimport.history`

## Layout

```
captainimport/
  module.json
  backend/
  frontend/
  database/
  i18n/
  tests/
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CaptainImport
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
