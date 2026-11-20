# API Tokens

Module id: `apitokens` · version 0.1.1

Developer API credentials for an organization. An administrator creates a token, picks which resources it may read or write, and hands the client a short-lived JWT access token plus a refresh token that rotates on every use.

## Good to know

- Access tokens are JWTs; send them as `Authorization: Bearer <token>`.
- Refresh with `POST /api/v1/auth/token/refresh`. The old refresh token stops working as soon as a new one is issued.
- The refresh token is shown once at creation. Only a hash is stored.
- Permissions are a per-resource read/write matrix, checked by the same authorizer the web UI uses.

## Where it shows up

- Integrations → System API at `/settings/api` (organization view), needs `api.tokens.read`
- Tabs: **Tokens** (create with presets, revoke), **How to connect** (four steps with copy-ready examples, answer codes, paging, applying changes), **API reference** (the full reference, the OpenAPI file, and one link per area that is turned on)
- For live calls (events, call control, live audio) the page points to Captain Connect
- Pages: [`ApiTokensPage.tsx`](frontend/ApiTokensPage.tsx), [`SystemApiGuide.tsx`](frontend/SystemApiGuide.tsx)

## HTTP API

Base path `/api/v1/api-tokens`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/apitokens`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/api-tokens` |
| POST | `/api/v1/api-tokens` |
| GET | `/api/v1/api-tokens/access-catalog` |
| DELETE | `/api/v1/api-tokens/{id}` |
| PATCH | `/api/v1/api-tokens/{id}` |
| POST | `/api/v1/auth/token/refresh` |
| POST | `/api/v1/auth/token/revoke` |

## Data

Tables: `api_tokens`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`tenants`](../tenants/), [`auth`](../auth/), [`users`](../users/)
- Permissions: `api.tokens.read`, `api.tokens.write`

## Layout

```
apitokens/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite ApiTokens
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
