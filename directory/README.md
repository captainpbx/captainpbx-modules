# Directory

Module id: `directory` · version 1.1.0

The contact directory: staff from Extensions, outside contacts, shared lists and personal favorites, with live presence. It is a read model built from other modules, not the owner of user or extension data.

## Good to know

- Presence and BLF state come from Core's presence bus, fed by Asterisk events.
- Lists use cursor pagination, so large directories stay quick.
- The portal directory shows the same data scoped to what the signed-in user may see.

## Where it shows up

- People → Contacts at `/directory` (organization view), needs `directory.read`
- Pages: [`DirectoryGuidePage.tsx`](frontend/DirectoryGuidePage.tsx), [`DirectoryPage.tsx`](frontend/DirectoryPage.tsx), [`PortalDirectoryPage.tsx`](frontend/PortalDirectoryPage.tsx)

## HTTP API

Base path `/api/v1/directory`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/directory/contacts` |
| POST | `/api/v1/directory/contacts` |
| DELETE | `/api/v1/directory/contacts/{ref}` |
| GET | `/api/v1/directory/contacts/{ref}` |
| PATCH | `/api/v1/directory/contacts/{ref}` |
| GET | `/api/v1/directory/favorites` |
| POST | `/api/v1/directory/favorites` |
| POST | `/api/v1/directory/favorites/copy-template/{listId}` |
| POST | `/api/v1/directory/favorites/from-team/{teamId}` |
| PUT | `/api/v1/directory/favorites/order` |
| DELETE | `/api/v1/directory/favorites/{ref}` |
| GET | `/api/v1/directory/lists` |
| POST | `/api/v1/directory/lists` |
| DELETE | `/api/v1/directory/lists/{id}` |
| GET | `/api/v1/directory/lists/{id}` |
| PATCH | `/api/v1/directory/lists/{id}` |
| PUT | `/api/v1/directory/lists/{id}/acl` |
| GET | `/api/v1/directory/lists/{id}/members` |
| POST | `/api/v1/directory/lists/{id}/members` |
| DELETE | `/api/v1/directory/lists/{id}/members/{memberId}` |
| GET | `/api/v1/directory/presence` |
| GET | `/api/v1/directory/presence/me` |
| PUT | `/api/v1/directory/presence/me` |
| GET | `/api/v1/directory/teams` |
| POST | `/api/v1/portal/events/ticket` |

## Data

Tables: `directory_contacts`, `directory_extension_presence`, `directory_favorite_seed`, `directory_favorites`, `directory_list_acl`, `directory_list_members`, `directory_lists`.

Migrations are YAML files in [`database/`](database/) (5 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)
- Implements Core `ImportTarget` for contacts, lists, list ACL, and favorites (`backend/importing/`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`users`](../users/), [`extensions`](../extensions/), [`groups`](../groups/)
- Permissions: `directory.read`, `directory.write`, `directory.admin`

## Layout

```
directory/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, datapack, http, service, importing (Captain Import targets)
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Directory
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
