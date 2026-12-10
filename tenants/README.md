# Organizations

Module id: `tenants` · version 1.1.0

Organizations (tenants): create, edit, enable and disable customer organizations, each with its own SIP domain, short code and limits. Every other module stores its rows against a tenant and Core filters by it on the server.

## Good to know

- The browser never chooses the tenant id for a write; Core resolves it from the session.
- Accepting unidentified inbound SIP is off by default and only a platform administrator can turn it on.
- `captain:tenants:create` creates an organization from the command line.

## Where it shows up

- Platform → Organizations at `/tenants`, needs `tenants.read`
- Pages: [`TenantsPage.tsx`](frontend/TenantsPage.tsx)

## HTTP API

Base path `/api/v1/tenants`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/tenants`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/tenants` |
| POST | `/api/v1/tenants` |
| GET | `/api/v1/tenants/context` |
| POST | `/api/v1/tenants/select` |
| GET | `/api/v1/tenants/{id}` |
| PATCH | `/api/v1/tenants/{id}` |
| DELETE | `/api/v1/tenants/{id}` — in one database transaction, removes each person, then every tenant-scoped row, then the organization row. The media folder and that organization's import job folders are removed after that commit. A job-folder symlink is unlinked and not followed. A person who belongs to no other organization is deleted, including the login, so that email can be used again. A platform user keeps their account. |
| POST | `/api/v1/tenants/{id}/disable` |
| POST | `/api/v1/tenants/{id}/enable` |

## Data

Tables: `tenants_tenants`.

Migrations are YAML files in [`database/`](database/) (5 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`core`](../core/), [`auth`](../auth/)
- Permissions: `tenants.read`, `tenants.write`
- Platform module: always installed and cannot be disabled.
- Console: `captain tenants:create`

## Layout

```
tenants/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: console, http, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Tenants
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
