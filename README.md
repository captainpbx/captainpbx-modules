# CaptainPBX modules

The product features of [CaptainPBX](https://www.captainpbx.com), an open source PBX for Debian 13 and Asterisk 22. Each directory here is one module: its own backend, admin pages, database migrations, translations, API contract and tests.

The modules run on [Captain Core](https://github.com/captainpbx/captaincore), which provides the framework (Symfony, dependency injection, tenancy, auth, jobs, events, the Asterisk config compiler and the React shell). Modules never touch the host directly. They save tenant-scoped records, describe the Asterisk configuration they need, and ask the root system agent for anything that needs privileges.

## Modules

| Module | Id | What it does |
| --- | --- | --- |
| [API Tokens](apitokens/) | `apitokens` | Developer API credentials for an organization. |
| [Asterisk](asterisk/) | `asterisk` | The only module that talks to Asterisk directly. |
| [Captain Audit](audit/) | `audit` | A record of who did what in the admin UI: creates, updates, deletes, sign-ins and sign-outs. |
| [Captain Auth](auth/) | `auth` | Captain Auth: sign-in for the admin UI and the user portal. |
| [Captain Bulk](bulk/) | `bulk` | Captain Bulk: import and export configuration as spreadsheets. |
| [Captain Import](captainimport/) | `captainimport` | Bring a previous phone system into one organization through an approval wizard. |
| [Business Hours](businesshours/) | `businesshours` | Opening hours for an organization. |
| [Calling Policy](callingpolicy/) | `callingpolicy` | Calling Policy decides who may call whom and which outside lines they may use. |
| [Captain AI](captainai/) | `captainai` | Captain AI adds transcription, sentiment and summaries on top of call recordings and voicemail. |
| [Captain Shield](captainshield/) | `captainshield` | Captain Shield is the host firewall. |
| [Captain Bridge](captainsystem/) | `captainsystem` | Captain Bridge is the admin home for host settings that need root: timezone, language, IPv4 (DHCP or static), hostname and SMTP relay. |
| [Call Analytics](cdr/) | `cdr` | Call Analytics: tenant-aware call records and reports. |
| [Captain Trust](certs/) | `certs` | Captain Trust manages the appliance TLS certificate. |
| [Conferences](conferences/) | `conferences` | Conference rooms on Asterisk ConfBridge. |
| [Core](core/) | `core` | The first module that boots. |
| [Developer Events](developer-events/) | `developer-events` | Planned webhook and event-stream subscriptions for integrations. |
| [Devices](devices/) | `devices` | SIP endpoints that register to an extension: desk phones, the browser phone, mobile apps. |
| [Directory](directory/) | `directory` | The contact directory: staff from Extensions, outside contacts, shared lists and personal favorites, with live presence. |
| [EndpointWatch](endpointwatch/) | `endpointwatch` | Registration monitoring for an organization's phones and trunks: who is registered, round-trip time, flapping, and location by ASN, with configurable alerts. |
| [Extensions](extensions/) | `extensions` | Extensions are the telephony identity of a person or seat. |
| [Feature Codes](featurecodes/) | `featurecodes` | Per-tenant feature codes: star codes for voicemail, DND, forwarding, pickup, parking and so on, plus the in-call transfer keys. |
| [Teams](groups/) | `groups` | Teams inside an organization. |
| [Inbound routes](inbound/) | `inbound` | Inbound routes match a DID and optionally a caller ID and send the call to a destination: an extension, IVR, queue, ring group, business-hours profile and so on. |
| [IVR](ivr/) | `ivr` | Interactive voice menus with a visual call-flow builder. |
| [Logs](logs/) | `logs` | A system log viewer for platform administrators: Asterisk, web server, jobs and database logs, read through the system agent. |
| [Music on Hold](moh/) | `moh` | Music on hold classes for an organization. |
| [Onboarding](onboarding/) | `onboarding` | The first-login setup wizard for platform administrators. |
| [Outbound routes](outbound/) | `outbound` | Outbound routes: ordered dial patterns that rewrite the number and try a sequence of trunks with failover, plus the caller ID policy for each route. |
| [Paging](paging/) | `paging` | Page groups and intercom. |
| [Parking](parking/) | `parking` | Call parking lots and slots. |
| [Portal](portal/) | `portal` | The end-user portal: sign in with an organization-qualified login and see your own calls, voicemail, recordings, settings and the browser phone. |
| [Queue Command Center](queuecommand/) | `queuecommand` | The live queue desk and wallboard. |
| [Queue Analytics](queuereports/) | `queuereports` | Queue Analytics: service level, abandon rate, agent performance and trends from the fact tables written by the queues module. |
| [Queue](queues/) | `queues` | Call queues on Asterisk `app_queue`: strategies, static and dynamic agents, announcements, and the destinations a call takes when it cannot wait. |
| [Call recordings](recordings/) | `recordings` | Call recordings: a report with summary charts, filters and playback, archive settings, and own-only playback in the portal. |
| [Captain Remind](captainremind/) | `captainremind` | Automated reminder calls with keypad replies (confirm, cancel, change, talk to us), industry templates, a staff worklist and Reminder Analytics. |
| [Ring groups](ringgroups/) | `ringgroups` | Ring several extensions at once or in turn (ring all, hunt, memory hunt), with optional recording, music on hold, Alert-Info and an announcement, then route somewhere else on no answer. |
| [Settings](settings/) | `settings` | Platform branding and database retention, plus the maintenance page. |
| [Sounds](sounds/) | `sounds` | Prompts, announcements and system phrase languages for an organization. |
| [System](system/) | `system` | System health and the Update Center. |
| [Captain Watch](systemwatch/) | `systemwatch` | Captain Watch is the home page after sign-in: a board of widgets for system health, processes, disk, the Asterisk connection, alerts and a shared notepad. |
| [Organizations](tenants/) | `tenants` | Organizations (tenants): create, edit, enable and disable customer organizations, each with its own SIP domain, short code and limits. |
| [Trunks](trunks/) | `trunks` | SIP carrier trunks for an organization: credentials or IP authentication, registration, outbound proxy and NAT options, compiled to PJSIP endpoint, AOR, auth, identify and registration objects. |
| [People](users/) | `users` | People: the accounts that can sign in to the admin UI or portal, their roles and what they may see. |
| [Captain Vault](vault/) | `vault` | Captain Vault: backup and restore. |
| [Voicemail](voicemail/) | `voicemail` | Voicemail: mailboxes, PINs, greetings, voicemail-to-email and message waiting lights, plus a tenant-wide report for administrators. |
| [WebRTC](webrtc/) | `webrtc` | Platform settings for the browser phone: the secure WebSocket path from nginx to Asterisk, ICE servers, and the session API the portal softphone uses to register. |

Each module has its own README with the API routes, tables, generated Asterisk files and tests.

## How a module is built

```
{id}/
  module.json          id, name, version, implemented, depends, permissions, api.prefix, menu
  backend/Module.php   entry point (final class Module { const ID = '{id}'; })
  backend/http/        Symfony controllers with #[Route] attributes
  backend/service/     business logic
  backend/config/      Asterisk config and dialplan providers
  frontend/            {Name}Page.tsx and {id}.css
  database/            NNN_name.yaml migrations
  i18n/                en.json plus translations
  docs/openapi.yaml    API contract
  tests/               PHPUnit tests (and Vitest for pages)
```

Captain Core discovers every directory with a `module.json`, checks the `depends` list, and boots the modules marked `"implemented": true`. Classes under `backend/` are autowired. A module joins a platform feature by implementing a Core interface, for example:

| Implement | To |
| --- | --- |
| `ConfigProvider` | write a `*_captain.conf` file for Asterisk |
| `DialplanProvider` | add dialplan contexts |
| `FeatureCodeProvider` | add star codes |
| `DestinationCategoryProvider` | appear in the destination picker (inbound routes, IVR, queues...) |
| `DomainEventConsumer` | react to call events from Asterisk |
| `JobTypeProvider`, `JobHandler` | run scheduled or background work |
| `WidgetProvider` | add a Captain Watch widget |
| `DataPackContributor`, `BulkSheetProvider` | take part in backups and bulk import/export |

When one module needs another's data it uses a Core port (`ExtensionLookup`, `TrunkDirectory`, `DeviceDirectory` and so on) rather than importing the other module's classes. That keeps modules independently installable and upgradable.

A few rules every module follows:

- Never trust a `tenant_id` sent by the browser. Use `CurrentTenant` and the tenant-scoped repositories, which fail closed.
- Never write to `/etc/asterisk` and never run shell commands. Asterisk config comes from providers on Sync & Apply; root work goes through allowlisted system agent verbs.
- SIP is PJSIP only.
- Writes check a permission from the manifest, and every mutating response returns a fresh CSRF token.

## Working on modules

Clone this repository next to Captain Core; Core finds it as `../captainpbx-modules`:

```bash
git clone https://github.com/captainpbx/captaincore.git
git clone https://github.com/captainpbx/captainpbx-modules.git
cd captaincore
composer install
sudo -u captain bin/captain db migrate
```

Module pages are bundled by the Core frontend build (the Vite alias `@modules` points here), and a new page is wired once in `captaincore/frontend/src/App.tsx`.

Run one module's tests from the `captaincore` checkout:

```bash
sudo -u captain ./vendor/bin/phpunit --testsuite Extensions
```

On an installed appliance the modules live in `/opt/captainpbx/modules`. Released versions are published as signed packages on the [module channel](https://github.com/captainpbx/captainpbx-distro/blob/master/CHANNEL.md) and installed from Captain Update Center.

## Contributing

Bug reports and feature requests go to [captainpbx-issues](https://github.com/captainpbx/captainpbx-issues/issues). Pull requests are welcome; please keep changes inside the module they belong to, add or update tests, and update `docs/openapi.yaml` when an API changes. Questions: crew@captainpbx.com.

## License

CaptainPBX is free software under the GNU Affero General Public License v3.0 or later ([LICENSE](LICENSE)), with additional terms under section 7 ([NOTICE](NOTICE)): keep the "Powered by CaptainPBX" attribution and source link in the UI, do not present a modified version as CaptainPBX, and follow the [trademark policy](TRADEMARKS.md). The software comes with no warranty; see the [telecommunications disclaimer](DISCLAIMER.md).
