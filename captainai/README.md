# Captain AI

Module id: `captainai` · version 1.1.0

Captain AI adds transcription, sentiment and summaries on top of call recordings and voicemail. A platform administrator connects one or more speech-to-text or language model providers and sets usage caps; each organization then decides what to enable.

## Good to know

- Providers are drivers. Credentials are encrypted with Core's `SecretBox`.
- Each provider says what it can do: transcribe, speak, or run voice agents. Text to speech (Captain Remind, Captain Code, Sounds prompts) uses the default provider when it can speak, else the first that can. Voices come from that provider; a saved voice it does not have becomes one of the same language. Voice agents use a provider that can run them. Summaries and sentiment are left out when a provider or language does not give them.
- The raw provider answer is kept beside each transcript as `{uuid}.{driver}.json` and removed with it.
- Work runs as background jobs, never inside a web request.
- Every vendor request is saved once as a usage record: who, what, vendor, amount and result. Prices and cost are left to the vendor's own billing.
- Transcription and voice agents have separate monthly minutes, per organization and for the whole platform. Used and waiting minutes are counted from the database. A platform limit always stops new work of that kind; an organization limit can be set to only raise an alert.
- Text to speech is recorded in characters and does not use the minutes.
- When nobody answers a transfer, the agent comes back to the caller, knows what was said and offers another way. When the agent is slow, fails or is at a limit, a person takes over. Callers always hear a sentence before a call ends.
- Every call to an agent is in the report: each step with its time, how it ended, and whether the caller reached a person, voicemail or nobody.
- Voice agents can remember callers: notes from earlier calls are given to the agent when the same number calls again. Staff can edit, switch off or forget a caller.
- Every agent call is graded: reply time, audio and phone line quality are shown in the analysis and in the call record.
- Transcripts are stored per recording or voicemail and shown in the transcript panel.

## Where it shows up

- System → Captain AI at `/captain-ai`, needs `captainai.platform`
- Captain AI → Transcription at `/captain-ai-tenant` (organization view), needs `captainai.read`
- Captain AI → Voice agents at `/captain-ai-agents` (organization view), needs `captainai.read`
- Pages: [`CaptainAiPlatformPage.tsx`](frontend/CaptainAiPlatformPage.tsx), [`CaptainAiTenantPage.tsx`](frontend/CaptainAiTenantPage.tsx), [`CaptainAiAgentsPage.tsx`](frontend/CaptainAiAgentsPage.tsx)

## HTTP API

Base path `/api/v1/captainai`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| PUT | `/api/v1/captainai/platform/limits` |
| PUT | `/api/v1/captainai/platform/entitlements/{tenantId}` |
| GET | `/api/v1/captainai/platform/overview` |
| GET | `/api/v1/captainai/platform/vendors` |
| POST | `/api/v1/captainai/platform/vendors` |
| GET | `/api/v1/captainai/platform/usage` |
| GET | `/api/v1/captainai/platform/usage.csv` |
| DELETE | `/api/v1/captainai/platform/vendors/{id}` |
| PATCH | `/api/v1/captainai/platform/vendors/{id}` |
| GET | `/api/v1/captainai/tenant/usage` |
| GET | `/api/v1/captainai/tenant/usage.csv` |
| DELETE | `/api/v1/captainai/tenant/conversations` |
| GET | `/api/v1/captainai/tenant/conversations` |
| GET | `/api/v1/captainai/tenant/conversations/{id}` |
| GET | `/api/v1/captainai/tenant/conversations/{id}/transcript.json` |
| GET | `/api/v1/captainai/tenant/conversations/{id}/transcript.pdf` |
| GET | `/api/v1/captainai/tenant/transcripts` |
| GET | `/api/v1/captainai/tenant/transcripts/report` |
| GET | `/api/v1/captainai/tenant/people` |
| PUT | `/api/v1/captainai/tenant/people/bulk` |
| PUT | `/api/v1/captainai/tenant/people/{userId}` |
| PUT | `/api/v1/captainai/tenant/settings` |
| GET | `/api/v1/captainai/tenant/status` |
| GET | `/api/v1/captainai/tenant/agents/calls/{id}` |
| GET | `/api/v1/captainai/tenant/callers` |
| PUT | `/api/v1/captainai/tenant/callers/settings` |
| GET, PUT, DELETE | `/api/v1/captainai/tenant/callers/{id}` |
| POST | `/api/v1/captainai/platform/vendors/{id}/test` |
| GET, POST | `/api/v1/captainai/tenant/agents/{id}/test` |
| GET | `/api/v1/captainai/transcript` |

## Data

Tables: `captainai_callers`, `captainai_conversations`, `captainai_jobs`, `captainai_platform_settings`, `captainai_tenant_entitlements`, `captainai_tenant_settings`, `captainai_usage_by_user`, `captainai_usage_ledger`, `captainai_user_policies`, `captainai_vendors`.

Migrations are YAML and PHP files in [`database/`](database/) (13 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Hooks into Captain Core

- Runs background jobs (`JobHandler`)
- Declares background job types (`JobTypeProvider`)

- Voice agents: the same short steps to add or edit an agent, caller protection settings, test calls, safe call handling, call summaries, and the `ai_agent` destination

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
