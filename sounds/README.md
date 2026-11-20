# Sounds

Module id: `sounds` · version 0.2.1

Prompts, announcements and system phrase languages for an organization. Prompts are a WAV library, announcements play a prompt then route the call, and the tenant default language picks which built-in phrases Asterisk uses.

## Good to know

- Uploads are converted with the system agent's `media.convert` verb.
- Announcements register as a destination type.
- APIs are served under `/api/v1/prompts`, `/api/v1/announcements` and `/api/v1/sounds`.

## Where it shows up

- Audio → Sounds at `/sounds` (organization view), needs `sounds.read`
- Pages: [`SoundsPage.tsx`](frontend/SoundsPage.tsx)

## HTTP API

Base path `/api/v1/sounds`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/sounds`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/announcements` |
| POST | `/api/v1/announcements` |
| DELETE | `/api/v1/announcements/{id}` |
| PATCH | `/api/v1/announcements/{id}` |
| GET | `/api/v1/prompts` |
| POST | `/api/v1/prompts` |
| DELETE | `/api/v1/prompts/{id}` |
| GET | `/api/v1/prompts/{id}` |
| PATCH, POST | `/api/v1/prompts/{id}` |
| GET | `/api/v1/prompts/{id}/stream` |
| GET | `/api/v1/sounds` |
| PUT, POST | `/api/v1/sounds/default-language` |

## Data

Tables: `announcements`, `prompts`, `sounds_tenant_settings`.

Migrations are YAML files in [`database/`](database/) (3 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Registers destination types for the destination picker (`DestinationCategoryProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`core`](../core/)
- Permissions: `sounds.read`, `sounds.write`, `sounds.admin`, `prompts.read`, `prompts.write`, `prompts.admin`, `announcements.read`, `announcements.write`

## Layout

```
sounds/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: config, datapack, destination, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Sounds
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
