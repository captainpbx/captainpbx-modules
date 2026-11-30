# Captain Audit

Module id: `audit` · version 1.1.0

A record of who did what in the admin UI: creates, updates, deletes, sign-ins and sign-outs. Secrets are redacted before anything is written. The log is visible to platform administrators in System view.

## Good to know

- Every row stores the actor, tenant, action, target and the redacted request body.
- Other modules do not write here directly. Core's audit hook records changes for them.
- Retention follows the database retention settings in Settings.

## Where it shows up

- System → Captain Audit at `/audit`, needs `audit.read`
- Pages: [`AuditPage.tsx`](frontend/AuditPage.tsx)

## HTTP API

Base path `/api/v1/audit`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/audit`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/audit` |
| GET | `/api/v1/audit/actors` |

## Data

Tables: `audit_events`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `audit.read`

## Layout

```
audit/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Audit
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
