import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { applyGtag } from '@captaincore/gtag';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  Confirm,
  Field,
  Fields,
  Spinner,
  Stepper,
  Toggle,
  useToast,
} from '@captaincore/ui';
import './onboarding.css';

export const routePath = '/setup';

type OnboardingStatus = {
  required: boolean;
  completed: boolean;
  seed_username: string;
  language?: string;
  timezone?: string;
  client_ip?: string | null;
  admin_allow?: string[];
  steps: {
    license: { done: boolean; version?: string; reaccept?: boolean };
    locale: { done: boolean };
    admin: { done: boolean; current_is_seed: boolean };
    tenant: { done: boolean; count: number };
    shield: { done: boolean; reminded: boolean; setup_needed: boolean };
    extension: { done: boolean; skipped: boolean; count: number };
  };
  firewall_nag: boolean;
};

type Props = {
  onContinue?: () => void;
};

type ApplyState = 'wait' | 'run' | 'ok' | 'fail' | 'skip';

type ApplyRow = {
  id: string;
  state: ApplyState;
  detail: string;
};

/** Align with Captain Shield allow-list codes. */
const COUNTRIES: { code: string; label: string }[] = [
  { code: 'AF', label: 'Afghanistan' },
  { code: 'AL', label: 'Albania' },
  { code: 'DZ', label: 'Algeria' },
  { code: 'AR', label: 'Argentina' },
  { code: 'AU', label: 'Australia' },
  { code: 'AT', label: 'Austria' },
  { code: 'BD', label: 'Bangladesh' },
  { code: 'BE', label: 'Belgium' },
  { code: 'BR', label: 'Brazil' },
  { code: 'BG', label: 'Bulgaria' },
  { code: 'CA', label: 'Canada' },
  { code: 'CL', label: 'Chile' },
  { code: 'CN', label: 'China' },
  { code: 'CO', label: 'Colombia' },
  { code: 'HR', label: 'Croatia' },
  { code: 'CZ', label: 'Czechia' },
  { code: 'DK', label: 'Denmark' },
  { code: 'EG', label: 'Egypt' },
  { code: 'EE', label: 'Estonia' },
  { code: 'FI', label: 'Finland' },
  { code: 'FR', label: 'France' },
  { code: 'DE', label: 'Germany' },
  { code: 'GH', label: 'Ghana' },
  { code: 'GR', label: 'Greece' },
  { code: 'HK', label: 'Hong Kong' },
  { code: 'HU', label: 'Hungary' },
  { code: 'IN', label: 'India' },
  { code: 'ID', label: 'Indonesia' },
  { code: 'IE', label: 'Ireland' },
  { code: 'IL', label: 'Israel' },
  { code: 'IT', label: 'Italy' },
  { code: 'JP', label: 'Japan' },
  { code: 'KE', label: 'Kenya' },
  { code: 'KR', label: 'South Korea' },
  { code: 'MY', label: 'Malaysia' },
  { code: 'MX', label: 'Mexico' },
  { code: 'NL', label: 'Netherlands' },
  { code: 'NZ', label: 'New Zealand' },
  { code: 'NG', label: 'Nigeria' },
  { code: 'NO', label: 'Norway' },
  { code: 'PK', label: 'Pakistan' },
  { code: 'PE', label: 'Peru' },
  { code: 'PH', label: 'Philippines' },
  { code: 'PL', label: 'Poland' },
  { code: 'PT', label: 'Portugal' },
  { code: 'RO', label: 'Romania' },
  { code: 'RU', label: 'Russia' },
  { code: 'SA', label: 'Saudi Arabia' },
  { code: 'SG', label: 'Singapore' },
  { code: 'ZA', label: 'South Africa' },
  { code: 'ES', label: 'Spain' },
  { code: 'SE', label: 'Sweden' },
  { code: 'CH', label: 'Switzerland' },
  { code: 'TW', label: 'Taiwan' },
  { code: 'TH', label: 'Thailand' },
  { code: 'TR', label: 'Türkiye' },
  { code: 'UA', label: 'Ukraine' },
  { code: 'AE', label: 'United Arab Emirates' },
  { code: 'GB', label: 'United Kingdom' },
  { code: 'US', label: 'United States' },
  { code: 'VN', label: 'Vietnam' },
];

const LOCALES = [
  { id: 'en', label: 'English' },
  { id: 'es', label: 'Español' },
  { id: 'de', label: 'Deutsch' },
  { id: 'fr', label: 'Français' },
  { id: 'it', label: 'Italiano' },
  { id: 'pt-BR', label: 'Português (Brasil)' },
  { id: 'zh-CN', label: '中文' },
];

function slugify(name: string): string {
  return name
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 64);
}

function isPrivateV4(ip: string): boolean {
  const v4 = ip.trim().match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
  if (!v4) {
    return false;
  }
  const a = Number(v4[1]);
  const b = Number(v4[2]);
  return a === 10 || (a === 192 && b === 168) || (a === 172 && b >= 16 && b <= 31);
}

/** Prefer LAN /24 allow so neighboring hosts on the same private network stay reachable. */
function clientSubnet(ip: string | null | undefined): string | null {
  if (!ip) {
    return null;
  }
  const v4 = ip.trim().match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
  if (v4 && isPrivateV4(ip)) {
    return `${Number(v4[1])}.${Number(v4[2])}.${Number(v4[3])}.0/24`;
  }
  return null;
}

function operatorAllowEntries(ip: string | null | undefined): string[] {
  if (!ip) {
    return [];
  }
  const exact = ip.trim().toLowerCase();
  const entries = [exact];
  const subnet = clientSubnet(exact);
  if (subnet && subnet !== exact) {
    entries.push(subnet);
  }
  return entries;
}

function looksLikeIpOrCidr(value: string): boolean {
  const v = value.trim().toLowerCase();
  if (/^(?:\d{1,3}\.){3}\d{1,3}(?:\/(?:3[0-2]|[12]?\d))?$/.test(v)) {
    return true;
  }
  if (/^[0-9a-f:]+(?:\/(?:12[0-8]|1[01]\d|[1-9]?\d))?$/i.test(v) && v.includes(':')) {
    return true;
  }
  return false;
}

const TIMEZONES = [
  'UTC',
  'America/New_York',
  'America/Chicago',
  'America/Denver',
  'America/Los_Angeles',
  'Europe/London',
  'Europe/Berlin',
  'Europe/Paris',
  'Asia/Kolkata',
  'Asia/Dubai',
  'Asia/Singapore',
  'Australia/Sydney',
];

