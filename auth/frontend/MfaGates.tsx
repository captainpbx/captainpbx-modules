import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field } from '@captaincore/ui';
import './captain-auth.css';

type Props = {
  surface?: 'admin' | 'portal';
  onVerified: () => void;
  onLogout?: () => void;
};

export function MfaChallenge({ onVerified, onLogout }: Props) {
  const t = useT('auth');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const res = await api('POST', '/api/v1/auth/mfa/verify', { code: code.trim() });
      if (!res.ok) {
        setError(typeof res.data.message === 'string' ? res.data.message : t('mfa.error.verify'));
        return;
      }
      onVerified();
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="captain-auth-gate">
      <div className="captain-auth-gate-card">
        <h1>{t('mfa.challenge.title')}</h1>
        <p className="captain-auth-muted">{t('mfa.challenge.lead')}</p>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <form onSubmit={(e) => void submit(e)}>
          <Field name="code" label={t('mfa.code')} help={t('mfa.code_help')}>
            <input
              inputMode="numeric"
              autoComplete="one-time-code"
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder={t('mfa.code_placeholder')}
              autoFocus
            />
          </Field>
          <div className="captain-auth-actions">
            <Button type="submit" variant="primary" disabled={busy || code.trim() === ''}>
              {busy ? t('mfa.working') : t('mfa.challenge.submit')}
            </Button>
            {onLogout ? (
              <Button type="button" variant="ghost" onClick={onLogout}>
                {t('mfa.sign_out')}
              </Button>
            ) : null}
          </div>
        </form>
      </div>
    </div>
  );
}

type PortalSetupProps = {
  onContinue: () => void;
  onLogout?: () => void;
};

export function MfaSetupInPortal({ onContinue, onLogout }: PortalSetupProps) {
  const t = useT('auth');

  return (
    <div className="captain-auth-gate is-forced">
      <div className="captain-auth-gate-card">
        <h1>{t('mfa.gate.portal.title')}</h1>
        <p className="captain-auth-muted">{t('mfa.gate.portal.lead')}</p>
        <div className="captain-auth-actions">
          <Button type="button" variant="primary" onClick={onContinue}>
            {t('mfa.gate.portal.open')}
          </Button>
          {onLogout ? (
            <Button type="button" variant="ghost" onClick={onLogout}>
              {t('mfa.sign_out')}
            </Button>
          ) : null}
        </div>
      </div>
    </div>
  );
}

type EnrollProps = {
  forced?: boolean;
  surface?: 'admin' | 'portal';
  onFinished: (backupCodes: string[]) => void;
  onCancel?: () => void;
};

export function MfaEnrollWizard({ forced = false, onFinished, onCancel }: EnrollProps) {
  const t = useT('auth');
  const [step, setStep] = useState<'load' | 'scan' | 'codes'>('load');
  const [qrSvg, setQrSvg] = useState('');
  const [secret, setSecret] = useState('');
  const [code, setCode] = useState('');
  const [backupCodes, setBackupCodes] = useState<string[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [acked, setAcked] = useState(false);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const res = await api('POST', '/api/v1/auth/mfa/enroll/start', {});
      if (cancelled) {
        return;
      }
      if (!res.ok) {
        setError(typeof res.data.message === 'string' ? res.data.message : t('mfa.error.enroll'));
        setStep('scan');
        return;
      }
      setQrSvg(typeof res.data.qr_svg === 'string' ? res.data.qr_svg : '');
      setSecret(typeof res.data.secret === 'string' ? res.data.secret : '');
      setStep('scan');
    })();
    return () => {
      cancelled = true;
    };
  }, [t]);

  async function confirm(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const res = await api('POST', '/api/v1/auth/mfa/enroll/confirm', { code: code.trim() });
      if (!res.ok) {
        setError(typeof res.data.message === 'string' ? res.data.message : t('mfa.error.verify'));
        return;
      }
      const codes = Array.isArray(res.data.backup_codes)
        ? (res.data.backup_codes as unknown[]).filter((c): c is string => typeof c === 'string')
        : [];
      setBackupCodes(codes);
      setStep('codes');
    } finally {
      setBusy(false);
    }
  }

  function downloadCodes(): void {
    const blob = new Blob([backupCodes.join('\n') + '\n'], { type: 'text/plain' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'captain-auth-backup-codes.txt';
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className={`captain-auth-gate${forced ? ' is-forced' : ''}`}>
      <div className="captain-auth-gate-card">
        <h1>{t('mfa.enroll.title')}</h1>
        <p className="captain-auth-muted">{forced ? t('mfa.enroll.forced_lead') : t('mfa.enroll.lead')}</p>
        {error ? <Alert tone="danger">{error}</Alert> : null}

        {step === 'load' ? <p>{t('mfa.working')}</p> : null}

        {step === 'scan' ? (
          <form onSubmit={(e) => void confirm(e)}>
            {qrSvg ? (
              <div
                className="captain-auth-qr"
                dangerouslySetInnerHTML={{ __html: qrSvg }}
                aria-label={t('mfa.enroll.qr')}
              />
            ) : null}
            <p className="captain-auth-muted">{t('mfa.enroll.manual')}</p>
            <code className="captain-auth-secret">{secret}</code>
            <Field name="code" label={t('mfa.code')} help={t('mfa.enroll.code_help')}>
              <input
                inputMode="numeric"
                autoComplete="one-time-code"
                value={code}
                onChange={(e) => setCode(e.target.value)}
                placeholder={t('mfa.code_placeholder')}
              />
            </Field>
            <div className="captain-auth-actions">
              <Button type="submit" variant="primary" disabled={busy || code.trim().length < 6}>
                {busy ? t('mfa.working') : t('mfa.enroll.confirm')}
              </Button>
              {!forced && onCancel ? (
                <Button type="button" variant="ghost" onClick={onCancel}>
                  {t('mfa.cancel')}
                </Button>
              ) : null}
            </div>
          </form>
        ) : null}

        {step === 'codes' ? (
          <div>
            <Alert tone="warn">{t('mfa.enroll.backup_warn')}</Alert>
            <ul className="captain-auth-backup-list">
              {backupCodes.map((c) => (
                <li key={c}>
                  <code>{c}</code>
                </li>
              ))}
            </ul>
            <div className="captain-auth-actions">
              <Button type="button" variant="secondary" viewOk onClick={downloadCodes}>
                {t('mfa.enroll.download')}
              </Button>
              <Button
                type="button"
                variant="ghost"
                viewOk
                onClick={() => void navigator.clipboard.writeText(backupCodes.join('\n'))}
              >
                {t('mfa.enroll.copy')}
              </Button>
            </div>
            <label className="captain-auth-ack">
              <input className="ax-view-ok" type="checkbox" checked={acked} onChange={(e) => setAcked(e.target.checked)} />
              {t('mfa.enroll.ack')}
            </label>
            <div className="captain-auth-actions">
              <Button
                type="button"
                variant="primary"
                viewOk
                disabled={!acked}
                onClick={() => onFinished(backupCodes)}
              >
                {t('mfa.enroll.done')}
              </Button>
            </div>
          </div>
        ) : null}
      </div>
    </div>
  );
}
