import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, EmptyState, Field, Fields, Page, useToast, usePageLoading } from '@captaincore/ui';
import { AnnouncementsPanel } from './AnnouncementsPanel';
import { PromptsPanel } from './PromptsPanel';
import './sounds.css';
import './prompts.css';
import './announcements.css';

export const routePath = '/sounds';

type Tab = 'prompts' | 'announcements' | 'languages';
type Lang = { code: string; installed: boolean };

function tabFromSearch(): Tab {
  try {
    const q = new URLSearchParams(window.location.search).get('tab');
    if (q === 'announcements' || q === 'languages' || q === 'prompts') return q;
  } catch {
    /* ignore */
  }
  return 'prompts';
}

function setTabInUrl(tab: Tab): void {
  try {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    window.history.replaceState({}, '', url.toString());
  } catch {
    /* ignore */
  }
}

function LanguagesPanel() {
  const toast = useToast();
  const t = useT('sounds');
  const [languages, setLanguages] = useState<Lang[]>([]);
  const [defaultLanguage, setDefaultLanguage] = useState('en');
  const [soundsRoot, setSoundsRoot] = useState('');
  const [error, setError] = useState('');

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/sounds');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'load_failed'));
    }
    setLanguages(Array.isArray(res.data.languages) ? (res.data.languages as Lang[]) : []);
    setDefaultLanguage(String(res.data.default_language ?? 'en'));
    setSoundsRoot(String(res.data.sounds_root ?? ''));
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    try {
      await api('PUT', '/api/v1/sounds/default-language', { default_language: defaultLanguage });
      toast.success(t('toast.default_language_saved'));
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  return (
    <div className="sounds-panel">
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <p className="sounds-root">
        {t('root')}: {soundsRoot || '—'}
      </p>
      <form onSubmit={(e) => void save(e)} className="sounds-form">
        <Fields>
          <Field
            name="default_language"
            label={t('label.tenant_default_language')}
            help={t('help.sets_channel_language_default_for_this_tenant')}
          >
            <select value={defaultLanguage} onChange={(e) => setDefaultLanguage(e.target.value)}>
              {languages.map((l) => (
                <option key={l.code} value={l.code}>
                  {l.code}
                  {l.installed ? '' : ` ${t('notOnDisk')}`}
                </option>
              ))}
              {!languages.some((l) => l.code === defaultLanguage) ? (
                <option value={defaultLanguage}>{defaultLanguage}</option>
              ) : null}
            </select>
          </Field>
        </Fields>
        <Button type="submit">{t('action.save')}</Button>
      </form>
      <h2 className="sounds-heading">{t('heading.packs')}</h2>
      {languages.every((l) => !l.installed) ? (
        <EmptyState title={t('page.title_2')}>{t('body.language_directories_were_not_found_under_the_so')}</EmptyState>
      ) : (
        <ul className="sounds-list">
          {languages.map((l) => (
            <li key={l.code}>
              <strong>{l.code}</strong>
              {l.installed ? <Badge>{t('badge.installed')}</Badge> : <Badge>{t('badge.missing')}</Badge>}
              {l.code === defaultLanguage ? <Badge>{t('badge.default')}</Badge> : null}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export function SoundsPage() {
  const t = useT('sounds');
  const [tab, setTab] = useState<Tab>(() => tabFromSearch());
  const [promptCreateToken, setPromptCreateToken] = useState(0);
  const [annReloadToken, setAnnReloadToken] = useState(0);

  const tabs = useMemo(
    () =>
      [
        { id: 'prompts' as const, label: t('tab.prompts') },
        { id: 'announcements' as const, label: t('tab.announcements') },
        { id: 'languages' as const, label: t('tab.languages') },
      ] as const,
    [t],
  );

  function selectTab(next: Tab): void {
    setTab(next);
    setTabInUrl(next);
  }

  return (
    <Page title={t('page.title')} lede={t('page.lede')}>
      <div className="sounds-tabs" role="tablist" aria-label="Sounds sections">
        {tabs.map((item) => (
          <button
            key={item.id}
            type="button"
            role="tab"
            aria-selected={tab === item.id}
            className={tab === item.id ? 'sounds-tab is-active' : 'sounds-tab'}
            onClick={() => selectTab(item.id)}
          >
            {item.label}
          </button>
        ))}
      </div>
      {tab === 'prompts' ? (
        <PromptsPanel
          openCreateToken={promptCreateToken}
          onChanged={() => setAnnReloadToken((n) => n + 1)}
        />
      ) : null}
      {tab === 'announcements' ? (
        <AnnouncementsPanel
          reloadToken={annReloadToken}
          onAddPrompt={() => {
            selectTab('prompts');
            setPromptCreateToken((n) => n + 1);
          }}
        />
      ) : null}
      {tab === 'languages' ? <LanguagesPanel /> : null}
    </Page>
  );
}
