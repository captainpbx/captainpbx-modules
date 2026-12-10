# Voicemail

Module id: `voicemail` · version 1.1.0

Voicemail: mailboxes, PINs, greetings, voicemail-to-email and message waiting lights, plus a tenant-wide report for administrators. Voicemail is switched on per extension.

## Good to know

- Generates `voicemail_captain.conf` and the MWI dialplan hooks.
- Greetings are published through the system agent so Asterisk can read them.
- New extensions start with voicemail off.
- The portal shows only the signed-in user's own mailbox.

## Where it shows up

- Media → Voicemail at `/voicemail` (organization view), needs `voicemail.messages.read`
- Pages: [`VoicemailPage.tsx`](frontend/VoicemailPage.tsx)

## HTTP API

Base path `/api/v1/voicemail`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.
The full contract is in [`docs/openapi.yaml`](docs/openapi.yaml), and a running appliance serves it at `/api/docs/voicemail`.

| Method | Path |
| --- | --- |
| GET | `/api/v1/voicemail/export` |
| GET | `/api/v1/voicemail/mailbox/greetings` |
| POST | `/api/v1/voicemail/mailbox/greetings` |
| DELETE | `/api/v1/voicemail/mailbox/greetings/{slot}` |
| POST | `/api/v1/voicemail/mailbox/greetings/{slot}` |
| GET | `/api/v1/voicemail/mailbox/greetings/{slot}/audio` |
| GET | `/api/v1/voicemail/mailboxes` |
| POST | `/api/v1/voicemail/mailboxes` |
| GET | `/api/v1/voicemail/mailboxes/{id}` |
| PATCH | `/api/v1/voicemail/mailboxes/{id}` |
| POST | `/api/v1/voicemail/mailboxes/{id}/disable` |
| GET | `/api/v1/voicemail/mailboxes/{id}/greetings` |
| POST | `/api/v1/voicemail/mailboxes/{id}/greetings` |
| DELETE | `/api/v1/voicemail/mailboxes/{id}/greetings/{slot}` |
| POST | `/api/v1/voicemail/mailboxes/{id}/greetings/{slot}` |
| GET | `/api/v1/voicemail/mailboxes/{id}/greetings/{slot}/audio` |
| DELETE | `/api/v1/voicemail/messages` |
| GET | `/api/v1/voicemail/messages` |
| POST | `/api/v1/voicemail/messages/ingest` |
| POST | `/api/v1/voicemail/messages/move` |
| POST | `/api/v1/voicemail/messages/read` |
| POST | `/api/v1/voicemail/messages/unread` |
| DELETE | `/api/v1/voicemail/messages/{id}` |
| GET | `/api/v1/voicemail/messages/{id}` |
| POST | `/api/v1/voicemail/messages/{id}/archive` |
| GET | `/api/v1/voicemail/messages/{id}/audio` |
| POST | `/api/v1/voicemail/messages/{id}/email-retry` |
| POST | `/api/v1/voicemail/messages/{id}/move` |
| POST | `/api/v1/voicemail/messages/{id}/read` |
| POST | `/api/v1/voicemail/messages/{id}/unarchive` |
| POST | `/api/v1/voicemail/messages/{id}/unread` |
| GET | `/api/v1/voicemail/report` |
| GET | `/api/v1/voicemail/settings` |
| PUT | `/api/v1/voicemail/settings` |
| GET | `/api/v1/voicemail/summary` |
| GET | `/api/v1/voicemail/templates` |
| PUT | `/api/v1/voicemail/templates` |
| POST | `/api/v1/voicemail/templates/preview` |
| GET | `/api/v1/voicemail/usage` |

## Data

Tables: `vm_email_templates`, `vm_greetings`, `vm_mailboxes`, `vm_messages`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. `vm_mailboxes.max_storage_bytes` and `vm_mailboxes.bytes_used` are bigints so a large mailbox cap and its used bytes fit. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `voicemail_captain.conf`
- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Implements Core `ImportTarget` kind `vm_mailbox` (`touchApply=false`)
- Writes Asterisk configuration (`ConfigProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes feature codes (`FeatureCodeProvider`)
- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`extensions`](../extensions/), [`asterisk`](../asterisk/)
- Permissions: `voicemail.messages.read`, `voicemail.messages.write`, `voicemail.mailboxes.read`, `voicemail.mailboxes.write`, `voicemail.templates.read`, `voicemail.templates.write`, `voicemail.admin`

## Layout

```
voicemail/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: config, datapack, events, http, importing, jobs, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  docs/openapi.yaml  API contract
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Voicemail
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
