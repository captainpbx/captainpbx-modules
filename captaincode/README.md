# Captain Code — Emergency Code Manager

CaptainPBX module. Emergency codes for hospitals, clinics, care homes, schools, factories, hotels and
other sites: staff dial a number, the
overhead speakers announce it, the right people are called, everyone's answer is recorded, and the
incident is reported in Captain Insights.

## What it does

- **Emergency codes**: name, short name (shown on phone screens), number to dial, priority, color,
  category, description. Start blank or from a ready-made set (hospital sets: US plain language, US
  colors, UK NHS, Australia, Canada; clinic or small site); everything stays editable.
- **How a code is called**: from any phone in the organization, optionally asking to confirm
  (confirm / cancel keys) and for the location (room number, then #). Calls can be limited to listed
  extensions or teams. When the same code is already active: new incident, join and announce again,
  or join quietly. From the web (**Call a code**) and the API too.
- **Who is alerted, all at once**:
  - *Overhead*: existing **Paging** page groups (Paging's own dialplan runs).
  - *Call-outs*: existing **Ring groups**, **extensions**, and outside/mobile numbers through the
    normal outbound routes. Whoever answers hears the announcement and presses 1 (responding),
    2 (cannot) or 9 (repeat). Unanswered calls are retried.
- **Announcement**: Captain AI text, a recording or an upload (shared audio editor), with
  `{code_name}`, `{location}`, `{department}`, `{organization_name}`. Repeats and the gap between them,
  alert tone, all-clear announcement. Captain AI audio is made when a code or location is saved,
  never during an emergency; without Captain AI, recordings and spoken digits are used.
- **Priority**: Emergency and Urgent codes skip the organization's concurrent-call limit.
- **Test before live**: new codes call only the test phone until every blocking check passes.
- **Incidents**: active board (refreshes every 5 s), responding / cannot / acknowledge, notes,
  change location, repeat announcement, retry a failed alert, **All clear**, **False alarm**.
  Incidents are never deleted.
- **Responses from any channel** through one service (desk phone, mobile, admin portal, user portal,
  API; app and SMS can be added as channels): duplicates count once, answers after closing are kept
  as late.
- **User portal**: a banner for each active emergency that alerts the person, with Responding /
  Cannot.
- **Captain Code Reports** (Captain Insights): filters, figures (response figures only when there is
  response data), by code / hour / location / channel, incident timeline, CSV / JSON / PDF, print.
- **Alert Center**: new incident (critical), problems (page failed, nobody answered), incidents left
  open; optional email.

## Reliability

Everything needed to call a code is in the generated dialplan, so codes work by phone even when the
web app, database, Redis or the event service is down. The activation is written to Asterisk's own
database (AstDB `CC/{tenant}`) before anything starts, key presses too (`CCR/{tenant}`); the
`captaincode-watch` job (every minute) records anything the event service missed, with the original
time. Every leg of an incident shares one linked call id, so Call Analytics shows the whole incident.

## Safety statement

Captain Code helps staff call for help. It is **not** a fire alarm or mass-notification system under
NFPA 72, not a nurse call system, and not a replacement for either. It depends on the phone system,
network, speakers and phones being available. Organizations must keep their own emergency procedures,
test codes regularly, and must not rely on Captain Code as the only way to raise an alarm. No patient
details are stored or spoken; use locations only.

## Layout

| Path | What |
| --- | --- |
| `backend/config/CodeDialplan.php` | Generated dialplan (contexts `cc-{tenant}-*`) |
| `backend/config/CaptainCodeDialplanProvider.php` | Writes it; makes the numbers dialable (Core `InternalDialInclude`) |
| `backend/config/CaptainCodeHooks.php` | Reserves code numbers (Core `DialNumberReservation`); audit skip list |
| `backend/service/CodeService.php` | Codes, targets, allowed callers, readiness |
| `backend/service/IncidentService.php` | Incidents, actions, responses, timeline, journal replay |
| `backend/service/CodeTelephony.php` | Web activation, repeat, retry, stop, all clear (AMI) |
| `backend/service/CodeAudio.php` | Announcement audio |
| `backend/service/ReportService.php` | Reports, CSV/JSON/PDF |
| `backend/events/CaptainCodeEventConsumer.php` | `app.captaincode.*` events (Core `CaptainApp` user event) |
| `frontend/CaptainCodePage.tsx`, `ReportsPage.tsx`, `PortalBanner.tsx` | Screens (admin, Insights, user portal) |
| `tests/CaptainCodeTest.php` | PHPUnit |

## Build, test, install (development checkout)

```bash
cd ../../captaincore/frontend && npx vite build                      # screens are part of the app build
cd .. && sudo -u captain ./vendor/bin/phpunit --testsuite CaptainCode
sudo -u captain bin/captain modules:install captaincode
sudo -u captain bin/captain asterisk:apply
```

## API

See `docs/openapi.yaml`. Prefix `/api/v1/captaincode`. Permissions: `captaincode.read`,
`captaincode.write`, `captaincode.respond`, `captaincode.activate`.
