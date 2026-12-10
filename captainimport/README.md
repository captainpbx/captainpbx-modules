# Captain Import

Module id: `captainimport` · version 1.1.0

Bring a previous phone system into one organization. The operator walks a wizard: each step shows Captain names for what was found, waits for Approve, then applies in a background job through Core import ports owned by the target modules.

This module never writes another module's tables and never names the source product.

The module places no calls. Imported call history is stored as records only.

## Good to know

- Source: a backup archive, a file already on this server, SSH pull, or separate database dumps plus media.
- Writes go through Core `ImportTarget` / `ImportMediaTarget`.
- Host work (SSH, rsync, mysqldump, tar) is system agent verbs, never PHP `shell_exec`.
- An SSH password or private key is stored encrypted and removed when the import is cancelled or deleted. Test only reads the server key. Login happens after that key is confirmed, and only with that key. Pull and sync run as a background job, one allowlisted folder or database at a time, and report progress. rsync does not keep remote owners, links, or device files. Exit 23 and 24 are a warning. The asterisk database dump is stored encrypted and the plaintext file is removed. A later sync copies only voicemail, call history, and recordings newer than the last pull, and updates existing calls instead of duplicating them.
- Prompt and music files are taken from the archive (any language under `sounds/<language>/custom/`, and `moh/<class>/`). The source missing flag is ignored. Conversion uses the `media.convert` verb. Stock music and license files are not imported.
- A trunk whose registration is `receive` is skipped with `trunk_registers_inbound`. `trunk_host_missing` is only for `send` or `none` when no host is present.
- Call handling (step `handling`) maps schedules, time profiles, ring groups, queues, menus, conferences, paging, parking, and customised star codes. A destination that is not ready yet is stored as hangup with the object off, then linked after the rest of that step. An unmapped destination is a blocker with a picker. Inbound routes (step `inbound`) follow that, most specific first. Blocked callers become hangup routes. Conference PINs are masked in review.
- Voicemail messages (step `voicemail_messages`) copy messages and greetings. INBOX is new, Old is read, Urgent stays urgent, and any other folder is saved. Audio prefers wav, then WAV, then gsm converted with `media.convert`. Messages for a mailbox that was not imported are listed and left out. Nothing is emailed or transcribed.
- Cancel clears the SSH secret, deletes the staging database and the uploaded archive, and keeps the job folder for 30 days. Cleanup then removes the item, ledger, and decision rows and the working files. The report stays. A deleted import removes its folder immediately. Deleting the organization removes that organization's import job folders.
- Go live stores a checklist on the job: point phones at this server, move outside numbers, test inbound, test outbound and emergency, tell people about portal logins, switch off the old system, and record that Sync & Apply was run from the header. This module does not reload the phone system. Final sync is the SSH delta pull. Finish deletes the staging database and the uploaded archive, keeps a PDF report (the same report also downloads as a spreadsheet), and starts 30 days during which undo still works. After that, cleanup removes working files and the undo rows. The report stays.
- Undo of a step, or of the whole import from last step to first, removes or restores those rows. A second undo retries a step left undoing. A step with no ledger rows returns to review. A ledger row whose type has no handler is kept, the step is marked done with errors, and the row gets `undo_target_missing`. Phones keep the previous behavior until Sync & Apply. A later finished step that depends on this one must be undone first.
- Call history (step `history`) reads the call-detail dump first, then recordings. Legs that share a linked id become one call: earliest start, latest end, answered if any leg answered, source from the first leg, destination from the leg that answered, and the trunk from any leg. Times are stored in UTC. Direction is inferred on that call. A trunk is taken from the trunk step. A call that names a recording file missing from the backup is listed as info. Recordings link to the call by the recording file name, then by the unique id in the file name. A recording with no call is still imported. Undo removes the rows and the files. If the next retention run would delete what was just imported, the step stays blocked until the range is shorter or the organization limit is raised.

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
| POST | `/api/v1/captainimport/jobs/{id}/ssh` `{host, port, user, auth, password? or key?}` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/test` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/confirm` `{fingerprint}` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/pull` |
| POST | `/api/v1/captainimport/jobs/{id}/sync` |
| POST | `/api/v1/captainimport/jobs/{id}/scan` `{source: upload\|inbox, file?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/map` `teams\|people\|desks\|contacts\|favorites\|sounds\|trunks\|outbound\|handling\|inbound` |
| GET | `/api/v1/captainimport/jobs/{id}/items?step=&page=&per_page=&status=&q=` |
| POST | `/api/v1/captainimport/jobs/{id}/decisions` `{source_key, include?, mode?, number?, person_ref?, owner_ref?, tenant_admin?, drop_email?, destination_type?, destination_id?, email?, username?, link_login?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/validate` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/approve` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/retry` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/undo` |
| GET | `/api/v1/captainimport/jobs/{id}/golive` |
| POST | `/api/v1/captainimport/jobs/{id}/checklist` `{key, checked}` |
| GET | `/api/v1/captainimport/jobs/{id}/report?format=json\|csv\|pdf` |
| POST | `/api/v1/captainimport/jobs/{id}/finish` |
| POST | `/api/v1/captainimport/jobs/{id}/undo` |

## Data

Tables: `captainimport_jobs`, `captainimport_uploads`, `captainimport_upload_chunks`, `captainimport_steps`, `captainimport_items`, `captainimport_decisions`, `captainimport_ledger`, `captainimport_logs`.

Working files live under `/var/lib/captainpbx/import/<jobId>/` and are not part of Captain Vault.

Staging SQLite: Contact Manager `configs.data` is `contactmanager_flat` (group by `groupname`+`grouptype`). `configs.favorite.id` is the owner uid when `user` is absent. Contacts map `counts_json` includes `staff_rows`.

## Hooks into Captain Core

- Implements Core `JobTypeProvider` / `JobHandler`
- Owns wizard mapping; writes go through Core `ImportTarget` in groups, users, extensions, devices, voicemail, directory, sounds, moh, trunks, outbound, callingpolicy, businesshours, ringgroups, queues, ivr, conferences, paging, parking, featurecodes, inbound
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
