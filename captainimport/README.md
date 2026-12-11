# Captain Import

Module id: `captainimport` · version 1.1.0

Bring a previous phone system into one organization. The operator walks a wizard: each step shows Captain names for what was found, waits for Approve, then applies in a background job through Core import ports owned by the target modules.

This module never writes another module's tables and never names the source product.

The module places no calls. Imported call history is stored as records only.

## Good to know

- Not installed on a new system (`"preinstall": false` in `module.json`). Install it from Modules when a migration is due, and uninstall it afterwards if you like.
- The page is for a platform administrator (system view), not inside one organization. The wizard uploads a backup in pieces into the inbox, or chooses a file already there. The next step opens the organization. The name is suggested from the backup and can be edited. An organization with that name is reused; otherwise it is created without the usual user, extension, and device caps. The import then runs inside it. People come in as regular users; administrator rights are given afterwards. Favorites are not imported. Saving a step keeps the rows in the import tables. The last step writes them. Start over returns to the first screen and leaves the backup file in the inbox. A remote pull is not offered on the page.
- After the backup is read, the first step is the **Import plan** (read-only). It shows what comes across by area (people, extensions, queues, routes, files and so on), and every old-system module with what happens to it: imported, partly, not imported, not needed (server, security and report settings), or not set up (installed but empty). Partly and not imported list what is left behind, with row counts. Custom files and custom dialplan files are counted and flagged; they are not imported. Statuses come from `CoverageRegistry`. A module not listed there counts as not imported. Dropped module keys and their row counts are recorded while staging (`dropped`, `module_rows` on the stage step); a backup staged before that shows key names only.
- Writes go through Core `ImportTarget` / `ImportMediaTarget`.
- Host work (SSH, rsync, mysqldump, tar) is system agent verbs, never PHP `shell_exec`.
- An SSH password or private key is stored encrypted and removed when the import is cancelled or deleted. Test only reads the server key. Login happens after that key is confirmed, and only with that key. Pull and sync run as a background job, one allowlisted folder or database at a time, and report progress. rsync does not keep remote owners, links, or device files. Exit 23 and 24 are a warning. The asterisk database dump is stored encrypted and the plaintext file is removed. A later sync copies only voicemail, call history, and recordings newer than the last pull, and updates existing calls instead of duplicating them.
- Prompt and music files are taken from the archive (any language under `sounds/<language>/custom/`, and `moh/<class>/`). The source missing flag is ignored. Conversion uses the `media.convert` verb. Stock music and license files are not imported.
- A trunk whose registration is `receive` comes in as "Provider registers to us" (info `trunk_receives_registration`). `trunk_host_missing` is only for `send` or `none` when no host is present. Every imported trunk starts off.
- Outbound routes keep their order, caller ID, emergency flag, and dial patterns. A pattern that matched on the caller keeps that match ("Only for callers"). A route that only some extensions could use gets one line per allowed extension (warning `route_limited_to_extensions`); an emergency route stays open to every extension (`emergency_route_open_to_all`). A leading `+` in a prepend is kept.
- Queues keep strategy, timers, members (static and dynamic, with penalty), announcements (position, hold time, frequencies), join and agent prompts, music, caller-ID prefix, ring instead of music, max wait, and recording. The failover destination is used for timeout, queue full, and nobody available. A break-out menu with one key becomes that exit key; with several keys, # leads to the menu. Ring groups keep order, strategy, ring time, prompt, and music.
- Call handling (step `handling`) maps schedules, time profiles, ring groups, queues, menus, conferences, paging, parking, and customised star codes. A destination that is not ready yet is stored as hangup with the object off, then linked after the rest of that step. An unmapped destination is a blocker with a picker. Inbound routes (step `inbound`) follow that, most specific first. Blocked callers become hangup routes. Conference PINs are masked in review.
- Voicemail messages (step `voicemail_messages`) copy messages and greetings. INBOX is new, Old is read, Urgent stays urgent, and any other folder is saved. Audio prefers wav, then WAV, then gsm converted with `media.convert`. Messages for a mailbox that was not imported are listed and left out. Nothing is emailed or transcribed.
- Cancel clears the SSH secret, deletes the staging database and the uploaded archive, and keeps the job folder for 30 days. Cleanup then removes the item, ledger, and decision rows and the working files. The report stays. A deleted import removes its folder immediately. Deleting the organization removes that organization's import job folders.
- Go live writes every approved step in order on one page that shows each step's progress and result (written, not imported, failed), including the call history copy. This module does not reload the phone system. Finish deletes the staging database and the uploaded archive, keeps a PDF report on the server (also available from the report endpoint), and starts 30 days during which undo still works. After that, cleanup removes working files and the undo rows. The report stays.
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
| GET | `/api/v1/captainimport/jobs/{id}/plan` |
| POST | `/api/v1/captainimport/jobs` |
| GET | `/api/v1/captainimport/jobs/{id}` |
| POST | `/api/v1/captainimport/jobs/{id}/cancel` |
| POST | `/api/v1/captainimport/jobs/{id}/uploads` |
| GET | `/api/v1/captainimport/uploads/{id}` |
| PUT | `/api/v1/captainimport/uploads/{id}/chunks/{index}` |
| POST | `/api/v1/captainimport/uploads/{id}/complete` |
| GET | `/api/v1/captainimport/inbox` (platform admin) |
| POST | `/api/v1/captainimport/inbox/uploads` then `.../chunks/{index}` then `.../complete` |
| GET | `/api/v1/captainimport/inbox/name?file=` |
| POST | `/api/v1/captainimport/organizations` `{name, file}` (reuses an organization with the same name) |
| GET | `/api/v1/captainimport/organizations/lookup?name=` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh` `{host, port, user, auth, password? or key?}` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/test` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/confirm` `{fingerprint}` |
| POST | `/api/v1/captainimport/jobs/{id}/ssh/pull` |
| POST | `/api/v1/captainimport/jobs/{id}/sync` |
| POST | `/api/v1/captainimport/jobs/{id}/scan` `{source: upload\|inbox, file?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/map` `teams\|people\|desks\|contacts\|sounds\|trunks\|outbound\|handling\|inbound` |
| GET | `/api/v1/captainimport/jobs/{id}/items?step=&page=&per_page=&status=&q=` |
| GET | `/api/v1/captainimport/jobs/{id}/people?q=&team=&filter=&sort=&dir=&page=&per_page=` |
| GET | `/api/v1/captainimport/jobs/{id}/desks?q=&filter=&sort=&dir=&page=&per_page=` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/skip` `{source_keys? or all_blocked?, skip}` (any step but teams; leave out without fixing; a desk takes its phones, mailbox and owner link along) |
| POST | `/api/v1/captainimport/jobs/{id}/decisions` `{source_key, include?, mode?, number?, person_ref?, owner_ref?, drop_email?, destination_type?, destination_id?, email?, username?, link_login?}` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/validate` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/approve` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/retry` |
| POST | `/api/v1/captainimport/jobs/{id}/steps/{step}/undo` |
| GET | `/api/v1/captainimport/jobs/{id}/golive` |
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
