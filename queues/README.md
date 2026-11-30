# Queue

Module id: `queues` · version 1.1.0

Call queues on Asterisk `app_queue`: strategies, static and dynamic agents, announcements, and the destinations a call takes when it cannot wait. Queue events are folded into fact tables that drive the live desk and the reports.

## Good to know

- Generates `queues_captain.conf` and `queuerules_captain.conf`.
- Agent pause state is published as a custom device state so BLF keys can show it.
- Live state is kept in Redis and published as snapshots instead of on every event.

## Where it shows up

- Queues → Queue at `/queues` (organization view), needs `queues.read`
- Pages: [`QueuesPage.tsx`](frontend/QueuesPage.tsx)

## HTTP API

Base path `/api/v1/queues`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/queues` |
| POST | `/api/v1/queues` |
| DELETE | `/api/v1/queues/{id}` |
| GET | `/api/v1/queues/{id}` |
| PATCH, PUT | `/api/v1/queues/{id}` |

## Data

Tables: `queue_attempt_facts`, `queue_call_facts`, `queue_member_facts`, `queue_members`, `queue_pause_reasons`, `queue_pause_sessions`, `queues`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `queuerules_captain.conf`
- `queues_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Writes Asterisk configuration (`ConfigProvider`)
- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes feature codes (`FeatureCodeProvider`)
- Restores feature state into AstDB after an Asterisk restart (`FeatureStateRehydrate`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`sounds`](../sounds/), [`moh`](../moh/)
- Permissions: `queues.read`, `queues.write`

## Layout

```
queues/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, destination, events, http, live, port, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Queues
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
