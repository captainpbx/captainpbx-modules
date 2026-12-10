# Captain Remind

Module id: `captainremind` · version 1.1.0

Automated reminder calls with keypad replies. A business loads what it wants to remind people about (an appointment, a payment, a delivery slot, a shift, a daily check-in), and Captain Remind calls each person at the right time. They press a key to confirm, cancel, ask for a change or talk to someone. Anything that needs a person lands on the Today worklist, and Reminder Analytics in Insights shows reach, confirmations and the success rate.

## Good to know

- **Test before live**: new reminder types start in testing. Reminders can be added, but nobody is called until an admin opens **Test & go live**, checks the readiness list (voice, outbound route, caller ID, calling hours, transfer destinations, Sync & Apply), places a real test call that shows each step (dialled, answered, keys, result, call record), and presses **Go live**. **Back to testing** stops calls again.
- **Reminder types** hold the message, the keys, the call schedule, the outcomes and the calling rules. New types start from one of the industry templates in [`templates/`](templates/) (hospital, dental, pharmacy, veterinary, care, finance, insurance, education, field service, automotive, salon, legal, real estate, hospitality, public services, utilities, staffing, logistics). A template is a JSON file; adding an industry means adding a file.
- **Keys** can record an answer, ask for a call back (adds the reminder to Today), put the caller through to any destination (queue, ring group, extension, IVR) or repeat the message. Cancelling can require a second press.
- **Outcomes** (attended, paid, completed…) are recorded after the due time, on Today, through the API or in bulk. One outcome per type counts as success.
- **Every spoken part is one audio slot**: the message, and what plays after each key (plus, under Advanced, the voicemail message, "no key pressed" and the identity question). A slot is read by Captain AI from its text by default, with each person's details filled in. "Record or upload instead" opens one dialog with **Captain AI**, **Record** and **Upload** tabs and a list of saved recordings (Sounds → Prompts); a chosen recording plays instead of the text. A recorded message can be followed by the due date and time in the phone system's voice. Readiness lists any part that cannot be played (missing recording, or text while Captain AI is not set up).
- **Speech** comes from Captain AI (`SpeechSynthesizer` port; Deepgram Aura voices with the key already set up for transcription). Clips are rendered before the call and cached by text and voice, so only the personal sentence is new for each person. Without Captain AI the reminder waits on Today as "Voice not ready".
- **Calling rules** are enforced for every call: calling hours in the recipient's time zone (never before 08:00 or after 21:00), a daily per-number limit, an opt-out list (the stop key adds the number), optional consent, international numbers blocked unless allowed, and pacing (calls at once and calls per minute). Caller ID can only be one of the organization's own numbers.
- **Identity check** (optional): "press 1 if you are Jane" or a few digits they know, before any details are spoken.
- **Recurring reminders** and **escalation**: a daily check-in can call an emergency contact and email staff when the person asks for help or cannot be reached.
- **Alert center**: cancellations, change requests, help requests and people who could not be reached raise an alert for the organization in the header bell and Captain Watch (and an email when an alert address is set). Marking the reminder handled clears it. The module also raises one alert while speech is unavailable and one while Asterisk refuses calls; both clear on their own.
- **Each organization has its own settings**: business name, caller ID, calling hours, limits, opt-out list, voice and retention. Types, reminders and call logs never cross organizations.
- **Call records**: every leg carries the organization's account code and shares one linkedid, so a reminder call is one row in Call Analytics with the full cradle-to-grave timeline. The source shows the caller ID number, or `remind` when none is set. The reminder timeline stores the same linkedid.
- **Recording** follows your existing configuration: calls to phone numbers go through the outbound route's recording setting, calls to extensions through the extension's. Captain Remind adds no recording rules of its own.

### How a call works

The calling engine lives in [`backend/engine/`](backend/engine/) and is reached only through the ports in `engine/port/`, so it can become its own module later. A unit test checks that nothing in `engine/` uses reminder code.

1. The scheduler job `captainremind-tick` runs every minute and keeps working for most of it. Due calls pass the calling rules and are queued in `outreach_attempts`.
2. The engine originates `Local/s@captain-outreach-call` with the call details as inherited channel variables. That context dials through the organization's outbound routes and runs `captain-outreach-script` on the answered leg: answering machine check, identity check, message and keys.
3. Progress comes back as `UserEvent(CaptainOutreach, …)`, which captain-events turns into `outreach.*` domain events. The engine records the result and the reminder code decides what it means (reply, retry, worklist, escalation).
4. Attempts that never report back are closed by the same job.

## Where it shows up

- Engage → Captain Remind at `/captain-remind` (organization view), needs `captainremind.read`
- Insights → Reminder Analytics at `/reminder-analytics` (organization view), needs `captainremind.read`
- Pages: [`CaptainRemindPage.tsx`](frontend/CaptainRemindPage.tsx), [`ReminderAnalyticsPage.tsx`](frontend/ReminderAnalyticsPage.tsx); test flow in [`TestPanel.tsx`](frontend/TestPanel.tsx)

Permissions: `captainremind.read` (view), `captainremind.write` (add, import, edit reminders), `captainremind.worklist` (record outcomes, mark handled, notes), `captainremind.admin` (types, settings, opt-out removals, test calls). Front-desk staff only need `captainremind.read` and `captainremind.worklist`.

