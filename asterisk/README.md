# Asterisk

Module id: `asterisk` · version 1.1.0

The only module that talks to Asterisk directly. It owns the AMI and ARI connection settings, the per-tenant manager users, and the appliance-wide SIP settings (transports, RTP range, NAT, STUN/TURN). It also runs Sync & Apply, which turns everything other modules have saved into Asterisk configuration and reloads the right Asterisk modules.

## Good to know

- Apply writes generated files to `/var/lib/captainpbx/asterisk/*_captain.conf` only. Nothing here edits `/etc/asterisk`.
- Endpoint-only changes use `pjsip reload`. Transport, `[global]`, new auth objects, or removed trunks trigger `module reload res_pjsip.so`. RTP changes reload `res_rtp_asterisk.so`. `core reload` is never used.
- After a soft reload, Apply checks AMI for any generated endpoint that did not load and module-reloads PJSIP if needed.
- Saving the RTP range also updates the Captain Shield firewall so media ports stay open.
- SIP is PJSIP only. `chan_sip` is never loaded.

## Where it shows up

- Platform → Global SIP Settings at `/asterisk/global-sip`, needs `asterisk.sip.read`
- Platform → AMI / ARI users at `/asterisk/users`, needs `asterisk.users.read`
- Pages: [`AsteriskUsersPage.tsx`](frontend/AsteriskUsersPage.tsx), [`GlobalSipPage.tsx`](frontend/GlobalSipPage.tsx)

## HTTP API

Base path `/api/v1/asterisk`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/asterisk`.

| Method | Path |
| --- | --- |
| POST | `/api/v1/asterisk/apply` |
| GET | `/api/v1/asterisk/apply-status` |
| GET | `/api/v1/asterisk/global-sip` |
| PUT | `/api/v1/asterisk/global-sip` |
| GET | `/api/v1/asterisk/health` |
| GET | `/api/v1/asterisk/settings` |
| PUT | `/api/v1/asterisk/settings` |
| POST | `/api/v1/asterisk/test` |
| GET | `/api/v1/asterisk/users` |
| POST | `/api/v1/asterisk/users` |
| DELETE | `/api/v1/asterisk/users/{id}` |
| GET | `/api/v1/asterisk/users/{id}` |
| POST | `/api/v1/asterisk/users/{id}/disable` |
| POST | `/api/v1/asterisk/users/{id}/enable` |
| POST | `/api/v1/asterisk/users/{id}/secret` |

## Data

Tables: `asterisk_global_sip`, `asterisk_manager_users`, `asterisk_settings`.

Migrations are YAML files in [`database/`](database/) (8 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `ari_captain.conf`
- `manager_captain.conf`
- `pjsip_transports_captain.conf`
- `rtp_captain.conf`

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Writes Asterisk configuration (`ConfigProvider`)
- Adds Captain Watch widgets (`WidgetProvider`)

## Requirements

- Depends on: [`core`](../core/)
- Permissions: `asterisk.health.read`, `asterisk.connection.read`, `asterisk.connection.write`, `asterisk.config.apply`, `asterisk.users.read`, `asterisk.users.write`, `asterisk.sip.read`, `asterisk.sip.write`
- Console: `captain asterisk:apply`, `captain asterisk:seed-ami`

## Layout

```
asterisk/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: ami, config, console, http, repository, service, widget
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Asterisk
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
