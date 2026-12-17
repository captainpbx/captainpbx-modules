import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import {
  askFirst,
  Alert,
  Badge,
  Button,
  EmptyState,
  Field,
  Fields,
  Modal,
  Page,
  Panel,
  TabPanel,
  Table,
  Tabs,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import './vault.css';

export const routePath = '/captain-vault';

type Pack = { id: string; label: string; priority: number; capabilities: string[] };
type Dest = {
  id: string;
  name: string;
  driver: string;
  config: Record<string, unknown>;
  path?: string | null;
  has_secret: boolean;
  last_test_ok: boolean;
  last_test_at?: string | null;
  last_test_error?: string | null;
};
type Run = {
  id: string;
  kind: string;
  status: string;
  phase?: string | null;
  destination_id?: string | null;
  remote_prefix?: string | null;
  progress?: Record<string, unknown>;
  log_count?: number;
  error?: string | null;
  bytes?: number | null;
  started_at?: string | null;
  finished_at?: string | null;
  trigger?: string | null;
  created_at?: string | null;
};

type RunLogLine = { t: string; msg: string; phase?: string };
type Schedule = {
  id: string;
  name: string;
  destination_id: string;
  cron: string;
  enabled: boolean;
  packs?: string[] | null;
  retention_count?: number | null;
  history_days?: number | null;
  last_run_at?: string | null;
};

type RemoteBackup = {
  remote_prefix: string;
  run_id?: string;
  completed_at?: string | null;
  created_at?: string | null;
  kind?: string;
  pack_count?: number;
  packs?: string[];
  bytes?: number | null;
  manifest?: Record<string, unknown> | null;
};

type VaultKind = 'local' | 'aws' | 'gcs' | 'minio' | 'sftp' | 'ssh';
type Freq = 'daily' | 'weekly' | 'hourly' | 'every';

function formatWhen(iso: string | null | undefined): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  });
}

