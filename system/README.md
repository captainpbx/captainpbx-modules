# System

Module id: `system` · version 1.0.1

System health and the Update Center. Health shows Asterisk, MariaDB, Redis, Nginx, PHP-FPM, disk, memory and CPU. The Update Center checks the signed module channel, installs or rolls back module packages, and applies Debian package updates.

## Good to know

- Module packages are verified (SHA-256 and Ed25519 signature) before anything on disk changes.
- OS updates apply safe packages only; held stack packages (PHP, Node, MariaDB, Nginx) are upgraded deliberately.
- Download, apply and rollback run on the system agent as root.

## Where it shows up

- System → Captain Update Center at `/system/modules`, needs `system.modules.read`
- Pages: [`ModulesPage.tsx`](frontend/ModulesPage.tsx), [`SystemPage.tsx`](frontend/SystemPage.tsx)

## HTTP API

Base path `/api/v1/system`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/system`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/system/health` |
| GET | `/api/v1/system/modules` |
| POST | `/api/v1/system/modules/channel/check` |
| POST | `/api/v1/system/modules/{id}/channel/apply` |
| POST | `/api/v1/system/modules/{id}/channel/download` |
| POST | `/api/v1/system/modules/{id}/channel/rollback` |
| POST | `/api/v1/system/modules/{id}/disable` |
| POST | `/api/v1/system/modules/{id}/enable` |
| POST | `/api/v1/system/modules/{id}/install` |
| POST | `/api/v1/system/modules/{id}/uninstall` |
| POST | `/api/v1/system/modules/{id}/upgrade` |

## Hooks into Captain Core

- Adds Captain Watch widgets (`WidgetProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `system.health.read`, `system.modules.read`, `system.modules.write`
- Platform module: always installed and cannot be disabled.

## Layout

```
system/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service, widget
  frontend/          React pages and styles
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
