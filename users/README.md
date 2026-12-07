# People

Module id: `users` · version 1.1.0

People: the accounts that can sign in to the admin UI or portal, their roles and what they may see. Desk phones are created on Extensions and passwords and MFA live in Auth.

## Good to know

- Roles are permission sets from `backend/rbac/RoleCatalog.php`; custom roles can be added per organization.
- View only platform administrators can read everything and change nothing.
- `captain:users:seed-roles` re-seeds the built-in roles.

## Where it shows up

- People → People at `/users`, needs `users.read`
- Platform → Roles & Permissions at `/users/roles`, needs `users.read`
- Pages: [`RolesPage.tsx`](frontend/RolesPage.tsx), [`UsersPage.tsx`](frontend/UsersPage.tsx)

## HTTP API

Base path `/api/v1/users`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/users`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/users` |
| POST | `/api/v1/users` |
| POST | `/api/v1/users/bulk-delete` |
| GET | `/api/v1/users/lookup` |
| GET | `/api/v1/users/roles` |
| GET | `/api/v1/users/roles/grantable` |
| GET, POST | `/api/v1/users/tenant-roles` |
| GET, PATCH, DELETE | `/api/v1/users/tenant-roles/{id}` |
| DELETE | `/api/v1/users/{id}` |
| GET | `/api/v1/users/{id}` |
| PATCH | `/api/v1/users/{id}` |
| POST | `/api/v1/users/{id}/disable` |
| POST | `/api/v1/users/{id}/enable` |
| POST | `/api/v1/users/{id}/extensions` |
| DELETE | `/api/v1/users/{id}/extensions/{extensionId}` |
| GET | `/api/v1/users/{id}/password` |
| POST | `/api/v1/users/{id}/roles` |
| POST | `/api/v1/users/{id}/tenants` |

## Data

Tables: `users_profiles`, `users_role_permissions`, `users_roles`, `users_tenant_role_permissions`, `users_tenant_roles`, `users_user_extensions`, `users_user_identities`, `users_user_platform_roles`, `users_user_roles`, `users_user_tenant_roles`, `users_user_tenants`.

Migrations are YAML files in [`database/`](database/) (6 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Implements Core `ImportTarget` kinds `person`, `person_role`, `person_extension_link`
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`core`](../core/), [`auth`](../auth/), [`tenants`](../tenants/)
- Permissions: `users.read`, `users.write`, `users.role.assign`, `users.roles.write`
- Platform module: always installed and cannot be disabled.
- Console: `captain users:seed-roles`

## Layout

```
users/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, console, datapack, http, identity, importing, rbac, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Users
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
