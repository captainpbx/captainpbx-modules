import { Button, Page } from '@captaincore/ui';
import { useT } from '@captaincore/i18n';
import { DEFAULT_DIR_CAPS, fillLimits } from './LimitsHelp';
import './directory.css';

export const routePath = '/directory';

type Props = {
  onGo: (path: string) => void;
};

export function DirectoryGuidePage({ onGo }: Props) {
  const t = useT('directory');
  const caps = DEFAULT_DIR_CAPS;

  return (
    <Page title={t('guide.title')} lede={t('guide.lede')}>
      <div className="directory-page dir-guide">
        <nav className="dir-guide-toc" aria-label={t('guide.toc')}>
          <Button type="button" variant="primary" onClick={() => onGo('/directory/people')}>
            {t('guide.link.people')}
          </Button>
          <Button type="button" onClick={() => onGo('/users')}>
            {t('guide.link.users')}
          </Button>
          <Button type="button" onClick={() => onGo('/groups')}>
            {t('guide.link.groups')}
          </Button>
          <Button type="button" onClick={() => onGo('/extensions')}>
            {t('guide.link.extensions')}
          </Button>
        </nav>

        <section className="dir-guide-section">
          <h2>{t('guide.why.title')}</h2>
          <p>{t('guide.why.body')}</p>
          <table className="dir-guide-table">
            <thead>
              <tr>
                <th>{t('guide.col.area')}</th>
                <th>{t('guide.col.question')}</th>
                <th>{t('guide.col.examples')}</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td>
                  <button type="button" className="dir-guide-inline" onClick={() => onGo('/users')}>
                    {t('guide.link.users')}
                  </button>
                </td>
                <td>{t('guide.row.users.q')}</td>
                <td>{t('guide.row.users.ex')}</td>
              </tr>
              <tr>
                <td>
                  <button type="button" className="dir-guide-inline" onClick={() => onGo('/groups')}>
                    {t('guide.link.groups')}
                  </button>
                </td>
                <td>{t('guide.row.groups.q')}</td>
                <td>{t('guide.row.groups.ex')}</td>
              </tr>
              <tr>
                <td>
                  <button type="button" className="dir-guide-inline" onClick={() => onGo('/directory/people')}>
                    {t('guide.link.people')}
                  </button>
                </td>
                <td>{t('guide.row.people.q')}</td>
                <td>{t('guide.row.people.ex')}</td>
              </tr>
              <tr>
                <td>
                  <button type="button" className="dir-guide-inline" onClick={() => onGo('/extensions')}>
                    {t('guide.link.extensions')}
                  </button>
                </td>
                <td>{t('guide.row.extensions.q')}</td>
                <td>{t('guide.row.extensions.ex')}</td>
              </tr>
            </tbody>
          </table>
        </section>

        <section className="dir-guide-section">
          <h2>{t('guide.notsame.title')}</h2>
          <ul>
            <li>{t('guide.notsame.1')}</li>
            <li>{t('guide.notsame.2')}</li>
            <li>{t('guide.notsame.3')}</li>
            <li>{t('guide.notsame.4')}</li>
          </ul>
        </section>

        <section className="dir-guide-section">
          <h2>{t('guide.flow.title')}</h2>
          <ol className="dir-guide-steps">
            <li>
              <strong>{t('guide.flow.1.title')}</strong>
              <span>{t('guide.flow.1.body')}</span>
              <Button type="button" onClick={() => onGo('/extensions')}>
                {t('guide.link.extensions')}
              </Button>
            </li>
            <li>
              <strong>{t('guide.flow.2.title')}</strong>
              <span>{t('guide.flow.2.body')}</span>
              <Button type="button" onClick={() => onGo('/users')}>
                {t('guide.link.users')}
              </Button>
            </li>
            <li>
              <strong>{t('guide.flow.3.title')}</strong>
              <span>{t('guide.flow.3.body')}</span>
              <Button type="button" onClick={() => onGo('/groups')}>
                {t('guide.link.groups')}
              </Button>
            </li>
            <li>
              <strong>{t('guide.flow.4.title')}</strong>
              <span>{fillLimits(t('guide.flow.4.body'), caps)}</span>
              <Button type="button" onClick={() => onGo('/directory/people')}>
                {t('guide.link.people')}
              </Button>
            </li>
          </ol>
        </section>

        <section className="dir-guide-section">
          <h2>{t('guide.limits.title')}</h2>
          <div className="dir-limits">
            <p>{fillLimits(t('guide.limits.body'), caps)}</p>
            <p>{fillLimits(t('help.behavior'), caps)}</p>
          </div>
        </section>

        <section className="dir-guide-section">
          <h2>{t('guide.example.title')}</h2>
          <p>{t('guide.example.intro')}</p>
          <div className="dir-guide-example">
            <p>
              <strong>{t('guide.example.company')}</strong> {t('guide.example.company_body')}
            </p>
            <ul>
              <li>{t('guide.example.alice')}</li>
              <li>{t('guide.example.bob')}</li>
              <li>{t('guide.example.carol')}</li>
              <li>{t('guide.example.vendor')}</li>
            </ul>
            <p>{t('guide.example.outcome')}</p>
          </div>
        </section>

        <section className="dir-guide-section">
          <h2>{t('guide.next.title')}</h2>
          <p>{t('guide.next.body')}</p>
          <div className="dir-guide-toc">
            <Button type="button" variant="primary" onClick={() => onGo('/directory/people')}>
              {t('guide.next.cta_people')}
            </Button>
            <Button type="button" onClick={() => onGo('/extensions')}>
              {t('guide.next.cta_ext')}
            </Button>
          </div>
        </section>
      </div>
    </Page>
  );
}
