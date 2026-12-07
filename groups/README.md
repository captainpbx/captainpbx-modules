# Teams

Module id: `groups` · version 1.1.0

Teams inside an organization. A person can be in many teams. Teams are used for directory lists, ring and pickup targets and calling policy; they never grant permissions (roles do that).

## Good to know

- Shown as Teams in the UI; the module id stays `groups`.
- A default team list is seeded for new organizations.

## Where it shows up

- People → Teams at `/groups` (organization view), needs `groups.read`
- Pages: [`GroupsPage.tsx`](frontend/GroupsPage.tsx)

## HTTP API

Base path `/api/v1/groups`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/groups`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/groups` |
| POST | `/api/v1/groups` |
| DELETE | `/api/v1/groups/{id}` |
| GET | `/api/v1/groups/{id}` |
| PATCH | `/api/v1/groups/{id}` |
| GET | `/api/v1/groups/{id}/members` |
| POST | `/api/v1/groups/{id}/members` |
| POST | `/api/v1/groups/{id}/members/remove` |
| DELETE | `/api/v1/groups/{id}/members/{userId}` |

## Data

Tables: `groups_groups`, `groups_memberships`.

Migrations are YAML files in [`database/`](database/) (2 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Implements Core `ImportTarget` kinds `team`, `team_member`
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`users`](../users/)
- Permissions: `groups.read`, `groups.write`

## Layout

```
groups/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, datapack, http, importing, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Groups
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
