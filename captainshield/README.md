# Captain Shield

Module id: `captainshield` · version 1.1.0

Captain Shield is the host firewall. It turns plain-language rules (allowed admin networks, SIP allow and block lists by IP or hostname, country rules, rate limits, intrusion bans and a community block list) into an nftables policy. PHP only writes the desired state; the root system agent applies it.

## Good to know

- Desired policy is written as JSON under `/var/lib/captainpbx/captainshield/desired/`; `firewall.apply` on the system agent loads it.
- Packet order is: blocked or banned, allow lists, country rules, rate limits, then accept.
- Admin and SIP ports come from the listen-port catalog, so extra SIP transports open automatically.
- `captain:captainshield:panic-open` reopens admin access from the console if you lock yourself out.

## Where it shows up

- System → Captain Shield at `/captain-shield`, needs `captainshield.read`
- Pages: [`CaptainShieldPage.tsx`](frontend/CaptainShieldPage.tsx)

## HTTP API

Base path `/api/v1/captainshield`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/captainshield`.

| Method | Path |
| --- | --- |
| POST | `/api/v1/captainshield/admin-allow` |
| POST | `/api/v1/captainshield/admin-allow/revoke` |
| POST | `/api/v1/captainshield/allow-my-ip` |
| POST | `/api/v1/captainshield/apply` |
| POST | `/api/v1/captainshield/ban` |
| POST | `/api/v1/captainshield/block` |
| POST | `/api/v1/captainshield/block/revoke` |
| POST | `/api/v1/captainshield/geo` |
| POST | `/api/v1/captainshield/ids` |
| GET | `/api/v1/captainshield/lists` |
| POST | `/api/v1/captainshield/lockdown` |
| POST | `/api/v1/captainshield/mode` |
| POST | `/api/v1/captainshield/move` |
| PUT | `/api/v1/captainshield/ports` |
| POST | `/api/v1/captainshield/rates` |
| POST | `/api/v1/captainshield/reload` |
| POST | `/api/v1/captainshield/reset` |
| POST | `/api/v1/captainshield/setup` |
| POST | `/api/v1/captainshield/sip-allow` |
| POST | `/api/v1/captainshield/sip-allow/revoke` |
| POST | `/api/v1/captainshield/sip-mode` |
| GET | `/api/v1/captainshield/status` |
| POST | `/api/v1/captainshield/threat` |
| POST | `/api/v1/captainshield/trusted` |
| POST | `/api/v1/captainshield/trusted/revoke` |
| POST | `/api/v1/captainshield/unban` |

## Hooks into Captain Core

- Raises header health alerts (`PlatformHealthAlert`)
- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)

## Requirements

- Depends on: [`core`](../core/), [`system`](../system/)
- Permissions: `captainshield.read`, `captainshield.write`
- Console: `captain captainshield:ban`, `captain captainshield:blocked`, `captain captainshield:lookup`, `captain captainshield:panic-open`, `captain captainshield:status`, `captain captainshield:trust`, `captain captainshield:unban`, `captain captainshield:untrust`

## Layout

```
captainshield/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: console, http, jobs, service
  frontend/          React pages and styles
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CaptainShield
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
