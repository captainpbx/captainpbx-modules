# Conferences

Module id: `conferences` · version 1.1.0

Conference rooms on Asterisk ConfBridge. Rooms have PINs, a directory entry, live controls (mute, kick, lock, invite), optional mixed recording and a session report.

## Good to know

- Generates `confbridge_captain.conf` plus dialplan for each room.
- Live control uses AMI through the asterisk module.
- Rooms appear in the destination picker, so inbound routes and IVRs can send callers straight in.
- Portal users get a conference page for the rooms they own.

## Where it shows up

- Voice → Conferences at `/conferences` (organization view), needs `conferences.read`
- Insights → Conference Analytics at `/conference-analytics` (organization view), needs `conferences.read`
- Pages: [`ConferenceReportsPage.tsx`](frontend/ConferenceReportsPage.tsx), [`ConferencesPage.tsx`](frontend/ConferencesPage.tsx), [`PortalConferencePage.tsx`](frontend/PortalConferencePage.tsx)

## HTTP API

Base path `/api/v1/conferences`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/conferences` |
| POST | `/api/v1/conferences` |
| POST | `/api/v1/conferences/directories` |
| DELETE | `/api/v1/conferences/directories/{id}` |
| PATCH, PUT | `/api/v1/conferences/directories/{id}` |
| GET | `/api/v1/conferences/live` |
| GET | `/api/v1/conferences/report` |
| GET | `/api/v1/conferences/sessions/{id}/mix` |
| DELETE | `/api/v1/conferences/{id}` |
| GET | `/api/v1/conferences/{id}` |
| PATCH, PUT | `/api/v1/conferences/{id}` |
| PUT | `/api/v1/conferences/{id}/acl` |
| POST | `/api/v1/conferences/{id}/actions` |
| GET | `/api/v1/portal/conferences/live` |
| POST | `/api/v1/portal/conferences/{id}/actions` |

## Data

Tables: `conference_acl`, `conference_directories`, `conference_participants`, `conference_rooms`, `conference_sessions`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `confbridge_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`moh`](../moh/), [`sounds`](../sounds/)
- Permissions: `conferences.read`, `conferences.write`

## Layout

```
conferences/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, events, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Conferences
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
