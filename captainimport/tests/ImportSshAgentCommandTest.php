<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use PHPUnit\Framework\TestCase;

final class ImportSshAgentCommandTest extends TestCase
{
    public function testDeltaWhereReachesMysqldumpAsOneArgument(): void
    {
        $expected = <<<'TXT'
mysqldump --single-transaction --skip-lock-tables asteriskcdrdb cdr '--where=calldate>'"'"'2024-01-01 00:00:00'"'"''
TXT;
        $script = <<<'PY'
import os, pathlib, shutil, subprocess, tempfile, json, stat
src = pathlib.Path("/usr/src/captaincore/bin/captain-system-agent").read_text()
ns = {"__name__": "agent", "__file__": "/usr/src/captaincore/bin/captain-system-agent"}
exec(compile(src, "captain-system-agent", "exec"), ns)
ns["DRY_RUN"] = False
cmd = ns["import_ssh_dump_remote"]("asteriskcdrdb", "2024-01-01 00:00:00")
if "accept-new" in src or "UserKnownHostsFile=/dev/null" in src:
    raise SystemExit("unpinned login remains")
try:
    ns["import_ssh_base"]("22", "backup", "pbx.example.com", "password", {})
    raise SystemExit("login without a pinned key")
except ValueError as exc:
    if str(exc) != "host_key_changed":
        raise
root = pathlib.Path(tempfile.mkdtemp())
stub_dir = root / "bin"
stub_dir.mkdir()
out = root / "out"
out.mkdir()
stub = stub_dir / "mysqldump"
stub.write_text("#!/bin/sh\nprintf '%s\\n' \"$@\" > \"$OUT/args\"\n")
stub.chmod(0o755)
env = os.environ.copy()
env["PATH"] = str(stub_dir) + os.pathsep + env.get("PATH", "")
env["OUT"] = str(out)
ran = subprocess.run(["sh", "-c", cmd], cwd=root, env=env, check=False, capture_output=True, text=True)
if ran.returncode != 0:
    raise SystemExit("remote command failed")
if (root / "2024-01-01 00:00:00").exists() or (root / "00:00:00").exists():
    raise SystemExit("where clause was a redirect")
args = (out / "args").read_text().splitlines()
if args[-1] != "--where=calldate>'2024-01-01 00:00:00'":
    raise SystemExit("where was not one argument")
kept = ns["import_ssh_listed"](
    "/var/spool/asterisk/voicemail/default/4101/msg.wav\n/etc/passwd\n/var/spool/asterisk/voicemail/../../etc/passwd\n/var/spool/asterisk/voicemail/default/4101/msg.wav \n",
    "/var/spool/asterisk/voicemail",
)
if kept.splitlines() != [
    "/var/spool/asterisk/voicemail/default/4101/msg.wav",
    "/var/spool/asterisk/voicemail/default/4101/msg.wav ",
]:
    raise SystemExit("file list was not limited to the folder")
calls = []
def fake_run(argv, **kwargs):
    calls.append(list(argv))
    class R:
        returncode = 0
        stdout = ""
        stderr = ""
    if str(argv[0]).endswith("ssh-keyscan"):
        R.stdout = "pbx.example.com ssh-ed25519 AAAA-synthetic\n"
        return R()
    if str(argv[0]).endswith("ssh-keygen"):
        R.stdout = "256 SHA256:synthetic pbx (ED25519)\n"
        return R()
    raise SystemExit("test opened a login")
ns["subprocess"].run = fake_run
secret = "synthetic-secret"
result = ns["handle_import_ssh"]("import.ssh.test", {
    "host": "pbx.example.com", "port": "22", "user": "backup", "auth": "password", "secret": secret,
}, "1")
if not result.get("ok") or result.get("fingerprint") != "SHA256:synthetic":
    raise SystemExit("scan failed")
if any(secret in json.dumps(call) for call in calls):
    raise SystemExit("secret leaked")
if any(str(call[0]).endswith("/ssh") or str(call[0]) == "ssh" for call in calls):
    raise SystemExit("test logged in")
job = "01ARZ3NDEKTSV4RRFFQ69G5FAV"
os.environ["CAPTAIN_DATADIR"] = str(root / "data")
work = ns["import_ssh_work"](job)
env2, made = ns["import_ssh_material"](work, "key", "-----BEGIN PRIVATE KEY-----\nsynthetic\n-----END PRIVATE KEY-----\n", "pbx.example.com ssh-ed25519 AAAA-synthetic")
modes = {path.name: stat.S_IMODE(path.stat().st_mode) for path in made}
if modes.get(".ssh-key") != 0o600 or modes.get(".known_hosts") != 0o600:
    raise SystemExit("key file was not private")
if "CAPTAIN_SSH_KNOWN" not in env2:
    raise SystemExit("pinned key missing")
shutil.rmtree(root, ignore_errors=True)
print(cmd)
PY;
        $proc = proc_open(
            ['python3', '-'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, $stderr !== '' ? $stderr : $stdout);
        self::assertSame($expected, trim((string) $stdout));
        self::assertStringNotContainsString('synthetic-secret', (string) $stdout);
    }
}