## HTTP API

Base path `/api/v1/captainremind`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token. Full description in [`docs/openapi.yaml`](docs/openapi.yaml).

| Method | Path |
| --- | --- |
| GET | `/api/v1/captainremind/overview` |
| GET | `/api/v1/captainremind/options` |
| GET, PUT | `/api/v1/captainremind/settings` |
| GET | `/api/v1/captainremind/templates` |
| GET, POST | `/api/v1/captainremind/types` |
| GET, PATCH, DELETE | `/api/v1/captainremind/types/{id}` |
| POST | `/api/v1/captainremind/types/preview` |
| POST | `/api/v1/captainremind/types/test-call` |
| GET | `/api/v1/captainremind/types/{id}/readiness` |
| POST | `/api/v1/captainremind/types/{id}/live` |
| GET | `/api/v1/captainremind/types/test-call/{id}` |
| GET | `/api/v1/captainremind/speech/{hash}` |
| GET, POST | `/api/v1/captainremind/reminders` |
| POST | `/api/v1/captainremind/reminders/batch` |
| PUT | `/api/v1/captainremind/reminders/by/{source}/{externalId}` |
| POST | `/api/v1/captainremind/reminders/outcomes` |
| GET, PATCH, DELETE | `/api/v1/captainremind/reminders/{id}` |
| POST | `/api/v1/captainremind/reminders/{id}/outcome` |
| POST | `/api/v1/captainremind/reminders/{id}/handled` |
| POST | `/api/v1/captainremind/reminders/{id}/note` |
| POST | `/api/v1/captainremind/reminders/{id}/pause` |
| POST | `/api/v1/captainremind/import` |
| GET, POST | `/api/v1/captainremind/suppressions` |
| DELETE | `/api/v1/captainremind/suppressions/{number}` |
| GET | `/api/v1/captainremind/analytics` |

Example: create or update a reminder from your booking system. Sending the same `source` and id again updates it.

```bash
curl -X PUT https://pbx.example.com/api/v1/captainremind/reminders/by/crm/BK-1042 \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"type_id":"01J…","contact_name":"Jane Doe","phones":["07700900123"],
       "due_at":"2026-12-02 09:30","timezone":"Europe/London",
       "variables":{"provider":"Dr Patel","location":"Main Street"}}'
```

## Data

Tables: `outreach_attempts`, `outreach_speech_cache`, `outreach_suppressions` (engine), `captainremind_settings`, `captainremind_types`, `captainremind_reminders`, `captainremind_touches`.

Migrations are YAML files in [`database/`](database/) (2 so far), applied in order by `captain db migrate`. Tenant tables carry `tenant_id` and Core adds the tenant filter to every query. Opening settings creates the default row only while the organization still exists. The tick and purge jobs skip an organization that has been deleted. Reminders and call logs are deleted after the organization's retention period (90 days by default) by the `captainremind-purge` job.

## Asterisk configuration

Written on Sync & Apply to `/var/lib/captainpbx/asterisk/extensions_captain.conf`:

- `captain-outreach-call`, `captain-outreach-script`, `captain-outreach-hold`: shared, not included anywhere, so phones cannot dial into them
- `tenant-{slug}-remind-dest`: where "talk to us" keys send the caller

Answering machine detection uses `app_amd`. Never edit these files or `/etc/asterisk` by hand. Change the provider code, then run Apply.

## Hooks into Captain Core

- Adds dialplan contexts (`DialplanProvider`)
- Consumes domain events from Asterisk ingest (`DomainEventConsumer`)
- Registers scheduled jobs (`JobTypeProvider`, `JobHandler`)
- Contributes its data to Captain Vault backups (`DataPackContributor`)
- Raises alerts in the alert center (`NotificationCenter`)
- Uses Core ports: `AmiClient::originateDialplan`, `SpeechSynthesizer`, `Mailer`, `DestinationRegistry`

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`outbound`](../outbound/), [`sounds`](../sounds/)
- Spoken messages need [`captainai`](../captainai/) with a Deepgram vendor and the organization enabled
- Permissions: `captainremind.read`, `captainremind.write`, `captainremind.worklist`, `captainremind.admin`

## Layout

```
captainremind/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/
    config/          dialplan for "talk to us" transfers
    console/         captain:captainremind:test-call
    datapack/        Captain Vault backup
    engine/          calling engine: ports, pacing, calling rules, dialplan, events, speech cache
    http/            REST controller
    jobs/            captainremind-tick and captainremind-purge
    service/         reminder types, templates, planner, results, worklist, import, analytics
  templates/         industry templates (JSON)
  frontend/          React pages and styles
  database/          YAML migrations
  docs/              OpenAPI
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
  tests/             automated tests
```

## Support command

Place a test call with example details and watch it finish, without the web UI:

```bash
sudo -u captain /usr/src/captaincore/bin/captain captain:captainremind:test-call <org-slug> 1001
sudo -u captain /usr/src/captaincore/bin/captain captain:captainremind:test-call <org-slug> 07700900123 --pstn
```

## Tests

Run from a `captaincore` checkout next to this repository, as the `captain` user:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite CaptainRemind
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
