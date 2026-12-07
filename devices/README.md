# Devices

Module id: `devices` · version 1.1.0

SIP endpoints that register to an extension: desk phones, the browser phone, mobile apps. An extension can have zero or more devices; the Extensions page creates the first one automatically, and the API allows more.

## Good to know

- Generates the phone side of `pjsip_captain.conf` (endpoint, AOR, auth) and the internal dial, BLF hint and presence dialplan.
- NAT options (`rewrite_contact`, `force_rport`, `rtp_symmetric`, `direct_media`) are always written explicitly as yes or no.
- WebRTC devices always use `rewrite_contact=yes`, `direct_media=no`, and `rtp_keepalive=1` (so ICE stays up while an answer greeting plays on the other side). The internal guard may read `X-Captain-Greet` after greet-pick so a portal Phone agent pick can override the compiled greeting for that call.
- Pickup groups come from the owning extension.

## Where it shows up

- Pages: [`DevicesPage.tsx`](frontend/DevicesPage.tsx)

## HTTP API

Base path `/api/v1/devices`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/devices`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/devices` |
| POST | `/api/v1/devices` |
| DELETE | `/api/v1/devices/{id}` |
| GET | `/api/v1/devices/{id}` |
| POST | `/api/v1/devices/{id}/secret` |

## Data

Tables: `devices_devices`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `pjsip_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Implements Core `ImportTarget` kind `device` (`touchApply=false`)
- Writes Asterisk configuration (`ConfigProvider`)
- Adds dialplan contexts (`DialplanProvider`)

## Requirements

- Depends on: [`extensions`](../extensions/), [`asterisk`](../asterisk/)
- Permissions: `devices.read`, `devices.write`, `devices.secret.rotate`

## Layout

```
devices/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: config, http, importing, repository, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Devices
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
