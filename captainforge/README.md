# Captain Forge

CaptainPBX module. Platform admins add their own Asterisk settings, AGI scripts and dialplan without
touching the files CaptainPBX makes. Three pages that work on their own: **Asterisk Config**,
**AGI Scripts** and **Dialplan**. Settings and dialplan are tested in a private copy of Asterisk before
they go live.

## Asterisk Config

- **Your files, our files**: own text goes to `{file}_custom.conf`, next to the file CaptainPBX generates.
  Ours is shown read only, with passwords hidden. Own text is saved in the database, so it is in the
  backup and survives Sync & Apply and updates.
- **Twelve files**: pjsip, rtp, queues, voicemail, musiconhold, features, confbridge, res_parking, logger,
  udptl, indications, acl.
- **Templates**: named after the problem, such as "Calls drop after 15 or 30 minutes". Choose a trunk, a
  phone or all of them, see the exact text, add it.
- **My templates**: save own text as a template. Ticked values become questions and are not kept in it.
  Download and upload move a template to another CaptainPBX.
- **Save and apply**: test, save, apply, then check that every phone and trunk is still there. If one is
  missing, the earlier text is put back.
- **Undo last change**: up to 20 versions back.

## AGI Scripts

Runs during a call and gives back an answer, one word such as `vip`. The IVR has a line for each answer.

| Kind | What it does |
| --- | --- |
| Ask my web system | Opens a web address. The answer is plain text or a JSON field. Other JSON fields become values for later steps |
| Ask the caller for a number | Compares it with a list, asks a web system, or gives the number as the answer |
| Write or upload a script | Python, PHP, shell, Perl or Node. Existing AGI scripts work |
| Script on another server | FastAGI, `agi://server/name` |

**Try it** runs what is on the page without a call. **Last calls** shows what the script answered. Each
script is for all organizations or for chosen ones, and the Alert Center says when one keeps failing.

A script gives its answer with `SET VARIABLE RESULT vip`. Without an answer the call takes "Anything
else". With an error, or after the time limit, it takes "Failed".

## Dialplan

Pieces of dialplan used as steps in an IVR. The first context starts at extension `s`, sets `RESULT` and
ends with `Return()`. They are written to `extensions_custom.conf`. Saving asks for the password, because
dialplan can do everything Asterisk can.

## In the IVR

The IVR builder has the steps **AGI script** and **Dialplan**, as many per IVR as needed. An answer is
matched with *is*, *starts with* or *is a number between*, and the closest match wins. The answer can also
be a number to call: an extension, ring group or queue of the same organization, never an outside number.
A call that passes more than 50 of these steps takes "Failed".

## Safety

- Platform admins only, whatever a custom role says. View-only platform admins can look, with passwords
  in own text hidden.
- `#include`, `#exec` and block comments are refused.
- Scripts run in `captain-scripts`, as the system user `captain-script`, without access to our files, the
  database or any service on this server. Asterisk only gets requests from a fixed list, so a script
  cannot start programs, dial, or change other calls. `app/systemd/captain-scripts.service` holds the rules.
- Keys of web systems are stored encrypted and never shown again.
- Dialplan may not use our context names or applications this Asterisk does not have.
- `rtpstart` and `rtpend` are refused: the firewall follows the range on Global SIP Settings.
- The test starts Asterisk twice without network, once without and once with the change, and compares the
  phones and trunks. The copies of the settings are deleted right after.
- A section that no longer fits, such as one for a deleted phone, is left out when files are generated.
  Asterisk would otherwise ignore the rest of the file. The Alert Center says so.

## How Asterisk reads own text

| File | Own lines go |
| --- | --- |
| rtp, queues, voicemail, indications | `[general]` in front of ours, because the first value wins. The last line typed wins among own lines |
| pjsip, musiconhold, confbridge, logger, acl | After ours. An existing section gets `(+)` |
| features, res_parking, udptl | After ours, as a plain section, because the later one wins |

`captain-system-agent` puts the include lines in `/etc/asterisk` once, when it starts.

## Organizations

Asterisk has one set of files for the whole system, so the tables are global. Scripts and
dialplan are shared with organizations (`captainforge_shares`): only those can choose them in an IVR, and
only their published IVRs can reach them.

## Layout

| Path | What |
| --- | --- |
| `backend/config/CustomFiles.php` | The files offered and how Asterisk reads each one |
| `backend/config/CustomFileRenderer.php` | Own text to the lines Asterisk reads, with line numbers kept |
| `backend/config/CustomFilesOverlay.php` | Adds the custom files to Sync & Apply (Core `ConfigOverlay`) |
| `backend/service/ConfigFileService.php` | Save, apply, check phones, put back, undo |
| `backend/service/ConfigCheckService.php` | Runs the test (`asterisk.custom.check` of the system agent) |
| `backend/service/TemplateService.php` | Ready-made and own templates |
| `backend/config/ForgeItemsOverlay.php` | Writes `extensions_custom.conf` and `scripts/scripts.json` |
| `backend/dialplan/ForgeDialplanProvider.php` | One wrapper context per item, `captain-forge-{id}` |
| `backend/dialplan/ForgeCallSteps.php` | Tells the IVR what an organization may use (Core `CallStepDirectory`) |
| `backend/dialplan/DialplanText.php` | Finds mistakes Asterisk would only notice during a call |
| `backend/service/ItemService.php`, `ItemRules.php` | Save, share, try and delete scripts and dialplan |
| `captaincore/bin/captain-scripts` | The service that runs the scripts. `captain-system-agent` installs it |
| `templates/*.json` | Ready-made templates. A new one needs an entry here and its words in `i18n/en.json` |
| `frontend/AsteriskConfigPage.tsx`, `ItemsPage.tsx`, `ItemEditor.tsx` | The pages |
| `tests/` | PHPUnit |

## Build, test, install (development checkout)

```bash
cd ../../captaincore/frontend && npx vite build                      # screens are part of the app build
cd .. && sudo -u captain ./vendor/bin/phpunit --testsuite CaptainForge
sudo -u captain bin/captain modules:install captainforge
sudo -u captain bin/captain asterisk:apply
```

## API

See `docs/openapi.yaml`. Prefix `/api/v1/captainforge`. Permissions: `captainforge.read`,
`captainforge.write`.
