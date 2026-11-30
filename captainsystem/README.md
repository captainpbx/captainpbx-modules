# Captain Bridge

Module id: `captainsystem` · version 1.1.0

Captain Bridge is the admin home for host settings that need root: timezone, language, IPv4 (DHCP or static), hostname and SMTP relay. Every change goes through an allowlisted verb on the system agent; PHP never runs a shell.

## Good to know

- Network changes keep a snapshot and roll back if the new address does not come up.
- Mail settings configure the local Postfix relay used for voicemail-to-email and alerts.
- The page shows whether the system agent is reachable and raises a header alert when it is not.

## Where it shows up

- System → Captain Bridge at `/captain-system`, needs `captainsystem.read`
- Pages: [`CaptainSystemPage.tsx`](frontend/CaptainSystemPage.tsx)

## HTTP API

Base path `/api/v1/captainsystem`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/captainsystem`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/captainsystem` |
| PUT | `/api/v1/captainsystem` |
| GET | `/api/v1/captainsystem/mail` |
| PUT | `/api/v1/captainsystem/mail` |
| POST | `/api/v1/captainsystem/mail/test` |
| GET | `/api/v1/captainsystem/network` |
| PUT | `/api/v1/captainsystem/network` |
| GET | `/api/v1/captainsystem/updates` |
| POST | `/api/v1/captainsystem/updates` |

## Data

Tables: `settings_mail`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `captainsystem.read`, `captainsystem.write`

## Layout

```
captainsystem/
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
sudo -u captain ./vendor/bin/phpunit --testsuite CaptainSystem
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
