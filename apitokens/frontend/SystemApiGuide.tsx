import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { ApiDocsLink, Panel } from '@captaincore/ui';

type DocModule = { id: string; name: string; title: string };

/** How another system signs in and calls the API, with copy-ready examples. */
export function SystemApiStart() {
  const t = useT('apitokens');
  const b = window.location.origin;

  return (
    <div>
      <Panel title={t('guide.what_title')}>
        <p>{t('guide.what_body')}</p>
        <ul className="apitokens-list">
          {['provisioning', 'routing', 'voice', 'reports'].map((k) => (
            <li key={k}>
              <strong>{t(`guide.use_${k}`)}</strong> {t(`guide.use_${k}_body`)}
            </li>
          ))}
        </ul>
        <p className="apitokens-help">
          {t('guide.connect_note')} <a href="/captain-connect">{t('guide.connect_link')}</a>
        </p>
      </Panel>
      <Panel title={t('guide.steps_title')}>
        <ol className="apitokens-steps">
          <li>
            <strong>{t('guide.step1_title')}</strong>
            <p>{t('guide.step1_body')}</p>
          </li>
          <li>
            <strong>{t('guide.step2_title')}</strong>
            <p>{t('guide.step2_body')}</p>
            <pre className="apitokens-code">{`curl -s ${b}/api/v1/extensions \\\n  -H "Authorization: Bearer $ACCESS_TOKEN"`}</pre>
          </li>
          <li>
            <strong>{t('guide.step3_title')}</strong>
            <p>{t('guide.step3_body')}</p>
            <pre className="apitokens-code">{`curl -s -X POST ${b}/api/v1/auth/token/refresh \\\n  -H "Content-Type: application/json" \\\n  -d '{"refresh_token":"'$REFRESH_TOKEN'"}'\n# → {"access_token":"…","token_type":"Bearer","expires_in":3600,"refresh_token":"…"}`}</pre>
          </li>
          <li>
            <strong>{t('guide.step4_title')}</strong>
            <p>{t('guide.step4_body')}</p>
            <pre className="apitokens-code">{`curl -s -X POST ${b}/api/v1/extensions \\\n  -H "Authorization: Bearer $ACCESS_TOKEN" -H "Content-Type: application/json" \\\n  -d '{"number":"1001","display_name":"Front desk"}'`}</pre>
          </li>
        </ol>
      </Panel>
      <Panel title={t('guide.rules_title')}>
        <ul className="apitokens-list">
          {['errors', 'pages', 'apply', 'tenant'].map((k) => (
            <li key={k}>
              <strong>{t(`guide.rule_${k}`)}</strong> {t(`guide.rule_${k}_body`)}
            </li>
          ))}
        </ul>
      </Panel>
    </div>
  );
}

/** Every area of the API, each with its own reference page, plus the whole file. */
export function SystemApiReference() {
  const t = useT('apitokens');
  const [mods, setMods] = useState<DocModule[] | null>(null);

  useEffect(() => {
    void api('GET', '/api/docs/modules').then((r) => {
      setMods(r.ok && Array.isArray(r.data.modules) ? (r.data.modules as DocModule[]) : []);
    });
  }, []);

  return (
    <div>
      <Panel title={t('ref.all_title')}>
        <p>{t('ref.all_body')}</p>
        <p className="apitokens-links">
          <ApiDocsLink>{t('ref.open_all')}</ApiDocsLink>
          <a href="/api/docs/openapi.json" target="_blank" rel="noopener noreferrer">
            {t('ref.download')}
          </a>
        </p>
      </Panel>
      <Panel title={t('ref.areas_title')}>
        <p className="apitokens-help">{t('ref.areas_body')}</p>
        {mods === null ? null : mods.length === 0 ? (
          <p className="apitokens-help">{t('ref.areas_empty')}</p>
        ) : (
          <ul className="apitokens-areas">
            {mods.map((m) => (
              <li key={m.id}>
                <ApiDocsLink moduleId={m.id}>{m.name}</ApiDocsLink>
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </div>
  );
}
