# Sounds

Module id: `sounds` · version 1.1.0

Prompts, announcements, answer greetings, call announcements (agent pick on the portal Phone page), and system phrase languages for an organization. Prompts are a WAV library, announcements play a prompt then route the call, answer greetings play a short message to the person who answers (outside or desk-to-desk) before the two sides are connected, administrators can mark a prompt **Let agents pick this** so portal Phone users can play it before connect, and the tenant default language picks which built-in phrases Asterisk uses.

## Good to know

- Uploads are converted with the system agent's `media.convert` verb.
- Announcements register as a destination type.
- APIs are served under `/api/v1/prompts`, `/api/v1/announcements`, `/api/v1/answer-greetings`, `/api/v1/portal/phone/announcements` and `/api/v1/sounds`.

## Answer greetings

When a desk places a call, the person who answers can hear a short prompt (for example a recording notice), then the conversation starts. Rules live on Sounds → Answer greetings. They are ordered; for each desk and each call type (outside vs other desks), the first matching rule wins. Audience is everyone or selected teams (the desk team is set on Extensions). Emergency routes never play a greeting. The greeting is not in the call recording file (MixMonitor starts at the bridge). Type to speech for prompts is `GET`/`POST /api/v1/prompts/tts`. After deploy, restart `captain-events` so the greeting alert consumer loads. A failed playback raises an in-app alert; saving a greeting or replacing a prompt it uses clears it. A successful play does not write notifications. The answered leg's billsec includes the message.

Prompts can be marked **Let agents pick this**. Portal Phone users then see **Play before connect** on the dial pad and may send `X-Captain-Greet` on the INVITE. That pick overrides the desk answer greeting for that call. Portal list and audio are `GET /api/v1/portal/phone/announcements` (no `sounds.*` permission). The admin stream URL is unchanged.

## Where it shows up

- Audio → Sounds at `/sounds` (organization view), needs `sounds.read`
- Pages: [`SoundsPage.tsx`](frontend/SoundsPage.tsx)

## HTTP API

Base path `/api/v1/sounds`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/sounds`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/answer-greetings` |
| POST | `/api/v1/answer-greetings` |
| PUT | `/api/v1/answer-greetings/order` |
| DELETE | `/api/v1/answer-greetings/{id}` |
| GET | `/api/v1/answer-greetings/{id}` |
| PATCH | `/api/v1/answer-greetings/{id}` |
| GET | `/api/v1/announcements` |
| POST | `/api/v1/announcements` |
| DELETE | `/api/v1/announcements/{id}` |
| PATCH | `/api/v1/announcements/{id}` |
| GET | `/api/v1/prompts` |
| POST | `/api/v1/prompts` |
| GET | `/api/v1/prompts/tts` |
| POST | `/api/v1/prompts/tts` |
| PATCH | `/api/v1/prompts/{id}/tts` |
| DELETE | `/api/v1/prompts/{id}` |
| GET | `/api/v1/prompts/{id}` |
| PATCH, POST | `/api/v1/prompts/{id}` |
| GET | `/api/v1/prompts/{id}/stream` |
| GET | `/api/v1/portal/phone/announcements` |
| GET | `/api/v1/portal/phone/announcements/{id}/audio` |
| GET | `/api/v1/sounds` |
| PUT, POST | `/api/v1/sounds/default-language` |

## Data

Tables: `announcements`, `answer_greetings`, `prompts`, `sounds_tenant_settings`.

Migrations are YAML files in [`database/`](database/) (6 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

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
