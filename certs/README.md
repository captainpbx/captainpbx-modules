# Captain Trust

Module id: `certs` · version 1.1.0

Captain Trust manages the appliance TLS certificate. It keeps an inventory, generates or regenerates a self-signed certificate, imports PEM files, issues and renews ACME certificates, and deploys the active one to nginx.

## Good to know

- Issuing, renewing and deploying run through system agent verbs (`certs.*`).
- ACME uses the HTTP-01 webroot that nginx serves on port 80.
- Renewal runs as a scheduled job well before expiry.
- The same certificate is used for the WebRTC WSS listener.

## Where it shows up

- System → Captain Trust at `/certs`, needs `certs.read`
- Pages: [`CertsPage.tsx`](frontend/CertsPage.tsx)

## HTTP API

Base path `/api/v1/certs`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/certs`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/certs` |
| POST | `/api/v1/certs/acme/issue` |
| POST | `/api/v1/certs/acme/renew-due` |
| POST | `/api/v1/certs/import` |
| POST | `/api/v1/certs/rollback-self-signed` |
| POST | `/api/v1/certs/self-signed/ensure` |
| POST | `/api/v1/certs/self-signed/regenerate` |
| POST | `/api/v1/certs/{id}/deploy` |

## Data

Tables: `certs_certificates`, `certs_deployments`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)

## Requirements

- Depends on: [`core`](../core/), [`captainsystem`](../captainsystem/)
- Permissions: `certs.read`, `certs.write`

## Layout

```
certs/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, jobs, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Certs
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
