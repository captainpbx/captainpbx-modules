import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { applyBrand } from '@captaincore/theme';
import { Button, Field, Fields, Page, FormSection, Toggle, usePageLoading, useToast } from '@captaincore/ui';
import { OnboardingRestartCard } from '@modules/onboarding/frontend/OnboardingRestartCard';

export const routePath = '/settings';

type Settings = {
  product_name?: string;
  logo_path?: string | null;
  gtag_enabled?: boolean;
};

export function SettingsPage() {
  const t = useT('settings');
  const toast = useToast();
  const [name, setName] = useState('CaptainPBX');
  const [gtagEnabled, setGtagEnabled] = useState(true);
  const [savingBrand, setSavingBrand] = useState(false);
  const [loading, finishLoading] = usePageLoading();

  useEffect(() => {
    void (async () => {
      try {
        const res = await api('GET', '/api/v1/settings');
        const s = res.data.settings as Settings | undefined;
        if (!s) {
          return;
        }
        if (s.product_name) {
          setName(s.product_name);
          applyBrand(s);
        }
        if (typeof s.gtag_enabled === 'boolean') {
          setGtagEnabled(s.gtag_enabled);
        }
      } finally {
        finishLoading();
      }
    })();
  }, [finishLoading]);

  async function onSaveBrand(event: FormEvent): Promise<void> {
    event.preventDefault();
    setSavingBrand(true);
    await api('PUT', '/api/v1/settings', { product_name: name });
    applyBrand({ product_name: name });
    setSavingBrand(false);
    toast.success(t('toast.branding_saved'));
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
    >
      <FormSection title={t('page.title_2')}>
        <form onSubmit={(e) => void onSaveBrand(e)}>
          <Fields>
            <Field
              name="product_name"
              label={t('label.product_name')}
              help={t('help.shown_in_the_header_and_browser_title_re_brand_w')}
            >
              <input value={name} onChange={(e) => setName(e.target.value)} />
            </Field>
          </Fields>
          <div className="ax-actions">
            <Button type="submit" variant="primary" disabled={savingBrand}>{t('action.save_branding')}</Button>
          </div>
        </form>
      </FormSection>
      <FormSection title={t('page.analytics')}>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            void (async () => {
              setSavingBrand(true);
              const res = await api('PUT', '/api/v1/settings', { gtag_enabled: gtagEnabled });
              setSavingBrand(false);
              if (res.ok) {
                toast.success(t('toast.analytics_saved'));
              } else {
                toast.error(t('toast.save_failed'));
              }
            })();
          }}
        >
          <Fields>
            <Field name="gtag_enabled" label={t('label.usage_analytics')} help={t('help.usage_analytics')}>
              <Toggle checked={gtagEnabled} onChange={setGtagEnabled} />
            </Field>
          </Fields>
          <div className="ax-actions">
            <Button type="submit" variant="primary" disabled={savingBrand}>{t('action.save')}</Button>
          </div>
        </form>
      </FormSection>
      <OnboardingRestartCard />
    </Page>
  );
}
