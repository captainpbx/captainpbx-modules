# Captain AI

Module id: `captainai` · version 0.1.1

Captain AI adds transcription, sentiment and summaries on top of call recordings and voicemail. A platform administrator connects one or more speech-to-text or language model providers and sets usage caps; each organization then decides what to enable.

## Good to know

- Providers are drivers. Credentials are encrypted with Core's `SecretBox`.
- Work runs as background jobs, never inside a web request.
- Per-tenant usage caps stop new jobs once the limit is reached.
- Transcripts are stored per recording or voicemail and shown in the transcript panel.

## Where it shows up

- System → Captain AI at `/captain-ai`, needs `captainai.platform`
- Captain AI → Activity at `/captain-ai-tenant` (organization view), needs `captainai.read`
- Pages: [`CaptainAiPlatformPage.tsx`](frontend/CaptainAiPlatformPage.tsx), [`CaptainAiTenantPage.tsx`](frontend/CaptainAiTenantPage.tsx)

## HTTP API

Base path `/api/v1/captainai`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/captainai/platform/entitlements` |
| PUT | `/api/v1/captainai/platform/entitlements/{tenantId}` |
| GET | `/api/v1/captainai/platform/overview` |
| GET | `/api/v1/captainai/platform/vendors` |
| POST | `/api/v1/captainai/platform/vendors` |
| DELETE | `/api/v1/captainai/platform/vendors/{id}` |
| PATCH | `/api/v1/captainai/platform/vendors/{id}` |
| DELETE | `/api/v1/captainai/tenant/conversations` |
| GET | `/api/v1/captainai/tenant/conversations` |
| GET | `/api/v1/captainai/tenant/conversations/{id}` |
| GET | `/api/v1/captainai/tenant/conversations/{id}/transcript.json` |
| GET | `/api/v1/captainai/tenant/conversations/{id}/transcript.pdf` |
| GET | `/api/v1/captainai/tenant/insights/templates` |
| GET | `/api/v1/captainai/tenant/insights/{template}` |
| GET | `/api/v1/captainai/tenant/people` |
| PUT | `/api/v1/captainai/tenant/people/bulk` |
| PUT | `/api/v1/captainai/tenant/people/{userId}` |
| PUT | `/api/v1/captainai/tenant/settings` |
| GET | `/api/v1/captainai/tenant/status` |
| GET | `/api/v1/captainai/transcript` |

## Data

Tables: `captainai_conversations`, `captainai_jobs`, `captainai_tenant_entitlements`, `captainai_tenant_settings`, `captainai_usage_by_user`, `captainai_usage_ledger`, `captainai_user_policies`, `captainai_vendors`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)

## Requirements

- Depends on: [`core`](../core/), [`tenants`](../tenants/), [`users`](../users/)
- Permissions: `captainai.read`, `captainai.write`, `captainai.platform`

## Layout

```
captainai/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, jobs, service, transcript, transcription
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (en)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CaptainAi
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
