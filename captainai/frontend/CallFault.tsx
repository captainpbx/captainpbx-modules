import { useT } from '@captaincore/i18n';
import { Alert } from '@captaincore/ui';

export type Fault = { vendor: string; cause: string; words: string };

const CAUSES = ['no_credits', 'bad_key', 'busy'];

/** Why the AI service failed in a call, what to do about it, and what the service itself said. */
export function CallFault({ fault, saved = false }: { fault: Fault; saved?: boolean }) {
  const t = useT('captainai');
  const cause = CAUSES.includes(fault.cause) ? fault.cause : 'unknown';
  return (
    <Alert tone={saved ? 'info' : 'danger'}>
      <strong>{t(`fault.${cause}`, { name: fault.vendor })}</strong>
      <p className="cai-fault">{saved ? t('fault.saved') : t(`fault.do.${cause}`, { name: fault.vendor })}</p>
      {fault.words ? <p className="cai-fault cai-fault__words">{t('fault.words', { name: fault.vendor, text: fault.words })}</p> : null}
    </Alert>
  );
}