const WIZARD_STEP_KEY = 'captain_onboarding_step';
const SETUP_LOGIN_KEY = 'captain-setup-login';
const REMEMBER_LOGIN_KEY = 'captain-remember-login';

function readWizardStep(): number | null {
  try {
    const raw = window.sessionStorage.getItem(WIZARD_STEP_KEY);
    if (raw === null) {
      return null;
    }
    const n = Number(raw);
    return Number.isInteger(n) && n >= 0 && n <= 6 ? n : null;
  } catch {
    return null;
  }
}

function writeWizardStep(step: number): void {
  try {
    window.sessionStorage.setItem(WIZARD_STEP_KEY, String(step));
  } catch {
    /* private mode */
  }
}

function clearWizardSession(): void {
  try {
    window.sessionStorage.removeItem(WIZARD_STEP_KEY);
  } catch {
    /* private mode */
  }
}

function shieldApplyStillLoading(data: Record<string, unknown>): boolean {
  const text = formatApiError(data, '').toLowerCase();
  return text.includes('did not finish') || text.includes('not confirmed') || text.includes('country filter');
}

function rememberSetupLogin(username: string): void {
  try {
    window.localStorage.removeItem(REMEMBER_LOGIN_KEY);
    if (username !== '') {
      window.sessionStorage.setItem(SETUP_LOGIN_KEY, username);
    }
  } catch {
    /* private mode */
  }
}

