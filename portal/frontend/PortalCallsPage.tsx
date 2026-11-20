import { Page } from '@captaincore/ui';
import { useT } from '@captaincore/i18n';
import { PortalCallTable } from './PortalCallTable';

type Props = {
  myNumber: string;
  onDial: (number: string) => void;
};

export function PortalCallsPage({ myNumber, onDial }: Props) {
  const t = useT('portal');

  return (
    <Page title={t('page.calls')} lede={t('calls.lede')}>
      <PortalCallTable myNumber={myNumber} perPage={25} emptyTitle={t('calls.empty')} onDial={onDial} />
    </Page>
  );
}
