# Calling Policy

Module id: `callingpolicy` · version 1.1.0

Calling Policy decides who may call whom and which outside lines they may use. Policies cover internal peers, outbound routes, destinations, feature codes, PIN and account codes, and time windows, and a usage report shows what was allowed or blocked.

## Good to know

- Policies attach to extensions or teams; the dialplan checks them before a call leaves `from-internal`.
- PIN and account-code prompts are generated into the dialplan and the result is recorded for reporting.
- The usage report lives under Insights.

## Where it shows up

- Voice → Calling Policy at `/calling-policy` (organization view), needs `callingpolicy.read`
- Insights → Calling Policy Analytics at `/calling-policy-analytics` (organization view), needs `callingpolicy.reports.read`
- Pages: [`CallingPolicyPage.tsx`](frontend/CallingPolicyPage.tsx), [`CallingPolicyUsagePage.tsx`](frontend/CallingPolicyUsagePage.tsx)

## HTTP API

Base path `/api/v1/calling-policy`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/calling-policy` |
| POST | `/api/v1/calling-policy` |
| GET | `/api/v1/calling-policy-analytics` |
| GET | `/api/v1/calling-policy-analytics/export` |
| POST | `/api/v1/calling-policy/account-lists` |
| DELETE | `/api/v1/calling-policy/account-lists/{id}` |
| PATCH | `/api/v1/calling-policy/account-lists/{id}` |
| POST | `/api/v1/calling-policy/assign/extension/{id}` |
| POST | `/api/v1/calling-policy/assign/team/{id}` |
| POST | `/api/v1/calling-policy/from-starter` |
| GET | `/api/v1/calling-policy/options` |
| POST | `/api/v1/calling-policy/pin-lists` |
| DELETE | `/api/v1/calling-policy/pin-lists/{id}` |
| PATCH | `/api/v1/calling-policy/pin-lists/{id}` |
| GET | `/api/v1/calling-policy/usage` |
| GET | `/api/v1/calling-policy/usage/export` |
| DELETE | `/api/v1/calling-policy/{id}` |
| GET | `/api/v1/calling-policy/{id}` |
| PATCH | `/api/v1/calling-policy/{id}` |
| POST | `/api/v1/calling-policy/{id}/members` |

## Data

Tables: `calling_account_code_lists`, `calling_account_codes`, `calling_pin_list_pins`, `calling_pin_lists`, `calling_policies`, `calling_policy_account_code_routes`, `calling_policy_closed_outbound_routes`, `calling_policy_destinations`, `calling_policy_events`, `calling_policy_features`, `calling_policy_internal_peers`, `calling_policy_outbound_routes`, `calling_policy_pattern_denies`, `calling_policy_pin_routes`.

Migrations are YAML files in [`database/`](database/) (4 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/`:

- `extensions_captain.conf` (dialplan contexts)

Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Contributes Captain Bulk import/export sheets (`BulkSheetProvider`)
- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`outbound`](../outbound/), [`groups`](../groups/)
- Permissions: `callingpolicy.read`, `callingpolicy.write`, `callingpolicy.reports.read`, `callingpolicy.reports.export`

## Layout

```
callingpolicy/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: bulk, config, datapack, events, http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (en)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CallingPolicy
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