function formatBytes(n: number | null | undefined): string {
  if (n == null || n <= 0) return '—';
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MB`;
  return `${(n / (1024 * 1024 * 1024)).toFixed(2)} GB`;
}

const PACK_GROUPS: Array<{
  group: string;
  blurb: string;
  tone: 'identity' | 'voice' | 'audio' | 'policy' | 'media' | 'analytics';
  items: Array<{ packId: string; title: string; large?: boolean }>;
}> = [
  {
    group: 'Identity',
    blurb: 'People and teams',
    tone: 'identity',
    items: [
      { packId: 'users', title: 'People' },
      { packId: 'groups', title: 'Teams' },
    ],
  },
  {
    group: 'Voice',
    blurb: 'Routing, endpoints, and call features',
    tone: 'voice',
    items: [
      { packId: 'extensions', title: 'Extensions' },
      { packId: 'directory', title: 'Contacts' },
      { packId: 'trunks', title: 'Trunks' },
      { packId: 'inbound', title: 'Inbound' },
      { packId: 'outbound', title: 'Outbound' },
      { packId: 'ivr', title: 'IVR' },
      { packId: 'ringgroups', title: 'Ring groups' },
      { packId: 'queues', title: 'Queues' },
      { packId: 'parking', title: 'Parking' },
      { packId: 'conferences', title: 'Conferences' },
      { packId: 'paging', title: 'Paging' },
      { packId: 'businesshours', title: 'Hours' },
    ],
  },
  {
    group: 'Audio',
    blurb: 'Hold music and prompts',
    tone: 'audio',
    items: [
      { packId: 'moh', title: 'Music on Hold' },
      { packId: 'sounds', title: 'Sounds' },
    ],
  },
  {
    group: 'Policy',
    blurb: 'Dial permissions and star codes',
    tone: 'policy',
    items: [
      { packId: 'callingpolicy', title: 'Calling policy' },
      { packId: 'featurecodes', title: 'Feature codes' },
    ],
  },
  {
    group: 'Media',
    blurb: 'Mailbox and recording indexes',
    tone: 'media',
    items: [
      { packId: 'voicemail', title: 'Voicemail' },
      { packId: 'recordings', title: 'Recordings', large: true },
    ],
  },
  {
    group: 'Analytics',
    blurb: 'Opt in — limit with a day window',
    tone: 'analytics',
    items: [
      { packId: 'cdr', title: 'CDR', large: true },
      { packId: 'cel', title: 'CEL', large: true },
    ],
  },
];

const DEFAULT_SKIP_PACKS = new Set(['cdr', 'cel', 'recordings']);

function ScopeCheck({ on }: { on: boolean }): ReactNode {
  return (
    <span className={`vault-scope-check${on ? ' is-on' : ''}`} aria-hidden>
      {on ? (
        <svg viewBox="0 0 20 20" fill="none">
          <path d="M5 10.5l3.2 3.2L15 6.5" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      ) : null}
    </span>
  );
}

const VAULTS: Array<{
  kind: VaultKind;
  name: string;
  hint: string;
  description: string;
  driver: 'local' | 's3_compatible' | 'sftp';
  defaultPath: string;
}> = [
  {
    kind: 'local',
    name: 'Local vault',
    hint: 'On this appliance',
    description: 'Store COMPLETE archives on this appliance’s disk for lab and quick recovery.',
    driver: 'local',
    defaultPath: '/var/lib/captainpbx/vault/local',
  },
  {
    kind: 'aws',
    name: 'Amazon S3',
    hint: 'AWS S3 buckets',
    description: 'Off-box object storage on Amazon S3 using SigV4 credentials.',
    driver: 's3_compatible',
    defaultPath: 'captainpbx-vault',
  },
  {
    kind: 'gcs',
    name: 'Google Cloud',
    hint: 'GCS via S3 interop',
    description: 'Google Cloud Storage via the S3-compatible interoperability endpoint.',
    driver: 's3_compatible',
    defaultPath: 'captainpbx-vault',
  },
  {
    kind: 'minio',
    name: 'MinIO',
    hint: 'S3-compatible object store',
    description: 'Self-hosted or private S3-compatible object storage (MinIO and similar).',
    driver: 's3_compatible',
    defaultPath: 'captainpbx-vault',
  },
  {
    kind: 'sftp',
    name: 'SFTP vault',
    hint: 'Secure file transfer',
    description: 'Push archives to a remote host over SFTP with password or SSH key.',
    driver: 'sftp',
    defaultPath: '/captainpbx-vault',
  },
  {
    kind: 'ssh',
    name: 'SSH vault',
    hint: 'SSH / SFTP path',
    description: 'Same transport as SFTP — prefer SSH key auth (default user root) for unattended backups.',
    driver: 'sftp',
    defaultPath: '/captainpbx-vault',
  },
];

const WEEKDAYS = [
  { v: '0', label: 'Sunday' },
  { v: '1', label: 'Monday' },
  { v: '2', label: 'Tuesday' },
  { v: '3', label: 'Wednesday' },
  { v: '4', label: 'Thursday' },
  { v: '5', label: 'Friday' },
  { v: '6', label: 'Saturday' },
];

function statusTone(status: string): 'ok' | 'bad' | 'muted' {
  if (status === 'succeeded' || status === 'completed') return 'ok';
  return status === 'failed' ? 'bad' : 'muted';
}

function isActiveRun(status: string): boolean {
  return status === 'queued' || status === 'running';
}

function destLabel(destinations: Dest[], id: string | null | undefined): string {
  if (!id) return '—';
  return destinations.find((d) => d.id === id)?.name ?? id.slice(0, 8);
}

function providerOf(d: Dest): string {
  return String(d.config?.provider ?? d.driver ?? 'local');
}

function kindFromDest(d: Dest): VaultKind {
  const p = providerOf(d);
  if (p === 'aws' || p === 'gcs' || p === 'minio' || p === 'sftp' || p === 'ssh' || p === 'local') return p;
  if (d.driver === 's3_compatible') return 'minio';
  if (d.driver === 'sftp') return 'sftp';
  return 'local';
}

function providerLabel(d: Dest): string {
  const kind = kindFromDest(d);
  return VAULTS.find((v) => v.kind === kind)?.name ?? providerOf(d);
}

function formatCron(cron: string): string {
  if (cron === 'hourly') return 'Every hour';
  const every = cron.match(/^every:(\d+)h$/i);
  if (every) return `Every ${every[1]} hours`;
  const daily = cron.match(/^daily@(\d{2}):(\d{2})$/);
  if (daily) return `Daily at ${daily[1]}:${daily[2]} UTC`;
  const weekly = cron.match(/^weekly:([0-6])@(\d{2}):(\d{2})$/);
  if (weekly) {
    const day = WEEKDAYS.find((d) => d.v === weekly[1])?.label ?? weekly[1];
    return `${day}s at ${weekly[2]}:${weekly[3]} UTC`;
  }
  return cron;
}

function buildCron(freq: Freq, time: string, weekday: string, everyHours: string): string {
  const [hh, mm] = (time || '02:00').split(':');
  const h = String(Math.min(23, Math.max(0, Number(hh) || 0))).padStart(2, '0');
  const m = String(Math.min(59, Math.max(0, Number(mm) || 0))).padStart(2, '0');
  if (freq === 'hourly') return 'hourly';
  if (freq === 'every') return `every:${Math.max(1, Number(everyHours) || 6)}h`;
  if (freq === 'weekly') return `weekly:${weekday || '1'}@${h}:${m}`;
  return `daily@${h}:${m}`;
}

function VaultMark({ kind }: { kind: VaultKind }): ReactNode {
  if (kind === 'aws') {
    return (
      <span className="vault-adaptor-card__mark" style={{ background: '#232f3e' }} aria-hidden>
        <svg viewBox="0 0 48 48">
          <path fill="#ff9900" d="M8 30c8 6 24 8 32 2-6 4-20 6-32-2z" />
          <text x="24" y="22" textAnchor="middle" fill="#fff" fontSize="14" fontFamily="Arial,sans-serif" fontWeight="700">
            S3
          </text>
        </svg>
      </span>
    );
  }
  if (kind === 'gcs') {
    return (
      <span className="vault-adaptor-card__mark" style={{ background: '#1e293b' }} aria-hidden>
        <svg viewBox="0 0 48 48">
          <circle cx="16" cy="20" r="8" fill="#4285f4" />
          <circle cx="30" cy="16" r="7" fill="#ea4335" />
          <circle cx="34" cy="28" r="7" fill="#fbbc04" />
          <circle cx="20" cy="30" r="7" fill="#34a853" />
        </svg>
      </span>
    );
  }
  if (kind === 'minio') {
    return (
      <span className="vault-adaptor-card__mark" style={{ background: '#c72e49' }} aria-hidden>
        <svg viewBox="0 0 48 48">
          <path fill="#fff" d="M14 34V14l20 10-20 10z" />
        </svg>
      </span>
    );
  }
  if (kind === 'sftp') {
    return (
      <span className="vault-adaptor-card__mark" style={{ background: '#0f766e' }} aria-hidden>
        <svg viewBox="0 0 48 48" fill="none">
          <rect x="10" y="18" width="28" height="18" rx="3" stroke="#fff" strokeWidth="3" />
          <path d="M18 18v-3a6 6 0 0112 0v3" stroke="#fff" strokeWidth="3" />
          <circle cx="24" cy="27" r="2.5" fill="#fff" />
        </svg>
      </span>
    );
  }
  if (kind === 'ssh') {
    return (
      <span className="vault-adaptor-card__mark" style={{ background: '#111827' }} aria-hidden>
        <svg viewBox="0 0 48 48" fill="none">
          <rect x="8" y="12" width="32" height="24" rx="3" stroke="#22c55e" strokeWidth="3" />
          <path d="M14 30l6-6 4 4 10-10" stroke="#22c55e" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </span>
    );
  }
  return (
    <span className="vault-adaptor-card__mark" style={{ background: '#1d4ed8' }} aria-hidden>
      <svg viewBox="0 0 48 48" fill="none">
        <path d="M14 20h20v16H14z" stroke="#fff" strokeWidth="3" />
        <path d="M18 20v-4a6 6 0 0112 0v4" stroke="#fff" strokeWidth="3" />
        <path d="M24 26v6" stroke="#fff" strokeWidth="3" strokeLinecap="round" />
      </svg>
    </span>
  );
}

export function VaultPage() {
  const t = useT('vault');
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState('jobs');
  const [packs, setPacks] = useState<Pack[]>([]);
  const [destinations, setDestinations] = useState<Dest[]>([]);
  const [runs, setRuns] = useState<Run[]>([]);
  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [remote, setRemote] = useState<RemoteBackup[]>([]);
  const [remoteLoaded, setRemoteLoaded] = useState(false);
  const [selectedRunIds, setSelectedRunIds] = useState<string[]>([]);
  const [selectedPacks, setSelectedPacks] = useState<string[]>([]);
  const [vaultKind, setVaultKind] = useState<VaultKind>('local');
  const [name, setName] = useState('Local vault');
  const [path, setPath] = useState('/var/lib/captainpbx/vault/local');
  const [secret, setSecret] = useState('');
  const [endpoint, setEndpoint] = useState('');
  const [bucket, setBucket] = useState('');
  const [region, setRegion] = useState('us-east-1');
  const [accessKey, setAccessKey] = useState('');
  const [sftpHost, setSftpHost] = useState('');
  const [sftpUser, setSftpUser] = useState('root');
  const [sftpPort, setSftpPort] = useState('22');
  const [sshAuth, setSshAuth] = useState<'password' | 'key'>('key');
  const [privateKey, setPrivateKey] = useState('');
  const [publicKey, setPublicKey] = useState('');
  const [keyPassphrase, setKeyPassphrase] = useState('');
  const [privateKeyPath, setPrivateKeyPath] = useState('');
  const [destId, setDestId] = useState('');
  const [remotePrefix, setRemotePrefix] = useState('');
  /** Which control is in-flight - only that button shows the spinner. */
  const [busyKey, setBusyKey] = useState<string | null>(null);
  const locked = busyKey !== null;
  const [schedName, setSchedName] = useState('Nightly backup');
  const [freq, setFreq] = useState<Freq>('daily');
  const [schedTime, setSchedTime] = useState('02:00');
  const [weekday, setWeekday] = useState('1');
  const [everyHours, setEveryHours] = useState('6');
  const [historyDays, setHistoryDays] = useState(30);
  const [logRunId, setLogRunId] = useState<string | null>(null);
  const [logLines, setLogLines] = useState<RunLogLine[]>([]);
  const [logRun, setLogRun] = useState<Run | null>(null);
  const [logsLoading, setLogsLoading] = useState(false);

  const packIds = useMemo(() => new Set(packs.map((p) => p.id)), [packs]);
  const hasActiveRuns = useMemo(() => runs.some((r) => isActiveRun(r.status)), [runs]);
  const logRunMeta = logRunId ? runs.find((r) => r.id === logRunId) ?? logRun : logRun;
  const hasVault = destinations.length > 0;
  const vaultMeta = VAULTS.find((a) => a.kind === vaultKind) ?? VAULTS[0];
  const includesHistoryPacks = selectedPacks.some((id) => id === 'cdr' || id === 'cel');

  const availableGroups = useMemo(() => {
    return PACK_GROUPS.map((g) => ({
      ...g,
      items: g.items.filter((i) => packIds.has(i.packId)),
    })).filter((g) => g.items.length > 0);
  }, [packIds]);

  const availablePackCount = useMemo(
    () => availableGroups.reduce((n, g) => n + g.items.length, 0),
    [availableGroups],
  );

  function selectVaultKind(kind: VaultKind) {
    const meta = VAULTS.find((v) => v.kind === kind) ?? VAULTS[0];
    setVaultKind(kind);
    setName(meta.name);
    setPath(meta.defaultPath);
    if (kind === 'aws') {
      setEndpoint('');
      setRegion('us-east-1');
    } else if (kind === 'gcs') {
      setEndpoint('https://storage.googleapis.com');
      setRegion('auto');
    } else if (kind === 'minio') {
      setEndpoint('http://127.0.0.1:9000');
      setRegion('us-east-1');
    } else if (kind === 'ssh' || kind === 'sftp') {
      setSftpUser('root');
      setSshAuth(kind === 'ssh' ? 'key' : 'password');
    }
  }

  async function reload() {
    setError(null);
    const [p, d, r, s] = await Promise.all([
      api('GET', '/api/v1/vault/packs'),
      api('GET', '/api/v1/vault/destinations'),
      api('GET', '/api/v1/vault/runs'),
      api('GET', '/api/v1/vault/schedules'),
    ]);
    if (!p.ok || !d.ok || !r.ok || !s.ok) {
      setError(t('msg.unable_to_load_captain_vault'));
      return;
    }
    const nextPacks = (p.data as { packs: Pack[] }).packs ?? [];
    setPacks(nextPacks);
    const dests = (d.data as { destinations: Dest[] }).destinations ?? [];
    setDestinations(dests);
    const nextRuns = (r.data as { runs: Run[] }).runs ?? [];
    setRuns(nextRuns);
    setSelectedRunIds((prev) => prev.filter((id) => nextRuns.some((x) => x.id === id)));
    setSchedules((s.data as { schedules: Schedule[] }).schedules ?? []);
    if (!destId && dests[0]) setDestId(dests[0].id);
    setSelectedPacks((prev) => {
      if (prev.length) return prev.filter((id) => nextPacks.some((x) => x.id === id));
      return nextPacks.map((x) => x.id).filter((id) => !DEFAULT_SKIP_PACKS.has(id));
    });
  }

  useEffect(() => {
    void reload().finally(finishLoading);
  }, []);

  useEffect(() => {
    if (!hasActiveRuns) return;
    const id = window.setInterval(() => {
      void reload();
    }, 3000);
    return () => window.clearInterval(id);
  }, [hasActiveRuns]);

  async function fetchLogs(runId: string) {
    const res = await api('GET', `/api/v1/vault/runs/${encodeURIComponent(runId)}/logs`);
    if (!res.ok) return;
    const data = res.data as { run?: Run; logs?: RunLogLine[] };
    if (data.run) setLogRun(data.run);
    setLogLines(data.logs ?? []);
  }

  async function openLogs(runId: string) {
    setLogRunId(runId);
    setLogsLoading(true);
    setLogLines([]);
    setLogRun(runs.find((r) => r.id === runId) ?? null);
    await fetchLogs(runId);
    setLogsLoading(false);
  }

  function closeLogs() {
    setLogRunId(null);
    setLogLines([]);
    setLogRun(null);
  }

  useEffect(() => {
    if (!logRunId) return;
    void fetchLogs(logRunId);
    if (!isActiveRun(logRunMeta?.status ?? 'queued')) return;
    const id = window.setInterval(() => {
      void fetchLogs(logRunId);
    }, 2000);
    return () => window.clearInterval(id);
  }, [logRunId, logRunMeta?.status]);

  async function createDestination(e: FormEvent) {
    e.preventDefault();
    setBusyKey('save-vault');
    const driver = vaultMeta.driver;
    const config: Record<string, unknown> = { provider: vaultKind, path };
    if (driver === 's3_compatible') {
      config.endpoint = endpoint;
      config.bucket = bucket;
      config.region = region || 'us-east-1';
      config.prefix = path;
      config.access_key = accessKey;
    }
    if (driver === 'sftp') {
      config.host = sftpHost;
      config.port = Number(sftpPort) || 22;
      config.username = sftpUser || 'root';
      config.root = path;
      config.auth_mode = sshAuth;
      if (sshAuth === 'key') {
        if (privateKeyPath.trim()) {
          config.private_key_path = privateKeyPath.trim();
        }
        if (publicKey.trim()) {
          config.public_key = publicKey;
        }
      }
    }
    if (driver === 'local') {
      config.root = path;
    }
    let secretPayload: string | undefined = secret || undefined;
    if (driver === 'sftp' && sshAuth === 'key') {
      if (privateKey.trim()) {
        secretPayload = keyPassphrase.trim()
          ? JSON.stringify({ private_key: privateKey, passphrase: keyPassphrase })
          : privateKey;
      } else {
        secretPayload = undefined;
      }
    }
    const res = await api('POST', '/api/v1/vault/destinations', {
      name,
      driver,
      path,
      config,
      secret: secretPayload,
    });
    setBusyKey(null);
    if (!res.ok) {
      toast.error(t('msg.could_not_save_vault'));
      return;
    }
    toast.success(t('msg.vault_saved'));
    setSecret('');
    await reload();
  }

  async function testDestination(id: string) {
    setBusyKey(`test-dest:${id}`);
    const res = await api('POST', `/api/v1/vault/destinations/${id}/test`);
    setBusyKey(null);
    const test = (res.data as { test?: { ok?: boolean; error?: string; latency_ms?: number } })?.test;
    if (res.ok && test?.ok) toast.success(t('msg.connection_ok_ms', { n: String(test.latency_ms ?? 0) }));
    else toast.error(test?.error || t('msg.connection_test_failed'));
    await reload();
  }

  async function deleteDestination(id: string) {
    setBusyKey(`delete-dest:${id}`);
    const res = await api('DELETE', `/api/v1/vault/destinations/${id}`);
    setBusyKey(null);
    if (!res.ok) toast.error(t('msg.could_not_remove_vault'));
    else toast.success(t('msg.vault_removed'));
    if (destId === id) setDestId('');
    await reload();
  }

  async function runBackup(
    destinationId: string,
    packList: string[] | null,
    triggerLabel = 'manual',
    days = historyDays,
    key = 'backup',
  ) {
    setBusyKey(key);
    const res = await api('POST', '/api/v1/vault/backup', {
      destination_id: destinationId,
      packs: packList && packList.length ? packList : null,
      history_days: days,
    });
    setBusyKey(null);
    if (!res.ok) {
      toast.error(t('msg.backup_failed_to_start'));
      await reload();
      return;
    }
    const run = (res.data as { run: Run }).run;
    toast.success(t('msg.backup_queued_you_can_leave_this_page', { triggerLabel: String(triggerLabel) }));
    setTab('jobs');
    await reload();
    if (run?.id) void openLogs(run.id);
  }

  async function runScheduleNow(schedule: Schedule) {
    await runBackup(
      schedule.destination_id,
      schedule.packs ?? selectedPacks,
      'run now',
      schedule.history_days ?? historyDays,
      `run:${schedule.id}`,
    );
  }

  async function deleteSchedule(id: string) {
    setBusyKey(`delete-schedule:${id}`);
    const res = await api('DELETE', `/api/v1/vault/schedules/${id}`);
    setBusyKey(null);
    if (!res.ok) toast.error(t('msg.could_not_delete_job'));
    else toast.success(t('msg.job_deleted'));
    await reload();
  }

  function toggleRunSelected(id: string) {
    setSelectedRunIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
  }

  function toggleAllRuns(on: boolean) {
    setSelectedRunIds(on ? runs.map((r) => r.id) : []);
  }

  async function deleteRunRows(ids: string[]) {
    if (!ids.length) return;
    const label =
      ids.length === 1
        ? 'Remove this run from recent history? The vault archive is not deleted.'
        : `Remove ${ids.length} runs from recent history? Vault archives are not deleted.`;
    if (!(await askFirst(label))) return;
    setBusyKey(ids.length === 1 ? `delete-run:${ids[0]}` : 'delete-runs');
    const res = await api('DELETE', '/api/v1/vault/runs', { ids });
    setBusyKey(null);
    if (!res.ok) {
      toast.error(t('msg.could_not_delete_run_history'));
      return;
    }
    const n = (res.data as { deleted?: number })?.deleted ?? ids.length;
    toast.success(n === 1 ? t('msg.run_removed_from_history') : t('msg.runs_removed_from_history', { n: String(n) }));
    setSelectedRunIds([]);
    await reload();
  }

  async function createSchedule(e: FormEvent) {
    e.preventDefault();
    if (!hasVault) {
      setTab('vaults');
      toast.error(t('msg.configure_a_vault_first'));
      return;
    }
    if (!destId) {
      toast.error(t('msg.choose_a_vault_for_this_job'));
      return;
    }
    if (!selectedPacks.length) {
      toast.error(t('msg.choose_at_least_one_component_to_include'));
      return;
    }
    setBusyKey('save-job');
    const cron = buildCron(freq, schedTime, weekday, everyHours);
    const res = await api('POST', '/api/v1/vault/schedules', {
      name: schedName,
      destination_id: destId,
      cron,
      enabled: true,
      retention_count: 7,
      packs: selectedPacks,
      history_days: historyDays,
    });
    setBusyKey(null);
    if (!res.ok) toast.error(t('msg.could_not_save_job'));
    else {
      toast.success(t('msg.backup_job_saved'));
      setTab('jobs');
    }
    await reload();
  }

  async function loadRemote(destinationId = destId) {
    if (!destinationId) return;
    setBusyKey('load-remote');
    const res = await api('GET', `/api/v1/vault/remote?destination_id=${encodeURIComponent(destinationId)}`);
    setBusyKey(null);
    if (!res.ok) {
      setRemoteLoaded(false);
      toast.error(t('msg.could_not_list_remote_backups'));
      return;
    }
    setRemote((res.data as { runs: RemoteBackup[] }).runs ?? []);
    setRemoteLoaded(true);
    setRemotePrefix('');
  }

  function selectRestoreVault(id: string) {
    if (!id || id === destId) {
      if (id && !remoteLoaded) void loadRemote(id);
      return;
    }
    setDestId(id);
    setRemote([]);
    setRemoteLoaded(false);
    setRemotePrefix('');
    void loadRemote(id);
  }

  async function restoreNow(prefix = remotePrefix) {
    if (!destId || !prefix) return;
    setBusyKey(`restore:${prefix}`);
    const res = await api('POST', '/api/v1/vault/restore', {
      destination_id: destId,
      remote_prefix: prefix,
      mode: 'replace',
    });
    setBusyKey(null);
    const run = (res.data as { run?: Run })?.run;
    if (!res.ok || !run?.id) {
      toast.error(run?.error || t('msg.restore_failed_to_start'));
      await reload();
      return;
    }
    toast.success(t('msg.restore_queued_you_can_leave_this_page'));
    setTab('jobs');
    await reload();
    void openLogs(run.id);
  }

  function downloadRemote(prefix: string) {
    if (!destId || !prefix) return;
    const url =
      `/api/v1/vault/remote/download?destination_id=${encodeURIComponent(destId)}` +
      `&remote_prefix=${encodeURIComponent(prefix)}`;
    window.location.href = url;
  }

  async function deleteRemote(prefix: string) {
    if (!destId || !prefix) return;
    if (!(await askFirst(t('msg.delete_this_backup_from_the_vault_this_canno')))) return;
    setBusyKey(`delete-remote:${prefix}`);
    const res = await api('DELETE', '/api/v1/vault/remote', {
      destination_id: destId,
      remote_prefix: prefix,
    });
    setBusyKey(null);
    if (!res.ok) {
      toast.error(t('msg.could_not_delete_backup'));
      return;
    }
    toast.success(t('msg.backup_deleted'));
    await loadRemote(destId);
  }

  function togglePack(packId: string) {
    if (!packIds.has(packId)) return;
    setSelectedPacks((prev) => (prev.includes(packId) ? prev.filter((x) => x !== packId) : [...prev, packId]));
  }

  function toggleCategory(groupItems: Array<{ packId: string }>, on: boolean) {
    const ids = groupItems.map((i) => i.packId).filter((id) => packIds.has(id));
    setSelectedPacks((prev) => {
      if (on) {
        return Array.from(new Set([...prev, ...ids]));
      }
      const drop = new Set(ids);
      return prev.filter((id) => !drop.has(id));
    });
  }

  function categoryState(groupItems: Array<{ packId: string }>): 'all' | 'some' | 'none' {
    const ids = groupItems.map((i) => i.packId).filter((id) => packIds.has(id));
    const n = ids.filter((id) => selectedPacks.includes(id)).length;
    if (n === 0) return 'none';
    if (n === ids.length) return 'all';
    return 'some';
  }

  function selectRecommended() {
    setSelectedPacks(
      availableGroups.flatMap((g) => g.items.map((i) => i.packId)).filter((id) => !DEFAULT_SKIP_PACKS.has(id)),
    );
  }

  function selectAllPacks() {
    setSelectedPacks(availableGroups.flatMap((g) => g.items.map((i) => i.packId)));
  }

  function clearPacks() {
    setSelectedPacks([]);
  }

  return (
    <Page title={t('nav.captain-vault')} lede={t('lede.backup_restore_platform_only')} loading={loading}>
      <div className="vault-page">
        {error ? <Alert tone="danger">{error}</Alert> : null}

        <Tabs
          aria-label={t('aria_label.captain_vault_sections')}
          variant="bar"
          current={tab}
          onChange={setTab}
          tabs={[
            { id: 'jobs', label: t('label.jobs'), badge: schedules.length || undefined },
            { id: 'backup', label: t('label.backup_scope') },
            { id: 'restore', label: t('label.restore') },
            { id: 'vaults', label: t('label.vaults'), badge: destinations.length || undefined },
          ]}
        />

        <TabPanel id="jobs" current={tab}>
          <Panel title={t('title.backup_jobs')}>
            {!hasVault ? (
              <div className="vault-empty">
                <EmptyState
                  title={t('title.no_vault_configured')}
                  action={
                    <Button variant="primary" onClick={() => setTab('vaults')}>
                      {t('text.configure_vaults')}
                    </Button>
                  }
                >
                  {t('text.add_a_storage_vault_before_scheduling_or_run')}
                </EmptyState>
              </div>
            ) : schedules.length === 0 ? (
              <div className="vault-empty">
                <EmptyState
                  title={t('title.no_backup_jobs_yet')}
                  action={
                    <Button variant="primary" onClick={() => setTab('backup')}>
                      {t('text.create_a_job')}
                    </Button>
                  }
                >
                  {t('text.choose_what_to_include_and_a_schedule_on_the')}
                </EmptyState>
              </div>
            ) : (
              <Table
                columns={[
                  { key: 'name', header: t('header.job') },
                  { key: 'vault', header: t('header.vault') },
                  { key: 'when', header: t('header.schedule') },
                  { key: 'packs', header: t('header.scope') },
                  { key: 'last', header: t('header.last_run') },
                  { key: 'actions', header: '' },
                ]}
                rows={schedules.map((s) => ({
                  key: s.id,
                  name: (
                    <div className="vault-job-name">
                      <strong>{s.name}</strong>
                      <Badge tone={s.enabled ? 'ok' : 'muted'}>{s.enabled ? t('text.enabled') : t('text.paused')}</Badge>
                    </div>
                  ),
                  vault: (
                    <div className="vault-cell-stack">
                      <strong>{destLabel(destinations, s.destination_id)}</strong>
                      <span className="vault-cell-meta">
                        {(() => {
                          const d = destinations.find((x) => x.id === s.destination_id);
                          return d ? providerOf(d) : '—';
                        })()}
                      </span>
                    </div>
                  ),
                  when: formatCron(s.cron),
                  packs: s.packs?.length
                    ? `${s.packs.length} packs${
                        s.packs.some((p) => p === 'cdr' || p === 'cel') && s.history_days
                          ? ` · ${s.history_days}d history`
                          : ''
                      }`
                    : t('text.everything'),
                  last: (
                    <time className="vault-when" dateTime={s.last_run_at || undefined}>
                      {formatWhen(s.last_run_at)}
                    </time>
                  ),
                  actions: (
                    <div className="ax-row-actions">
                      <Button
                        variant="ghost"
                        busy={busyKey === `run:${s.id}`}
                        disabled={locked}
                        onClick={() => void runScheduleNow(s)}
                      >
                        {t('text.run_now')}
                      </Button>
                      <Button
                        variant="danger"
                        busy={busyKey === `delete-schedule:${s.id}`}
                        disabled={locked}
                        onClick={() => void deleteSchedule(s.id)}
                      >
                        {t('text.delete')}
                      </Button>
                    </div>
                  ),
                }))}
              />
            )}
          </Panel>

          <Panel title={t('title.recent_backups_restores')}>
            {runs.length === 0 ? (
              <p className="vault-hint">{t('text.no_backup_or_restore_runs_yet')}</p>
            ) : (
              <>
                {selectedRunIds.length > 0 ? (
                  <div className="vault-runs-bar">
                    <span className="vault-runs-bar__count">{selectedRunIds.length} selected</span>
                    <Button
                      variant="danger"
                      busy={busyKey === 'delete-runs'}
                      disabled={locked}
                      onClick={() => void deleteRunRows(selectedRunIds)}
                    >
                      {t('text.delete_selected')}
                    </Button>
                  </div>
                ) : null}
                <p className="vault-hint">
                  {t('text.backup_and_restore_run_in_the_background_ope')}
                </p>
                <Table
                  columns={[
                    {
                      key: 'pick',
                      header: (
                        <input
                          type="checkbox"
                          checked={selectedRunIds.length > 0 && selectedRunIds.length === runs.length}
                          ref={(el) => {
                            if (el) {
                              el.indeterminate =
                                selectedRunIds.length > 0 && selectedRunIds.length < runs.length;
                            }
                          }}
                          onChange={(e) => toggleAllRuns(e.target.checked)}
                          aria-label={t('aria_label.select_all_runs')}
                        />
                      ),
                    },
                    { key: 'when', header: t('header.started') },
                    { key: 'finished', header: t('header.finished') },
                    { key: 'vault', header: t('header.vault') },
                    { key: 'status', header: t('header.status') },
                    { key: 'size', header: t('header.size') },
                    { key: 'trigger', header: t('header.trigger') },
                    { key: 'actions', header: '' },
                  ]}
                  rows={runs.map((r) => ({
                    key: r.id,
                    pick: (
                      <input
                        type="checkbox"
                        checked={selectedRunIds.includes(r.id)}
                        onChange={() => toggleRunSelected(r.id)}
                        aria-label={t('aria_label.select_run', { id: String(r.id) })}
                      />
                    ),
                    when: (
                      <time className="vault-when" dateTime={r.started_at || r.created_at || undefined}>
                        {formatWhen(r.started_at || r.created_at)}
                      </time>
                    ),
                    finished: (
                      <time className="vault-when" dateTime={r.finished_at || undefined}>
                        {formatWhen(r.finished_at)}
                      </time>
                    ),
                    vault: (
                      <div className="vault-cell-stack">
                        <span>{destLabel(destinations, r.destination_id)}</span>
                        <span className="vault-cell-meta">{r.kind}</span>
                      </div>
                    ),
                    status: (
                      <div className="vault-cell-stack">
                        <Badge tone={statusTone(r.status)}>{r.status}</Badge>
                        <span className="vault-cell-meta">{r.error || (r.progress?.message as string | undefined) || r.phase}</span>
                      </div>
                    ),
                    size: formatBytes(r.bytes),
                    trigger: r.trigger || '—',
                    actions: (
                      <div className="ax-row-actions">
                        <Button variant="ghost" onClick={() => void openLogs(r.id)}>
                          {t('text.logs')}
                        </Button>
                        <Button
                          variant="danger"
                          busy={busyKey === `delete-run:${r.id}`}
                          disabled={locked || isActiveRun(r.status)}
                          onClick={() => void deleteRunRows([r.id])}
                        >
                          {t('text.delete')}
                        </Button>
                      </div>
                    ),
                  }))}
                />
              </>
            )}
          </Panel>
        </TabPanel>

        <TabPanel id="backup" current={tab}>
          {!hasVault ? (
            <Panel title={t('label.backup_scope')}>
              <Alert tone="warning">
                {t('text.configure_at_least_one_vault_before_choosing')}
              </Alert>
              <div className="vault-empty">
                <Button variant="primary" onClick={() => setTab('vaults')}>
                  {t('text.go_to_vaults')}
                </Button>
              </div>
            </Panel>
          ) : (
            <>
              <Panel title={t('title.what_to_include')}>
                <div className="vault-scope">
                  <div className="vault-scope__bar">
                    <div className="vault-scope__summary">
                      <strong>
                        {selectedPacks.length}
                        <span className="vault-scope__of"> / {availablePackCount}</span>
                      </strong>
                      <span>{t('text.components_selected')}</span>
                    </div>
                    <div className="vault-scope__presets" role="group" aria-label={t('aria_label.selection_presets')}>
                      <Button type="button" variant="secondary" onClick={selectRecommended}>
                        {t('text.recommended')}
                      </Button>
                      <Button type="button" variant="ghost" onClick={selectAllPacks}>
                        {t('text.all')}
                      </Button>
                      <Button type="button" variant="ghost" onClick={clearPacks}>
                        {t('text.none')}
                      </Button>
                    </div>
                  </div>
                  <p className="vault-scope__lede">
                    {t('text.tap_a_category_to_include_everything_in_it_o')}
                  </p>

                  <div className="vault-scope__grid">
                    {availableGroups.map((g) => {
                      const state = categoryState(g.items);
                      const onCount = g.items.filter((i) => selectedPacks.includes(i.packId)).length;
                      return (
                        <section
                          key={g.group}
                          className={`vault-scope-card tone-${g.tone}${state !== 'none' ? ' is-active' : ''}${
                            state === 'all' ? ' is-all' : ''
                          }`}
                        >
                          <button
                            type="button"
                            className="vault-scope-card__head"
                            onClick={() => toggleCategory(g.items, state !== 'all')}
                            aria-pressed={state === 'all'}
                          >
                            <ScopeCheck on={state === 'all'} />
                            <span className="vault-scope-card__titles">
                              <span className="vault-scope-card__name">{g.group}</span>
                              <span className="vault-scope-card__blurb">{g.blurb}</span>
                            </span>
                            <span className="vault-scope-card__count">
                              {onCount}/{g.items.length}
                            </span>
                          </button>
                          <div className="vault-scope-card__tiles" role="group" aria-label={`${g.group} components`}>
                            {g.items.map((i) => {
                              const on = selectedPacks.includes(i.packId);
                              return (
                                <button
                                  key={i.packId}
                                  type="button"
                                  className={`vault-scope-tile${on ? ' is-on' : ''}${i.large ? ' is-large' : ''}`}
                                  aria-pressed={on}
                                  onClick={() => togglePack(i.packId)}
                                >
                                  <ScopeCheck on={on} />
                                  <span className="vault-scope-tile__label">{i.title}</span>
                                  {i.large ? <span className="vault-scope-tile__tag">{t('text.large')}</span> : null}
                                </button>
                              );
                            })}
                          </div>
                        </section>
                      );
                    })}
                  </div>

                  {includesHistoryPacks ? (
                    <div className="vault-scope-history">
                      <div className="vault-scope-history__copy">
                        <strong>{t('text.history_window')}</strong>
                        <span>{t('text.cdr_and_cel_only_include_rows_from_this_many')}</span>
                      </div>
                      <label className="vault-scope-history__control">
                        <input
                          type="number"
                          min={1}
                          max={3650}
                          value={historyDays}
                          onChange={(e) => setHistoryDays(Number(e.target.value) || 30)}
                        />
                        <span>days</span>
                      </label>
                      <div className="vault-scope-history__chips" role="group" aria-label={t('aria_label.quick_history_windows')}>
                        {[7, 30, 90, 365].map((d) => (
                          <button
                            key={d}
                            type="button"
                            className={`vault-scope-chip${historyDays === d ? ' is-on' : ''}`}
                            onClick={() => setHistoryDays(d)}
                          >
                            {d === 365 ? '1y' : `${d}d`}
                          </button>
                        ))}
                      </div>
                    </div>
                  ) : null}
                </div>
              </Panel>

              <Panel title={t('title.add_backup_job')}>
                <p className="vault-hint">
                  {t('text.schedules_use_utc_you_can_save_multiple_jobs')}
                </p>
                <form onSubmit={createSchedule}>
                  <div className="vault-schedule-grid">
                    <Field name="job_name" label={t('label.job_name')} help={t('help.label_shown_on_the_jobs_tab')}>
                      <input value={schedName} onChange={(e) => setSchedName(e.target.value)} required />
                    </Field>
                    <Field name="vault" label={t('header.vault')} help={t('help.where_this_job_writes_complete_archives')}>
                      <select value={destId} onChange={(e) => setDestId(e.target.value)} required>
                        <option value="">{t('text.select')}</option>
                        {destinations.map((d) => (
                          <option key={d.id} value={d.id}>
                            {d.name}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Field name="freq" label={t('label.frequency')} help={t('help.how_often_this_job_should_run_automatically')}>
                      <select value={freq} onChange={(e) => setFreq(e.target.value as Freq)}>
                        <option value="daily">{t('text.daily')}</option>
                        <option value="weekly">{t('text.weekly')}</option>
                        <option value="hourly">{t('text.hourly')}</option>
                        <option value="every">{t('text.every_n_hours')}</option>
                      </select>
                    </Field>
                    {freq === 'weekly' ? (
                      <Field name="weekday" label={t('label.weekday')} help={t('help.day_of_week_utc_for_weekly_jobs')}>
                        <select value={weekday} onChange={(e) => setWeekday(e.target.value)}>
                          {WEEKDAYS.map((d) => (
                            <option key={d.v} value={d.v}>
                              {d.label}
                            </option>
                          ))}
                        </select>
                      </Field>
                    ) : null}
                    {freq === 'daily' || freq === 'weekly' ? (
                      <Field name="time" label={t('label.time_utc')} help={t('help.local_appliance_clock_is_not_used_set_the_ut')}>
                        <input type="time" value={schedTime} onChange={(e) => setSchedTime(e.target.value)} required />
                      </Field>
                    ) : null}
                    {freq === 'every' ? (
                      <Field name="every_hours" label={t('text.every_n_hours')} help={t('help.minimum_interval_between_automatic_runs')}>
                        <input
                          type="number"
                          min={1}
                          max={168}
                          value={everyHours}
                          onChange={(e) => setEveryHours(e.target.value)}
                        />
                      </Field>
                    ) : null}
                  </div>
                  <p className="vault-hint">Preview: {formatCron(buildCron(freq, schedTime, weekday, everyHours))}</p>
                  <div className="vault-actions">
                    <Button
                      type="submit"
                      variant="primary"
                      busy={busyKey === 'save-job'}
                      disabled={!selectedPacks.length || locked}
                    >
                      {t('text.save_job')}
                    </Button>
                    <Button
                      type="button"
                      variant="secondary"
                      busy={busyKey === 'backup'}
                      disabled={!destId || !selectedPacks.length || locked}
                      onClick={() => void runBackup(destId, selectedPacks, 'manual')}
                    >
                      {t('text.backup_now')}
                    </Button>
                  </div>
                </form>
              </Panel>
            </>
          )}
        </TabPanel>

        <TabPanel id="restore" current={tab}>
          <Panel title={t('title.restore_from_vault')}>
            {!hasVault ? (
              <div className="vault-empty">
                <Alert tone="warning">
                  {t('text.no_vault_configured_yet_configure_a_vault_fi')}
                </Alert>
                <Button variant="primary" onClick={() => setTab('vaults')}>
                  {t('text.configure_vaults')}
                </Button>
              </div>
            ) : (
              <>
                <p className="vault-hint">
                  {t('text.choose_a_vault_below_backups_load_automatica')}
                </p>

                <div className="vault-restore-picker" role="listbox" aria-label={t('aria_label.choose_vault')}>
                  {destinations.map((d) => {
                    const selected = destId === d.id;
                    const pathHint = d.path || String(d.config?.root ?? d.config?.prefix ?? '');
                    return (
                      <button
                        key={d.id}
                        type="button"
                        role="option"
                        aria-selected={selected}
                        className={`vault-restore-card${selected ? ' is-selected' : ''}`}
                        onClick={() => selectRestoreVault(d.id)}
                      >
                        <VaultMark kind={kindFromDest(d)} />
                        <span className="vault-restore-card__body">
                          <span className="vault-restore-card__name">{d.name}</span>
                          <span className="vault-restore-card__meta">{providerLabel(d)}</span>
                          {pathHint ? <span className="vault-restore-card__path">{pathHint}</span> : null}
                        </span>
                        {selected ? <span className="vault-restore-card__badge">{t('text.selected')}</span> : null}
                      </button>
                    );
                  })}
                </div>

                <div className="vault-restore-bar">
                  <div className="vault-restore-bar__summary">
                    {destId ? (
                      <>
                        <strong>{destLabel(destinations, destId)}</strong>
                        <span>
                          {remoteLoaded
                            ? t('text.complete_backup', { length: String(remote.length), s: String(remote.length === 1 ? '' : 's') })
                            : busyKey === 'load-remote'
                              ? t('text.loading_backups')
                              : t('text.ready_to_load')}
                        </span>
                      </>
                    ) : (
                      <span>{t('text.select_a_vault_to_see_complete_backups')}</span>
                    )}
                  </div>
                  <div className="vault-restore-bar__actions">
                    <Button
                      variant="primary"
                      busy={busyKey === 'load-remote'}
                      disabled={!destId || locked}
                      onClick={() => void loadRemote()}
                    >
                      {t('text.refresh')}
                    </Button>
                    <Button variant="secondary" onClick={() => setTab('vaults')}>
                      {t('text.manage_vaults')}
                    </Button>
                  </div>
                </div>

                {!destId ? (
                  <div className="vault-empty">
                    <EmptyState title={t('title.choose_a_vault')}>{t('text.tap_a_vault_card_above_to_load_its_complete')}</EmptyState>
                  </div>
                ) : busyKey === 'load-remote' && !remoteLoaded ? (
                  <div className="vault-restore-loading">
                    <span className="ax-spinner" aria-hidden="true" />
                    <span>{t('text.loading_complete_backups')}</span>
                  </div>
                ) : !remoteLoaded ? (
                  <div className="vault-empty">
                    <EmptyState
                      title={t('title.backups_not_loaded')}
                      action={
                        <Button
                          variant="primary"
                          busy={busyKey === 'load-remote'}
                          disabled={locked}
                          onClick={() => void loadRemote()}
                        >
                          {t('text.refresh')}
                        </Button>
                      }
                    >
                      {t('text.could_not_load_this_vault_yet_try_refresh')}
                    </EmptyState>
                  </div>
                ) : remote.length === 0 ? (
                  <EmptyState
                    title={t('title.no_complete_backups')}
                    action={
                      <Button variant="primary" onClick={() => setTab('backup')}>
                        {t('text.create_a_backup')}
                      </Button>
                    }
                  >
                    {t('text.this_vault_has_no_finished_archives_yet')}
                  </EmptyState>
                ) : (
                  <Table
                    columns={[
                      { key: 'backup', header: t('header.backup') },
                      { key: 'filename', header: t('header.file_name') },
                      { key: 'size', header: t('header.size') },
                      { key: 'generated', header: t('header.generated_date') },
                      { key: 'actions', header: '' },
                    ]}
                    rows={remote.map((r) => {
                      const runId = r.run_id || r.remote_prefix.split('/').pop() || 'backup';
                      const fileName = `captain-vault-${runId}.zip`;
                      const packHint =
                        r.pack_count != null
                          ? `${r.pack_count} pack${r.pack_count === 1 ? '' : 's'}${
                              r.packs?.length
                                ? ` · ${r.packs.slice(0, 3).join(', ')}${r.packs.length > 3 ? '…' : ''}`
                                : ''
                            }`
                          : null;
                      return {
                      key: r.remote_prefix,
                      backup: (
                        <div className="vault-cell-stack">
                          <strong>{destLabel(destinations, destId)}</strong>
                          <span className="vault-cell-meta">
                            {(r.kind || 'backup').replace(/_/g, ' ')}
                            {packHint ? ` · ${packHint}` : ''}
                          </span>
                        </div>
                      ),
                      filename: <code className="vault-run-id">{fileName}</code>,
                      size: formatBytes(r.bytes),
                      generated: (
                        <time className="vault-when" dateTime={r.completed_at || r.created_at || undefined}>
                          {formatWhen(r.completed_at || r.created_at)}
                        </time>
                      ),
                      actions: (
                        <div className="ax-row-actions">
                          <Button
                            variant="ghost"
                            busy={busyKey === `restore:${r.remote_prefix}`}
                            disabled={locked}
                            onClick={() => void restoreNow(r.remote_prefix)}
                          >
                            {t('label.restore')}
                          </Button>
                          <Button
                            variant="ghost"
                            disabled={locked}
                            onClick={() => downloadRemote(r.remote_prefix)}
                          >
                            {t('text.download')}
                          </Button>
                          <Button
                            variant="danger"
                            busy={busyKey === `delete-remote:${r.remote_prefix}`}
                            disabled={locked}
                            onClick={() => void deleteRemote(r.remote_prefix)}
                          >
                            {t('text.delete')}
                          </Button>
                        </div>
                      ),
                      };
                    })}
                  />
                )}
              </>
            )}
          </Panel>
        </TabPanel>

        <TabPanel id="vaults" current={tab}>
          <Panel title={t('title.choose_a_vault')}>
            <p className="vault-hint">
              {t('text.vaults_are_where_captain_vault_stores_backup')}
            </p>
            <div className="vault-adaptor-grid">
              {VAULTS.map((a) => (
                <button
                  key={a.kind}
                  type="button"
                  className={`vault-adaptor-card${vaultKind === a.kind ? ' is-selected' : ''}`}
                  onClick={() => selectVaultKind(a.kind)}
                >
                  <VaultMark kind={a.kind} />
                  <span className="vault-adaptor-card__name">{a.name}</span>
                  <span className="vault-adaptor-card__hint">{a.hint}</span>
                </button>
              ))}
            </div>

            <div className="vault-form-card">
              <h3>
                Configure {vaultMeta.name}
                <span className="vault-form-card__desc"> — {vaultMeta.description}</span>
              </h3>
              <form onSubmit={createDestination}>
                <Fields>
                  <Field
                    name="display_name"
                    label={t('label.display_name')}
                    help={t('help.friendly_label_shown_on_jobs_and_restore_upd')}
                  >
                    <input value={name} onChange={(e) => setName(e.target.value)} required />
                  </Field>
                  <Field
                    name="path"
                    label={t('label.path')}
                    help={
                      vaultMeta.driver === 's3_compatible'
                        ? t('help.object_key_prefix_inside_the_bucket_where_ar')
                        : vaultMeta.driver === 'local'
                          ? t('help.directory_on_this_appliance_for_vault_archiv')
                          : t('help.remote_directory_on_the_sftp_ssh_host_for_va')
                    }
                  >
                    <input value={path} onChange={(e) => setPath(e.target.value)} required />
                  </Field>
                  {vaultMeta.driver === 's3_compatible' ? (
                    <>
                      <Field
                        name="endpoint"
                        label={t('label.endpoint')}
                        help={t('help.api_endpoint_url_leave_empty_for_amazon_s3_r')}
                      >
                        <input
                          value={endpoint}
                          onChange={(e) => setEndpoint(e.target.value)}
                          placeholder={vaultKind === 'aws' ? t('placeholder.leave_empty_for_aws') : 'https://…'}
                        />
                      </Field>
                      <Field name="bucket" label={t('label.bucket')} help={t('help.bucket_or_container_that_will_hold_complete')}>
                        <input value={bucket} onChange={(e) => setBucket(e.target.value)} required />
                      </Field>
                      <Field name="region" label={t('label.region')} help={t('help.signing_region_for_the_storage_api_for_examp')}>
                        <input value={region} onChange={(e) => setRegion(e.target.value)} />
                      </Field>
                      <Field name="access_key" label={t('label.access_key')} help={t('help.access_key_id_for_this_vault_stored_on_the_a')}>
                        <input value={accessKey} onChange={(e) => setAccessKey(e.target.value)} required />
                      </Field>
                      <Field name="secret" label={t('label.secret')} help={t('help.secret_access_key_stored_encrypted_never_sho')}>
                        <input type="password" value={secret} onChange={(e) => setSecret(e.target.value)} required />
                      </Field>
                    </>
                  ) : null}
                  {vaultMeta.driver === 'sftp' ? (
                    <>
                      <Field name="host" label={t('label.host')} help={t('help.hostname_or_ip_of_the_ssh_sftp_server')}>
                        <input value={sftpHost} onChange={(e) => setSftpHost(e.target.value)} required />
                      </Field>
                      <Field name="port" label={t('label.port')} help={t('help.ssh_sftp_port_default_22')}>
                        <input value={sftpPort} onChange={(e) => setSftpPort(e.target.value)} />
                      </Field>
                      <Field
                        name="username"
                        label={t('label.username')}
                        help={t('help.login_name_on_the_remote_host_defaults_to_ro')}
                      >
                        <input value={sftpUser} onChange={(e) => setSftpUser(e.target.value)} required />
                      </Field>
                      <Field
                        name="ssh_auth"
                        label={t('label.authentication')}
                        help={t('help.prefer_ssh_key_for_unattended_backups_passwo')}
                      >
                        <select
                          value={sshAuth}
                          onChange={(e) => setSshAuth(e.target.value as 'password' | 'key')}
                        >
                          <option value="key">{t('text.ssh_key')}</option>
                          <option value="password">{t('text.password')}</option>
                        </select>
                      </Field>
                      {sshAuth === 'password' ? (
                        <Field name="password" label={t('text.password')} help={t('help.password_for_the_remote_user_stored_encrypte')}>
                          <input type="password" value={secret} onChange={(e) => setSecret(e.target.value)} />
                        </Field>
                      ) : (
                        <>
                          <Field
                            name="private_key"
                            label={t('label.private_key_pem')}
                            help={t('help.paste_the_private_key_contents_stored_encryp')}
                          >
                            <textarea
                              rows={5}
                              value={privateKey}
                              onChange={(e) => setPrivateKey(e.target.value)}
                              placeholder={t('placeholder.begin_openssh_private_key')}
                              style={{ width: '100%', fontFamily: 'ui-monospace, monospace', fontSize: '0.82rem' }}
                            />
                          </Field>
                          <Field
                            name="public_key"
                            label={t('label.public_key')}
                            help={t('help.paste_the_matching_pub_line_or_pem_required')}
                          >
                            <textarea
                              rows={2}
                              value={publicKey}
                              onChange={(e) => setPublicKey(e.target.value)}
                              placeholder={t('placeholder.ssh_ed25519_aaaa_comment')}
                              style={{ width: '100%', fontFamily: 'ui-monospace, monospace', fontSize: '0.82rem' }}
                            />
                          </Field>
                          <Field
                            name="private_key_path"
                            label={t('label.or_private_key_path')}
                            help={t('help.absolute_path_on_this_appliance_for_example')}
                          >
                            <input
                              value={privateKeyPath}
                              onChange={(e) => setPrivateKeyPath(e.target.value)}
                              placeholder="/root/.ssh/id_ed25519"
                            />
                          </Field>
                          <Field
                            name="key_passphrase"
                            label={t('label.key_passphrase')}
                            help={t('help.only_if_the_private_key_is_encrypted_leave_b')}
                          >
                            <input
                              type="password"
                              value={keyPassphrase}
                              onChange={(e) => setKeyPassphrase(e.target.value)}
                            />
                          </Field>
                        </>
                      )}
                    </>
                  ) : null}
                  {vaultMeta.driver === 'local' ? (
                    <p className="vault-hint">{t('text.local_vault_keeps_archives_on_this_appliance')}</p>
                  ) : null}
                </Fields>
                <div className="vault-actions" style={{ marginTop: '0.75rem' }}>
                  <Button type="submit" variant="primary" busy={busyKey === 'save-vault'} disabled={locked}>
                    {t('text.save_vault')}
                  </Button>
                </div>
              </form>
            </div>
          </Panel>

          <Panel title={t('title.configured_vaults')}>
            {destinations.length === 0 ? (
              <EmptyState title={t('title.no_vaults_yet')}>{t('text.save_a_vault_above_to_enable_backups')}</EmptyState>
            ) : (
              <Table
                columns={[
                  { key: 'name', header: t('header.name') },
                  { key: 'provider', header: t('header.provider') },
                  { key: 'path', header: t('label.path') },
                  { key: 'test', header: t('header.last_test') },
                  { key: 'actions', header: '' },
                ]}
                rows={destinations.map((d) => ({
                  key: d.id,
                  name: d.name,
                  provider: providerOf(d),
                  path: d.path || String(d.config?.root ?? d.config?.prefix ?? '—'),
                  test: d.last_test_ok ? t('text.test_ok') : d.last_test_error || '—',
                  actions: (
                    <div className="ax-row-actions">
                      <Button
                        variant="ghost"
                        busy={busyKey === `test-dest:${d.id}`}
                        disabled={locked}
                        onClick={() => void testDestination(d.id)}
                      >
                        {t('text.test_connection')}
                      </Button>
                      <Button
                        variant="danger"
                        busy={busyKey === `delete-dest:${d.id}`}
                        disabled={locked}
                        onClick={() => void deleteDestination(d.id)}
                      >
                        {t('text.remove')}
                      </Button>
                    </div>
                  ),
                }))}
              />
            )}
          </Panel>
        </TabPanel>
      </div>

      {logRunId ? (
        <Modal
          title={t('title.run_logs')}
          eyebrow={logRunMeta ? `${logRunMeta.kind} · ${logRunMeta.status}` : undefined}
          hint={
            logRunMeta && isActiveRun(logRunMeta.status)
              ? t('hint.live_updates_while_this_run_is_queued_or_run')
              : t('hint.snapshot_of_how_this_backup_or_restore_perfo')
          }
          size="lg"
          onClose={closeLogs}
          footer={
            <Button variant="secondary" onClick={closeLogs}>
              {t('text.close')}
            </Button>
          }
        >
          <div className="vault-logs">
            <div className="vault-logs__meta">
              <Badge tone={statusTone(logRunMeta?.status ?? '')}>{logRunMeta?.status ?? '—'}</Badge>
              {logRunMeta?.phase ? <span className="vault-phase">{logRunMeta.phase}</span> : null}
              {logRunMeta && isActiveRun(logRunMeta.status) ? (
                <span className="vault-logs__live">{t('text.live')}</span>
              ) : null}
            </div>
            {logsLoading && logLines.length === 0 ? (
              <p className="vault-hint">{t('text.loading_logs')}</p>
            ) : logLines.length === 0 ? (
              <p className="vault-hint">{t('text.no_log_lines_yet')}</p>
            ) : (
              <pre className="vault-logs__stream" aria-live="polite">
                {logLines
                  .map((line) => {
                    const when = line.t ? formatWhen(line.t) : '';
                    const phase = line.phase ? `[${line.phase}] ` : '';
                    return `${when}  ${phase}${line.msg}`;
                  })
                  .join('\n')}
              </pre>
            )}
          </div>
        </Modal>
      ) : null}
    </Page>
  );
}
