# Queue Analytics

Module id: `queuereports` · version 1.1.0

Queue Analytics: service level, abandon rate, agent performance and trends from the fact tables written by the queues module. The catalog has 27 reports with on-screen charts and CSV, JSON and PDF export.

## Good to know

- Filters apply when you press Apply, so changing several filters does not run several queries.
- Reports read summary tables only; they never query AMI.

## Where it shows up

- Insights → Queue Analytics at `/queue-analytics` (organization view), needs `queuereports.read`
- Pages: [`QueueReportsPage.tsx`](frontend/QueueReportsPage.tsx)

## HTTP API

Base path `/api/v1/queue-analytics`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/queuereports`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/queue-analytics/export` |
| GET | `/api/v1/queue-analytics/performance` |
| GET | `/api/v1/queue-analytics/summary` |
| GET | `/api/v1/queue-analytics/templates` |
| GET | `/api/v1/queue-reports/export` |
| GET | `/api/v1/queue-reports/performance` |
| GET | `/api/v1/queue-reports/summary` |
| GET | `/api/v1/queue-reports/templates` |

## Requirements

- Depends on: [`queues`](../queues/)
- Permissions: `queuereports.read`, `queuereports.schedule`

## Layout

```
queuereports/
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
sudo -u captain ./vendor/bin/phpunit --testsuite QueueReports
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
