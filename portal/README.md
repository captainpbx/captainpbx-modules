# Portal

Module id: `portal` · version 1.1.0

The end-user portal: sign in with an organization-qualified login and see your own calls, voicemail, recordings, settings and the browser phone, with a Test audio button that checks the sound in both directions. Queue agents and supervisors also get their queue views here.

## Good to know

- The portal never shows another user's voicemail or recordings, whatever the role.
- Call history and voicemail come from the cdr and voicemail modules; this module owns no call data.
- Admins can hand off to a user's portal session from Extensions.
- Set `CAPTAIN_PORTAL_READONLY=1` on a public demo appliance to allow view and play only (no call, save, or delete). Only platform administrators can still make changes.

## Where it shows up

- Pages: [`PortalCallsPage.tsx`](frontend/PortalCallsPage.tsx), [`PortalHandoffPage.tsx`](frontend/PortalHandoffPage.tsx), [`PortalHomePage.tsx`](frontend/PortalHomePage.tsx), [`PortalLoginPage.tsx`](frontend/PortalLoginPage.tsx), [`PortalPhonePage.tsx`](frontend/PortalPhonePage.tsx), [`PortalQueuesPage.tsx`](frontend/PortalQueuesPage.tsx), [`PortalSettingsPage.tsx`](frontend/PortalSettingsPage.tsx), [`PortalVoicemailPage.tsx`](frontend/PortalVoicemailPage.tsx), [`PortalWallboardPage.tsx`](frontend/PortalWallboardPage.tsx)

## HTTP API

Base path `/api/v1/portal`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| GET | `/api/v1/portal/features` |
| PATCH | `/api/v1/portal/features` |
| POST | `/api/v1/portal/handoff` |
| GET | `/api/v1/portal/home` |
| POST | `/api/v1/portal/login` |
| POST | `/api/v1/portal/phone/session` |

## Data

Tables: `portal_handoff_tickets`.

Migrations are YAML files in [`database/`](database/) (1 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query.

## Requirements

- Depends on: [`auth`](../auth/), [`tenants`](../tenants/), [`users`](../users/), [`extensions`](../extensions/), [`cdr`](../cdr/), [`voicemail`](../voicemail/), [`webrtc`](../webrtc/)
- Permissions: `portal.read`
- Platform module: always installed and cannot be disabled.

## Layout

```
portal/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  database/          YAML migrations
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Portal
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
