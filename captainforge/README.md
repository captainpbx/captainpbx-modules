# Captain Forge

CaptainPBX module. Platform admins add their own Asterisk settings without touching the files CaptainPBX
makes. Every change is tested in a private copy of Asterisk before it goes live.

## What it does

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

## Safety

- Platform admins only, whatever a custom role says. View-only platform admins can look, with passwords
  in own text hidden.
- `#include`, `#exec` and block comments are refused.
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

## Not multi-tenant

Asterisk has one set of files for the whole system, so the three tables are global.

## Layout

| Path | What |
| --- | --- |
| `backend/config/CustomFiles.php` | The files offered and how Asterisk reads each one |
| `backend/config/CustomFileRenderer.php` | Own text to the lines Asterisk reads, with line numbers kept |
| `backend/config/CustomFilesOverlay.php` | Adds the custom files to Sync & Apply (Core `ConfigOverlay`) |
| `backend/service/ConfigFileService.php` | Save, apply, check phones, put back, undo |
| `backend/service/ConfigCheckService.php` | Runs the test (`asterisk.custom.check` of the system agent) |
| `backend/service/TemplateService.php` | Ready-made and own templates |
| `templates/config.json` | Ready-made templates. A new one needs an entry here and its words in `i18n/en.json` |
| `frontend/AsteriskConfigPage.tsx` | The page |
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