export function OnboardingPage({ onContinue }: Props) {
  const t = useT('onboarding');
  const toast = useToast();
  const [status, setStatus] = useState<OnboardingStatus | null>(null);
  const [step, setStepState] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [confirmRemind, setConfirmRemind] = useState(false);
  const [shieldChoice, setShieldChoice] = useState<'apply' | 'remind'>('apply');
  const [extPlan, setExtPlan] = useState<'one' | 'range' | 'skip' | null>(null);
  const [applying, setApplying] = useState(false);
  const [applyDone, setApplyDone] = useState(false);
  const [progress, setProgress] = useState<ApplyRow[]>([]);

  function goTo(next: number): void {
    const clamped = Math.max(0, Math.min(6, next));
    writeWizardStep(clamped);
    setStepState(clamped);
  }

  const [licenseText, setLicenseText] = useState('');
  const [licenseAccepted, setLicenseAccepted] = useState(false);

  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordVisible, setPasswordVisible] = useState(false);
  const [confirmPasswordVisible, setConfirmPasswordVisible] = useState(false);
  const [language, setLanguage] = useState('en');
  const [timezone, setTimezone] = useState('UTC');

  const [tenantName, setTenantName] = useState('');
  const [slug, setSlug] = useState('');
  const [slugTouched, setSlugTouched] = useState(false);
  const [sipDomain, setSipDomain] = useState('');
  const [shortCode, setShortCode] = useState('10');

  const [countries, setCountries] = useState<string[]>([]);
  const [countryQuery, setCountryQuery] = useState('');
  const [adminAllow, setAdminAllow] = useState<string[]>([]);
  const [allowDraft, setAllowDraft] = useState('');
  const [allowSeeded, setAllowSeeded] = useState(false);
  const [extMode, setExtMode] = useState<'one' | 'range'>('one');
  const [extNumber, setExtNumber] = useState('1001');
  const [extName, setExtName] = useState('');
  const [expressStart, setExpressStart] = useState('1001');
  const [expressEnd, setExpressEnd] = useState('1005');
  const [expressPrefix, setExpressPrefix] = useState('User');
  const [expressSip, setExpressSip] = useState('');
  const [expressSipSameUser, setExpressSipSameUser] = useState(false);
  const [vmEnabled, setVmEnabled] = useState(true);
  const [vmPin, setVmPin] = useState('{number}');
  const [vmEmailMode, setVmEmailMode] = useState('off');
  const [vmAttachFormat, setVmAttachFormat] = useState('wav');

  const steps = useMemo(
    () => [
      { id: 'license', title: t('step.license') },
      { id: 'locale', title: t('step.locale') },
      { id: 'admin', title: t('step.admin') },
      { id: 'shield', title: t('step.shield') },
      { id: 'tenant', title: t('step.tenant') },
      { id: 'extension', title: t('step.extension') },
      { id: 'done', title: t('step.done') },
    ],
    [t],
  );

  useEffect(() => {
    const setupStep = steps[step]?.id ?? 'license';
    let cancelled = false;
    void (async () => {
      const res = await api('GET', '/api/v1/telemetry/snapshot');
      if (cancelled || !res.ok) {
        return;
      }
      applyGtag(
        {
          enabled: Boolean(res.data.enabled),
          measurement_id: typeof res.data.measurement_id === 'string' ? res.data.measurement_id : '',
          os: typeof res.data.os === 'string' ? res.data.os : '',
          tenants: typeof res.data.tenants === 'number' ? res.data.tenants : 0,
          users: typeof res.data.users === 'number' ? res.data.users : 0,
        },
        '/setup',
        { setupStep },
      );
    })();
    return () => {
      cancelled = true;
    };
  }, [step, steps]);

  const filteredCountries = useMemo(() => {
    const q = countryQuery.trim().toLowerCase();
    if (!q) {
      return COUNTRIES;
    }
    return COUNTRIES.filter(
      (c) => c.label.toLowerCase().includes(q) || c.code.toLowerCase().includes(q),
    );
  }, [countryQuery]);

  const selectedRows = useMemo(
    () => COUNTRIES.filter((c) => countries.includes(c.code)),
    [countries],
  );

  useEffect(() => {
    void (async () => {
      const res = await api('GET', '/api/v1/onboarding/status');
      if (!res.ok) {
        return;
      }
      const next = res.data.onboarding as OnboardingStatus;
      setStatus(next);
      const lic = await api('GET', '/api/v1/onboarding/license');
      if (lic.ok && typeof lic.data.text === 'string') {
        setLicenseText(lic.data.text);
      }
      if (next.steps?.license?.done) {
        setLicenseAccepted(true);
      }
      if (typeof next.language === 'string' && next.language !== '') {
        setLanguage(next.language);
      }
      if (typeof next.timezone === 'string' && next.timezone !== '') {
        setTimezone(next.timezone);
      }
      if (next.steps?.license?.reaccept) {
        // Setup is finished; only the updated terms need accepting.
        goTo(0);
        return;
      }
      // Linear wizard only: resume the saved cursor, otherwise start at Locale.
      // Never skip ahead from per-step "done" flags - restart means walk every step.
      goTo(readWizardStep() ?? 0);
    })();
  }, []);

  useEffect(() => {
    if (allowSeeded) {
      return;
    }
    const fromStatus = (status?.admin_allow ?? []).map((row) => row.trim().toLowerCase()).filter(Boolean);
    if (fromStatus.length > 0) {
      setAdminAllow(fromStatus);
      setAllowSeeded(true);
      return;
    }
    const seeded = operatorAllowEntries(status?.client_ip);
    if (seeded.length > 0) {
      setAdminAllow(seeded);
      setAllowSeeded(true);
    }
  }, [status?.admin_allow, status?.client_ip, allowSeeded]);

  function goToLogin(): void {
    if (onContinue) {
      onContinue();
      return;
    }
    window.location.assign('/login');
  }

  function onSaveLocale(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (language.trim() === '' || timezone.trim() === '') {
      setError(t('error.locale_failed'));
      return;
    }
    goTo(2);
  }

  async function onAcceptLicense(event: FormEvent): Promise<void> {
    event.preventDefault();
    setError(null);
    if (!licenseAccepted) {
      setError(t('error.license_required'));
      return;
    }
    setBusy(true);
    const res = await api('POST', '/api/v1/onboarding/license', { accepted: true });
    setBusy(false);
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? res.data.message : t('error.license_failed'));
      return;
    }
    const reaccept = Boolean(status?.steps.license.reaccept);
    setStatus(res.data.onboarding as OnboardingStatus);
    toast.success(t('toast.license_accepted'));
    if (reaccept) {
      clearWizardSession();
      window.location.assign('/');
      return;
    }
    goTo(1);
  }

  function onCreateAdmin(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (status?.steps.admin.done) {
      goTo(3);
      return;
    }
    if (username.trim().toLowerCase() === 'captain') {
      setError(t('error.reserved_username'));
      return;
    }
    if (username.trim() === '') {
      setError(t('error.username_required'));
      return;
    }
    if (password !== confirmPassword) {
      setError(t('error.password_mismatch'));
      return;
    }
    goTo(3);
  }

  function onApplyShield(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (adminAllow.length === 0) {
      setError(t('error.allow_required'));
      return;
    }
    if (countries.length === 0) {
      setError(t('error.countries_required'));
      return;
    }
    setShieldChoice('apply');
    goTo(4);
  }

  function addAllowEntry(): void {
    const raw = allowDraft.trim();
    if (raw === '') {
      return;
    }
    if (!looksLikeIpOrCidr(raw)) {
      setError(t('error.allow_invalid'));
      return;
    }
    const normalized = raw.toLowerCase();
    setError(null);
    setAdminAllow((prev) => (prev.includes(normalized) ? prev : [...prev, normalized]));
    setAllowDraft('');
  }

  function removeAllowEntry(entry: string): void {
    setAdminAllow((prev) => prev.filter((row) => row !== entry));
  }

  function onRemind(): void {
    setConfirmRemind(false);
    setError(null);
    setShieldChoice('remind');
    goTo(4);
  }

  function onCreateTenant(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (status?.steps.tenant.done) {
      goTo(5);
      return;
    }
    if (tenantName.trim() === '' || (slug.trim() || slugify(tenantName)) === '' || shortCode.trim() === '') {
      setError(t('error.tenant_create_failed'));
      return;
    }
    goTo(5);
  }

  function rangeSize(): number {
    const start = Number(expressStart);
    const end = Number(expressEnd);
    if (!Number.isFinite(start) || !Number.isFinite(end)) {
      return 0;
    }
    return Math.max(0, end - start + 1);
  }

  function validateRange(): string | null {
    const start = Number(expressStart);
    const end = Number(expressEnd);
    if (
      !Number.isInteger(start) ||
      !Number.isInteger(end) ||
      expressStart.trim().length < 3 ||
      expressEnd.trim().length < 3 ||
      expressStart.trim().length > 8 ||
      expressEnd.trim().length > 8 ||
      end < start
    ) {
      return t('error.range_bounds');
    }
    if (end - start + 1 > 50) {
      return t('error.range_max');
    }
    return null;
  }

  function expandPinTemplate(template: string, number: string): string {
    const digits = number.replace(/\D/g, '');
    const reverse = digits.split('').reverse().join('');
    const rand4 = String(Math.floor(Math.random() * 10000)).padStart(4, '0');
    const rand6 = String(Math.floor(Math.random() * 1000000)).padStart(6, '0');
    return template
      .replaceAll('{number}', digits)
      .replaceAll('{ext}', digits)
      .replaceAll('{reverse}', reverse)
      .replaceAll('{last4}', digits.slice(-4))
      .replaceAll('{last3}', digits.slice(-3))
      .replaceAll('{last2}', digits.slice(-2))
      .replaceAll('{rand4}', rand4)
      .replaceAll('{rand6}', rand6);
  }

  function onCreateExtension(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (!/^[0-9]{3,8}$/.test(extNumber.trim())) {
      setError(t('error.range_bounds'));
      return;
    }
    setExtPlan('one');
    goTo(6);
  }

  async function onCreateRange(event: FormEvent): Promise<void> {
    event.preventDefault();
    setError(null);
    const invalid = validateRange();
    if (invalid) {
      setError(invalid);
      return;
    }
    setExtPlan('range');
    goTo(6);
  }

  function onSkipExtension(): void {
    setError(null);
    setExtPlan('skip');
    goTo(6);
  }

  function freshProgress(): ApplyRow[] {
    return [
      { id: 'locale', state: 'wait', detail: '' },
      { id: 'admin', state: 'wait', detail: '' },
      { id: 'shield', state: 'wait', detail: '' },
      { id: 'tenant', state: 'wait', detail: '' },
      { id: 'extension', state: 'wait', detail: '' },
      { id: 'asterisk', state: 'wait', detail: '' },
      { id: 'finish', state: 'wait', detail: '' },
    ];
  }

  function mark(id: string, state: ApplyState, detail = ''): void {
    setProgress((rows) => rows.map((row) => (row.id === id ? { ...row, state, detail } : row)));
  }

  async function selectFirstTenant(): Promise<void> {
    const list = await api('GET', '/api/v1/tenants');
    const tenants = Array.isArray(list.data.tenants) ? list.data.tenants : [];
    const first = tenants[0] as { id?: string } | undefined;
    if (typeof first?.id === 'string' && first.id !== '') {
      await api('POST', '/api/v1/tenants/select', { tenant_id: first.id });
    }
  }

  async function runApply(): Promise<void> {
    setError(null);
    setApplying(true);
    setApplyDone(false);
    setProgress(freshProgress());
    let failed = false;
    let loginName = username.trim();

    mark('locale', 'run');
    const localeRes = await api('POST', '/api/v1/onboarding/locale', { language, timezone });
    if (localeRes.ok) {
      mark('locale', 'ok');
    } else {
      failed = true;
      mark('locale', 'fail', formatApiError(localeRes.data, t('error.locale_failed')));
    }

    if (status?.steps.admin.done) {
      mark('admin', 'ok');
    } else {
      mark('admin', 'run');
      const adminRes = await api('POST', '/api/v1/onboarding/replace-admin', {
        username: username.trim(),
        email: email.trim() || null,
        password,
      });
      if (!adminRes.ok) {
        mark('admin', 'fail', formatApiError(adminRes.data, t('error.username_required')));
        mark('shield', 'skip');
        mark('tenant', 'skip');
        mark('extension', 'skip');
        mark('asterisk', 'skip');
        mark('finish', 'skip');
        setApplying(false);
        return;
      }
      mark('admin', 'ok');
      if (adminRes.data.onboarding && typeof adminRes.data.onboarding === 'object') {
        setStatus(adminRes.data.onboarding as OnboardingStatus);
      }
      loginName = username.trim();
    }

    if (shieldChoice === 'remind') {
      mark('shield', 'run');
      const remindRes = await api('POST', '/api/v1/onboarding/remind-shield', {});
      if (remindRes.ok) {
        mark('shield', 'skip', t('apply.shield_later'));
      } else {
        failed = true;
        mark('shield', 'fail', formatApiError(remindRes.data, t('apply.shield_failed')));
      }
    } else {
      mark('shield', 'run');
      const shieldRes = await api('POST', '/api/v1/onboarding/shield-setup', {
        admin_ips: adminAllow,
        countries,
      });
      if (shieldRes.ok || shieldApplyStillLoading(shieldRes.data)) {
        mark('shield', 'ok', t('apply.shield_countries'));
      } else {
        failed = true;
        mark('shield', 'fail', formatApiError(shieldRes.data, t('apply.shield_failed')));
        await api('POST', '/api/v1/onboarding/remind-shield', {});
      }
    }

    if (status?.steps.tenant.done) {
      mark('tenant', 'ok');
      await selectFirstTenant();
    } else {
      mark('tenant', 'run');
      const tenantRes = await api('POST', '/api/v1/tenants', {
        name: tenantName.trim(),
        slug: slug.trim() || slugify(tenantName),
        sip_domain: sipDomain.trim() || undefined,
        short_code: shortCode.trim() || undefined,
        max_users: 20,
        max_extensions: 20,
        max_devices: 20,
        max_concurrent_calls: 4,
      });
      if (!tenantRes.ok) {
        failed = true;
        mark('tenant', 'fail', formatApiError(tenantRes.data, t('error.tenant_create_failed')));
      } else {
        const tenantId = (tenantRes.data.tenant as { id?: string } | undefined)?.id;
        if (tenantId) {
          await api('POST', '/api/v1/tenants/select', { tenant_id: tenantId });
        } else {
          await selectFirstTenant();
        }
        mark('tenant', 'ok');
      }
    }

    if (extPlan === 'skip' || extPlan === null) {
      mark('extension', 'run');
      const skipRes = await api('POST', '/api/v1/onboarding/skip-extension', {});
      mark('extension', skipRes.ok ? 'skip' : 'fail', skipRes.ok ? '' : formatApiError(skipRes.data, t('apply.extension_failed')));
      if (!skipRes.ok) {
        failed = true;
      }
    } else if (status?.steps.extension.done) {
      mark('extension', 'ok');
    } else if (extPlan === 'one') {
      mark('extension', 'run');
      const pin = vmEnabled ? (vmPin.trim() === '' ? extNumber.trim() : expandPinTemplate(vmPin, extNumber.trim())) : '';
      const extRes = await api('POST', '/api/v1/extensions', {
        number: extNumber.trim(),
        display_name: extName.trim() || extNumber.trim(),
        vm_enabled: vmEnabled,
        vm_pin: pin,
        vm_email_mode: vmEnabled ? vmEmailMode : 'off',
        vm_attach_format: vmEnabled && vmEmailMode === 'attach' ? vmAttachFormat : 'wav',
      });
      if (extRes.ok) {
        mark('extension', 'ok');
      } else {
        failed = true;
        mark('extension', 'fail', formatApiError(extRes.data, t('apply.extension_failed')));
      }
    } else {
      mark('extension', 'run');
      const rangeRes = await api('POST', '/api/v1/extensions/bulk', {
        start: Number(expressStart),
        end: Number(expressEnd),
        name_prefix: expressPrefix.trim() || 'User',
        vm_enabled: vmEnabled,
        vm_pin: vmEnabled ? vmPin.trim() || '{number}' : '',
        vm_email_mode: vmEnabled ? vmEmailMode : 'off',
        vm_attach_format: vmEnabled && vmEmailMode === 'attach' ? vmAttachFormat : 'wav',
        sip_secret: expressSip.trim(),
        sip_same_as_user_password: expressSipSameUser,
      });
      if (rangeRes.ok) {
        mark('extension', 'ok');
      } else {
        failed = true;
        mark('extension', 'fail', formatApiError(rangeRes.data, t('apply.extension_failed')));
      }
    }

    mark('asterisk', 'run');
    const applyRes = await api('POST', '/api/v1/asterisk/apply', {});
    if (applyRes.ok) {
      mark('asterisk', 'ok');
    } else {
      failed = true;
      mark('asterisk', 'fail', formatApiError(applyRes.data, t('apply.asterisk_failed')));
    }

    mark('finish', 'run');
    const doneRes = await api('POST', '/api/v1/onboarding/complete', {});
    if (!doneRes.ok) {
      mark('finish', 'fail', formatApiError(doneRes.data, t('toast.complete_failed')));
      setApplying(false);
      return;
    }
    mark('finish', 'ok');
    if (doneRes.data.onboarding && typeof doneRes.data.onboarding === 'object') {
      setStatus(doneRes.data.onboarding as OnboardingStatus);
    }
    const signedIn = typeof doneRes.data.login_username === 'string' ? doneRes.data.login_username : loginName;
    clearWizardSession();
    rememberSetupLogin(signedIn);
    setApplying(false);
    setApplyDone(true);
    if (!failed) {
      goToLogin();
    }
  }

  async function retrySignOut(): Promise<void> {
    setApplying(true);
    mark('finish', 'run', '');
    const doneRes = await api('POST', '/api/v1/onboarding/complete', {});
    setApplying(false);
    if (!doneRes.ok) {
      mark('finish', 'fail', formatApiError(doneRes.data, t('toast.complete_failed')));
      return;
    }
    mark('finish', 'ok');
    const signedIn = typeof doneRes.data.login_username === 'string' ? doneRes.data.login_username : username.trim();
    clearWizardSession();
    rememberSetupLogin(signedIn);
    setApplyDone(true);
    if (!progress.some((row) => row.id !== 'finish' && row.state === 'fail')) {
      goToLogin();
    }
  }

  async function onRestartFromDone(): Promise<void> {
    setBusy(true);
    setError(null);
    const res = await api('POST', '/api/v1/onboarding/restart', {});
    setBusy(false);
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? res.data.message : t('msg.restart_failed'));
      return;
    }
    const next = res.data.onboarding as OnboardingStatus;
    setStatus(next);
    clearWizardSession();
    goTo(0);
    toast.success(t('toast.restarted'));
  }

  function toggleCountry(code: string): void {
    setCountries((prev) => (prev.includes(code) ? prev.filter((c) => c !== code) : [...prev, code]));
  }

  return (
    <div className="onboarding-page">
      <div className="onboarding-shell">
        <header className="onboarding-brand">
          <img src="/brand/logo-mark.png" alt="" className="onboarding-mark" />
          <div className="onboarding-brand-text">
            <strong>{t('text.captainpbx')}</strong>
            <span>{t('page.brand_tag')}</span>
          </div>
        </header>

        <Stepper steps={steps} current={step} />

        {error ? (
          <Alert tone="danger">{error}</Alert>
        ) : null}

        {step === 0 ? (
          <form className="onboarding-card" onSubmit={(e) => void onAcceptLicense(e)}>
            <h1>{t('page.license_title')}</h1>
            <p className="onboarding-lede">
              {status?.steps.license.reaccept ? t('page.license_updated') : t('page.license_lede')}
            </p>
            <pre className="onboarding-license" tabIndex={0}>
              {licenseText || t('page.license_loading')}
            </pre>
            <label className="onboarding-license-check">
              <input
                type="checkbox"
                checked={licenseAccepted}
                onChange={(e) => setLicenseAccepted(e.target.checked)}
                disabled={busy}
              />
              <span>{t('label.license_accept')}</span>
            </label>
            <div className="onboarding-actions">
              {status?.steps.license.done ? (
                <Button type="button" variant="primary" onClick={() => goTo(1)} disabled={busy}>
                  {t('action.continue')}
                </Button>
              ) : (
                <Button type="submit" variant="primary" disabled={busy || !licenseAccepted}>
                  {t('action.continue')}
                </Button>
              )}
            </div>
          </form>
        ) : null}

        {step === 1 ? (
          <form className="onboarding-card" onSubmit={(e) => void onSaveLocale(e)}>
            <div className="onboarding-welcome">
              <h1>{t('page.welcome_title')}</h1>
              <p className="onboarding-tagline">{t('page.welcome_tagline')}</p>
              <p className="onboarding-lede">{t('page.welcome_lede')}</p>
            </div>
            <h2 className="onboarding-step-heading">{t('page.locale_title')}</h2>
            <p className="onboarding-lede">{t('page.locale_lede')}</p>
            <Fields>
              <Field name="language" label={t('label.language')} help={t('help.language')}>
                <select value={language} onChange={(e) => setLanguage(e.target.value)}>
                  {LOCALES.map((loc) => (
                    <option key={loc.id} value={loc.id}>
                      {loc.label}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="timezone" label={t('label.timezone')} help={t('help.timezone')}>
                <select value={timezone} onChange={(e) => setTimezone(e.target.value)}>
                  {(TIMEZONES.includes(timezone) ? TIMEZONES : [...TIMEZONES, timezone]).map((tz) => (
                    <option key={tz} value={tz}>
                      {tz}
                    </option>
                  ))}
                </select>
              </Field>
            </Fields>
            <div className="onboarding-actions">
              <Button type="button" variant="secondary" onClick={() => goTo(0)} disabled={busy}>
                {t('action.back')}
              </Button>
              {status?.steps.locale.done ? (
                <Button type="button" variant="primary" onClick={() => goTo(2)} disabled={busy}>
                  {t('action.continue')}
                </Button>
              ) : (
                <Button type="submit" variant="primary" disabled={busy}>
                  {t('action.continue')}
                </Button>
              )}
            </div>
          </form>
        ) : null}

        {step === 2 ? (
          <form className="onboarding-card" onSubmit={(e) => void onCreateAdmin(e)}>
            <h1>{t('step.admin')}</h1>
            <p className="ax-help-text">{t('help.seed_retire')}</p>
            <Fields>
              <Field name="username" label={t('label.username')} help={t('help.username')}>
                <input
                  value={username}
                  autoComplete="username"
                  onChange={(e) => setUsername(e.target.value)}
                  required={!status?.steps.admin.done}
                />
              </Field>
              <Field name="email" label={t('label.email')} help={t('help.email')}>
                <input
                  type="email"
                  value={email}
                  autoComplete="email"
                  onChange={(e) => setEmail(e.target.value)}
                />
              </Field>
              <Field name="password" label={t('label.password')} help={t('help.admin_password')}>
                <div className="ax-actions-inline">
                  <input
                    type={passwordVisible ? 'text' : 'password'}
                    value={password}
                    autoComplete="new-password"
                    spellCheck={false}
                    onChange={(e) => setPassword(e.target.value)}
                    required={!status?.steps.admin.done}
                    minLength={10}
                  />
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() => setPasswordVisible((v) => !v)}
                  >
                    {passwordVisible ? t('action.hide') : t('action.show')}
                  </Button>
                </div>
              </Field>
              <Field name="confirm_password" label={t('label.confirm_password')} help={t('help.confirm_password')}>
                <div className="ax-actions-inline">
                  <input
                    type={confirmPasswordVisible ? 'text' : 'password'}
                    value={confirmPassword}
                    autoComplete="new-password"
                    spellCheck={false}
                    onChange={(e) => setConfirmPassword(e.target.value)}
                    required={!status?.steps.admin.done}
                    minLength={10}
                  />
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() => setConfirmPasswordVisible((v) => !v)}
                  >
                    {confirmPasswordVisible ? t('action.hide') : t('action.show')}
                  </Button>
                </div>
              </Field>
            </Fields>
            <div className="onboarding-actions">
              <Button type="button" variant="secondary" onClick={() => goTo(1)} disabled={busy}>
                {t('action.back')}
              </Button>
              <Button type="submit" variant="primary" disabled={busy || applying}>
                {t('action.continue')}
              </Button>
            </div>
          </form>
        ) : null}

        {step === 3 ? (
          <form className="onboarding-card" onSubmit={(e) => void onApplyShield(e)}>
            <h1>{t('page.shield_title')}</h1>
            <p className="onboarding-lede">{t('page.shield_lede')}</p>
            <p className="onboarding-callout">{t('page.shield_default')}</p>

            <div className="onboarding-options">
              <div className="onboarding-option">
                <p className="onboarding-option-title">{t('page.shield_option_ip')}</p>
                <p className="ax-help-text">{t('help.admin_allow')}</p>
                {status?.client_ip ? (
                  <p className="onboarding-ip-hint">
                    {t('help.client_subnet')
                      .replace('{{ip}}', status.client_ip)
                      .replace('{{subnet}}', clientSubnet(status.client_ip) ?? status.client_ip)}
                  </p>
                ) : null}
                <div className="onboarding-allow-add">
                  <input
                    value={allowDraft}
                    onChange={(e) => setAllowDraft(e.target.value)}
                    placeholder={t('label.allow_placeholder')}
                    aria-label={t('label.allow_entry')}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter') {
                        e.preventDefault();
                        addAllowEntry();
                      }
                    }}
                    disabled={busy}
                  />
                  <Button type="button" variant="secondary" onClick={() => addAllowEntry()} disabled={busy}>
                    {t('action.add_allow')}
                  </Button>
                </div>
                {adminAllow.length === 0 ? (
                  <p className="ax-help-text">{t('help.allow_empty')}</p>
                ) : (
                  <ul className="onboarding-allow-list">
                    {adminAllow.map((entry) => (
                      <li key={entry}>
                        <code>{entry}</code>
                        <button
                          type="button"
                          aria-label={t('aria_label.remove', { entry: String(entry) })}
                          onClick={() => removeAllowEntry(entry)}
                          disabled={busy}
                        >
                          ×
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="onboarding-option">
                <p className="onboarding-option-title">{t('page.shield_option_countries')}</p>
                <Field name="countries" label={t('label.countries')} help={t('help.countries')}>
                  <div className="onboarding-country-toolbar">
                    <input
                      type="search"
                      value={countryQuery}
                      onChange={(e) => setCountryQuery(e.target.value)}
                      placeholder={t('label.country_search')}
                      aria-label={t('label.country_search')}
                      disabled={busy}
                    />
                    {countries.length > 0 ? (
                      <Button type="button" variant="ghost" onClick={() => setCountries([])} disabled={busy}>
                        {t('countries.clear')}
                      </Button>
                    ) : null}
                  </div>
                  <div className="onboarding-country-meta">
                    <span>
                      {countries.length === 0
                        ? t('countries.none_selected')
                        : t('countries.selected').replace('{{count}}', String(countries.length))}
                    </span>
                  </div>
                  {selectedRows.length > 0 ? (
                    <div className="onboarding-selected" aria-label={t('label.countries')}>
                      {selectedRows.map((c) => (
                        <span key={c.code} className="onboarding-chip">
                          {c.label}
                          <button type="button" aria-label={t('aria_label.remove_2', { code: String(c.code) })} onClick={() => toggleCountry(c.code)}>
                            ×
                          </button>
                        </span>
                      ))}
                    </div>
                  ) : null}
                  <div className="onboarding-country-table" role="list">
                    <div className="onboarding-country-head">
                      <span>{t('label.country_name')}</span>
                      <span>{t('label.allow')}</span>
                    </div>
                    {filteredCountries.length === 0 ? (
                      <p className="onboarding-empty">{t('countries.empty_search')}</p>
                    ) : (
                      filteredCountries.map((c) => {
                        const checked = countries.includes(c.code);
                        return (
                          <label
                            key={c.code}
                            className={`onboarding-country-row${checked ? ' is-checked' : ''}`}
                            role="listitem"
                          >
                            <span className="onboarding-country-name">
                              {c.label}
                              <span className="onboarding-country-code">{c.code}</span>
                            </span>
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() => toggleCountry(c.code)}
                              disabled={busy}
                              aria-label={c.label}
                            />
                          </label>
                        );
                      })
                    )}
                  </div>
                </Field>
              </div>
            </div>

            <div className="onboarding-actions">
              <Button type="button" variant="secondary" onClick={() => goTo(2)} disabled={busy}>
                {t('action.back')}
              </Button>
              {status?.steps.shield.done ? (
                <Button type="button" variant="primary" onClick={() => goTo(4)} disabled={busy}>
                  {t('action.continue')}
                </Button>
              ) : (
                <>
                  <Button type="button" variant="ghost" onClick={() => setConfirmRemind(true)} disabled={busy}>
                    {t('action.remind_me')}
                  </Button>
                  <Button type="submit" variant="primary" disabled={busy}>
                    {t('action.continue')}
                  </Button>
                </>
              )}
            </div>
          </form>
        ) : null}

        {step === 4 ? (
          <form className="onboarding-card" onSubmit={(e) => void onCreateTenant(e)}>
            <h1>{t('page.tenant_title')}</h1>
            <p className="onboarding-lede">{t('page.tenant_lede')}</p>
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.name')}>
                <input
                  value={tenantName}
                  onChange={(e) => {
                    const next = e.target.value;
                    setTenantName(next);
                    if (!slugTouched) {
                      setSlug(slugify(next));
                    }
                  }}
                  required={!status?.steps.tenant.done}
                />
              </Field>
              <Field name="slug" label={t('label.slug')} help={t('help.slug')}>
                <input
                  value={slug}
                  onChange={(e) => {
                    setSlugTouched(true);
                    setSlug(e.target.value);
                  }}
                  required={!status?.steps.tenant.done}
                />
              </Field>
              <Field name="sip_domain" label={t('label.sip_domain')} help={t('help.sip_domain')}>
                <input value={sipDomain} onChange={(e) => setSipDomain(e.target.value)} placeholder="example.local" />
              </Field>
              <Field name="short_code" label={t('label.short_code')} help={t('help.short_code')}>
                <input
                  value={shortCode}
                  onChange={(e) => setShortCode(e.target.value)}
                  required={!status?.steps.tenant.done}
                />
              </Field>
            </Fields>
            <div className="onboarding-actions">
              <Button type="button" variant="secondary" onClick={() => goTo(3)} disabled={busy}>
                {t('action.back')}
              </Button>
              {status?.steps.tenant.done ? (
                <Button type="button" variant="primary" onClick={() => goTo(5)} disabled={busy}>
                  {t('action.continue')}
                </Button>
              ) : (
                <Button type="submit" variant="primary" disabled={busy}>
                  {t('action.continue')}
                </Button>
              )}
            </div>
          </form>
        ) : null}

        {step === 5 ? (
          <div className="onboarding-card">
            <h1>{t('page.extension_title')}</h1>
            <p className="onboarding-lede">{t('page.extension_lede')}</p>

            <div className="onboarding-mode" role="radiogroup" aria-label={t('label.extension_mode')}>
              <button
                type="button"
                className={`onboarding-mode-btn${extMode === 'one' ? ' is-active' : ''}`}
                aria-pressed={extMode === 'one'}
                onClick={() => setExtMode('one')}
                disabled={busy}
              >
                <strong>{t('mode.one_title')}</strong>
                <span>{t('mode.one_help')}</span>
              </button>
              <button
                type="button"
                className={`onboarding-mode-btn${extMode === 'range' ? ' is-active' : ''}`}
                aria-pressed={extMode === 'range'}
                onClick={() => setExtMode('range')}
                disabled={busy}
              >
                <strong>{t('mode.range_title')}</strong>
                <span>{t('mode.range_help')}</span>
              </button>
            </div>

            {extMode === 'one' ? (
              <form onSubmit={(e) => void onCreateExtension(e)}>
                <p className="ax-help-text">{t('help.one_hint')}</p>
                <Fields compact>
                  <Field name="extension" label={t('label.extension')} help={t('help.extension')}>
                    <input
                      value={extNumber}
                      onChange={(e) => setExtNumber(e.target.value)}
                      required
                      inputMode="numeric"
                      pattern="[0-9]{3,8}"
                      disabled={busy}
                    />
                  </Field>
                  <Field name="display_name" label={t('label.display_name')} help={t('help.display_name')}>
                    <input value={extName} onChange={(e) => setExtName(e.target.value)} disabled={busy} />
                  </Field>
                  <Field name="vm_enabled" label={t('label.voicemail')} help={t('help.one_vm')}>
                    <Toggle checked={vmEnabled} onChange={setVmEnabled} disabled={busy} />
                  </Field>
                  {vmEnabled ? (
                    <>
                      <Field name="vm_pin" label={t('label.voicemail_pin')} help={t('help.express_pin')}>
                        <input
                          value={vmPin}
                          onChange={(e) => setVmPin(e.target.value)}
                          placeholder="{number}"
                          disabled={busy}
                        />
                      </Field>
                      <Field name="vm_email_mode" label={t('label.voicemail_to_email')} help={t('help.vm_email')}>
                        <select
                          value={vmEmailMode}
                          onChange={(e) => setVmEmailMode(e.target.value)}
                          disabled={busy}
                        >
                          <option value="off">{t('option.vm_email_off')}</option>
                          <option value="notify">{t('option.vm_email_notify')}</option>
                          <option value="attach">{t('option.vm_email_attach')}</option>
                        </select>
                      </Field>
                      {vmEmailMode === 'attach' ? (
                        <Field name="vm_attach_format" label={t('label.attach_format')} help={t('help.attach_format')}>
                          <select
                            value={vmAttachFormat}
                            onChange={(e) => setVmAttachFormat(e.target.value)}
                            disabled={busy}
                          >
                            <option value="wav">WAV</option>
                            <option value="mp3">MP3</option>
                          </select>
                        </Field>
                      ) : null}
                    </>
                  ) : null}
                </Fields>
                {vmEnabled ? (
                  <p className="onboarding-range-preview">
                    {t('help.pin_preview_one')
                      .replace('{{number}}', extNumber || '—')
                      .replace('{{pin}}', expandPinTemplate(vmPin || '{number}', extNumber || '1001'))}
                    {vmEmailMode !== 'off'
                      ? ` · ${t('help.email_preview').replace(
                          '{{mode}}',
                          vmEmailMode === 'attach' ? `attach (${vmAttachFormat})` : 'notify',
                        )}`
                      : ''}
                  </p>
                ) : null}
                <div className="onboarding-actions">
                  <Button type="button" variant="secondary" onClick={() => goTo(4)} disabled={busy}>
                    {t('action.back')}
                  </Button>
                  <Button type="button" variant="ghost" onClick={() => void onSkipExtension()} disabled={busy}>
                    {t('action.skip_extension')}
                  </Button>
                  <Button type="submit" variant="primary" disabled={busy}>
                    {t('action.continue')}
                  </Button>
                </div>
              </form>
            ) : (
              <form onSubmit={(e) => void onCreateRange(e)}>
                <p className="ax-help-text">{t('help.express_hint')}</p>
                <Fields compact>
                  <Field name="start" label={t('label.start')} help={t('help.express_start')}>
                    <input
                      value={expressStart}
                      onChange={(e) => setExpressStart(e.target.value)}
                      required
                      inputMode="numeric"
                      disabled={busy}
                    />
                  </Field>
                  <Field name="end" label={t('label.end')} help={t('help.express_end')}>
                    <input
                      value={expressEnd}
                      onChange={(e) => setExpressEnd(e.target.value)}
                      required
                      inputMode="numeric"
                      disabled={busy}
                    />
                  </Field>
                  <Field name="name_prefix" label={t('label.name_prefix')} help={t('help.name_prefix')}>
                    <input
                      value={expressPrefix}
                      onChange={(e) => setExpressPrefix(e.target.value)}
                      disabled={busy}
                    />
                  </Field>
                  <Field name="express_sip" label={t('label.sip_password')} help={t('help.express_sip_random')}>
                    <input
                      value={expressSip}
                      onChange={(e) => setExpressSip(e.target.value)}
                      placeholder={t('placeholder.sip_random')}
                      disabled={busy}
                      autoComplete="off"
                    />
                  </Field>
                  <Field name="express_sip_same_user" label={t('label.sip_same_as_user')} help={t('help.express_sip_same_user')}>
                    <Toggle checked={expressSipSameUser} onChange={setExpressSipSameUser} disabled={busy} />
                  </Field>
                  <Field name="express_vm" label={t('label.voicemail')} help={t('help.express_vm')}>
                    <Toggle checked={vmEnabled} onChange={setVmEnabled} disabled={busy} />
                  </Field>
                  {vmEnabled ? (
                    <>
                      <Field name="express_pin" label={t('label.voicemail_pin')} help={t('help.express_pin')}>
                        <input
                          value={vmPin}
                          onChange={(e) => setVmPin(e.target.value)}
                          placeholder="{number}"
                          disabled={busy}
                        />
                      </Field>
                      <Field
                        name="express_vm_email"
                        label={t('label.voicemail_to_email')}
                        help={t('help.vm_email_range')}
                      >
                        <select
                          value={vmEmailMode}
                          onChange={(e) => setVmEmailMode(e.target.value)}
                          disabled={busy}
                        >
                          <option value="off">{t('option.vm_email_off')}</option>
                          <option value="notify">{t('option.vm_email_notify')}</option>
                          <option value="attach">{t('option.vm_email_attach')}</option>
                        </select>
                      </Field>
                      {vmEmailMode === 'attach' ? (
                        <Field
                          name="express_attach_format"
                          label={t('label.attach_format')}
                          help={t('help.attach_format')}
                        >
                          <select
                            value={vmAttachFormat}
                            onChange={(e) => setVmAttachFormat(e.target.value)}
                            disabled={busy}
                          >
                            <option value="wav">WAV</option>
                            <option value="mp3">MP3</option>
                          </select>
                        </Field>
                      ) : null}
                    </>
                  ) : null}
                </Fields>
                <p className="onboarding-range-preview">
                  {t('help.range_preview').replace('{{count}}', String(rangeSize()))}
                </p>
                <p className="onboarding-range-preview">
                  {expressSip.trim() === ''
                    ? t(expressSipSameUser ? 'help.sip_preview_shared_random' : 'help.sip_preview_random')
                    : t('help.sip_preview_range')
                        .replace('{{start}}', expressStart)
                        .replace('{{start_sip}}', expandPinTemplate(expressSip, expressStart))
                        .replace('{{end}}', expressEnd)
                        .replace('{{end_sip}}', expandPinTemplate(expressSip, expressEnd))
                      + (expressSipSameUser ? t('help.sip_preview_same_user') : '')}
                </p>
                {vmEnabled ? (
                  <p className="onboarding-range-preview">
                    {t('help.pin_preview_range')
                      .replace('{{start}}', expressStart)
                      .replace('{{start_pin}}', expandPinTemplate(vmPin || '{number}', expressStart))
                      .replace('{{end}}', expressEnd)
                      .replace('{{end_pin}}', expandPinTemplate(vmPin || '{number}', expressEnd))}
                    {vmEmailMode !== 'off'
                      ? ` · ${t('help.email_preview').replace(
                          '{{mode}}',
                          vmEmailMode === 'attach' ? `attach (${vmAttachFormat})` : 'notify',
                        )}`
                      : ''}
                  </p>
                ) : null}
                <div className="onboarding-actions">
                  <Button type="button" variant="secondary" onClick={() => goTo(4)} disabled={busy}>
                    {t('action.back')}
                  </Button>
                  <Button type="button" variant="ghost" onClick={() => void onSkipExtension()} disabled={busy}>
                    {t('action.skip_extension')}
                  </Button>
                  <Button type="submit" variant="primary" disabled={busy || rangeSize() < 1}>
                    {t('action.continue')}
                  </Button>
                </div>
              </form>
            )}
          </div>
        ) : null}

        {step === 6 ? (
          <div className="onboarding-card">
            {progress.length > 0 ? (
              <>
                <div className="onboarding-apply">
                  {applying ? <Spinner block /> : null}
                  <h1>{applying ? t('apply.title') : t('apply.title_review')}</h1>
                  <p className="onboarding-lede">
                    {applying
                      ? t('apply.lede')
                      : progress.some((row) => row.state === 'fail')
                        ? t('apply.failed_hint')
                        : t('page.done_restart_hint')}
                  </p>
                </div>
                <ul className="onboarding-apply-list">
                  {progress.map((row) => (
                    <li key={row.id} className={`is-${row.state}`}>
                      <div>
                        <strong>{t(`apply.${row.id}`)}</strong>
                        {row.detail !== '' ? <small>{row.detail}</small> : null}
                      </div>
                      <span>{t(`apply.state.${row.state}`)}</span>
                    </li>
                  ))}
                </ul>
                {!applying ? (
                  <div className="onboarding-actions">
                    {progress.some((row) => row.id === 'admin' && row.state === 'fail') ? (
                      <Button
                        type="button"
                        variant="primary"
                        onClick={() => {
                          setProgress([]);
                          goTo(2);
                        }}
                      >
                        {t('apply.back_admin')}
                      </Button>
                    ) : null}
                    {progress.some((row) => row.id === 'finish' && row.state === 'fail') ? (
                      <Button type="button" variant="primary" onClick={() => void retrySignOut()}>
                        {t('apply.retry_sign_out')}
                      </Button>
                    ) : null}
                    {applyDone ? (
                      <Button type="button" variant="primary" onClick={() => goToLogin()}>
                        {progress.some((row) => row.state === 'fail') ? t('apply.sign_in_fix') : t('action.finish')}
                      </Button>
                    ) : null}
                  </div>
                ) : null}
              </>
            ) : (
              <>
                <h1>{t('page.done_title')}</h1>
                <p className="onboarding-lede">{t('page.done_lede')}</p>
                <p className="onboarding-lede">{t('page.done_restart_hint')}</p>
                <div className="onboarding-actions">
                  <Button type="button" variant="secondary" onClick={() => goTo(5)} disabled={applying}>
                    {t('action.back')}
                  </Button>
                  <Button type="button" variant="ghost" onClick={() => void onRestartFromDone()} disabled={applying}>
                    {t('action.restart_wizard')}
                  </Button>
                  <Button type="button" variant="primary" onClick={() => void runApply()} disabled={applying}>
                    {t('action.apply_config')}
                  </Button>
                </div>
              </>
            )}
          </div>
        ) : null}
      </div>

      {confirmRemind ? (
        <Confirm
          title={t('confirm.remind_title')}
          body={t('confirm.remind_body')}
          confirmLabel={t('confirm.remind_confirm')}
          danger
          onCancel={() => setConfirmRemind(false)}
          onConfirm={() => void onRemind()}
        />
      ) : null}
    </div>
  );
}
