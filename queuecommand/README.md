# Queue Command Center

Module id: `queuecommand` · version 1.1.0

The live queue desk and wallboard. Agents see their own queues; supervisors see the queues they supervise and can listen, whisper or barge.

## Good to know

- Live state arrives as coalesced WebSocket snapshots from the portal events service.
- This module owns no queue configuration or report tables.

## Where it shows up

- Pages: [`QueueCommandPage.tsx`](frontend/QueueCommandPage.tsx)

## HTTP API

Base path `/api/v1/queue-command`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| POST | `/api/v1/queue-command/actions` |
| GET | `/api/v1/queue-command/board` |
| POST | `/api/v1/queue-command/coach` |
| GET | `/api/v1/queue-command/desk` |
| GET | `/api/v1/queue-command/me` |
| GET | `/api/v1/queue-command/wallboard` |

## Requirements

- Depends on: [`queues`](../queues/)
- Permissions: `queuecommand.operate`, `queuecommand.wallboard`, `queuecommand.agent`, `queuecommand.coach`

## Layout

```
queuecommand/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
