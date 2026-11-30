# Core

Module id: `core` · version 1.1.0

The first module that boots. It provides the dashboard, the header category list and the setup wizard's demo data. It cannot be disabled.

## Good to know

- The demo option creates a Demo organization with Alice on 1001 and Bob on 1002 through the normal services.
- This is a product module. The Captain Core framework itself lives in the `captaincore` repository.

## Where it shows up

- Pages: [`DashboardPage.tsx`](frontend/DashboardPage.tsx)

## HTTP API

Base path `/api/v1/core`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/core`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/core/dashboard` |
| POST | `/api/v1/core/setup/demo` |

## Requirements

- Depends on: nothing beyond Captain Core
- Permissions: `core.dashboard.read`, `core.setup.write`
- Platform module: always installed and cannot be disabled.

## Layout

```
core/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Core
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
