import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, CellSub, DataTable, EmptyState, Page, Spinner, usePageLoading, useToast } from '@captaincore/ui';
import { ItemEditor } from './ItemEditor';
import { SaveTemplateModal } from './SaveTemplateModal';
import { TemplatePicker } from './TemplatePicker';
import { draftOf, emptyForm, formFromTemplate, formOf, type Form, type Item, type ItemRow, type Kind, type Organization, type Way } from './items';
import type { Template, TemplateDraft } from './forge';
import './captainforge.css';

type Props = { kind: Kind; onGo?: (path: string) => void };
type View = { name: 'list' } | { name: 'new' } | { name: 'templates' } | { name: 'edit'; item: Item | null; start: Form };

const NEW_WAYS: Way[] = ['web', 'digits', 'code', 'remote'];

/** AGI Scripts and Dialplan: a list, ways to start, and one editor. */
function ItemsPage({ kind, onGo }: Props) {
  const t = useT('captainforge');
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [rows, setRows] = useState<ItemRow[]>([]);
  const [organizations, setOrganizations] = useState<Organization[]>([]);
  const [languages, setLanguages] = useState<string[] | null>(null);
  const [templates, setTemplates] = useState<{ ready: Template[]; own: Template[] }>({ ready: [], own: [] });
  const [view, setView] = useState<View>({ name: 'list' });
  const [error, setError] = useState<string | null>(null);
  const [opening, setOpening] = useState(false);
  const [draft, setDraft] = useState<{ template: TemplateDraft; uploaded: boolean } | null>(null);

  async function loadList(): Promise<void> {
    const res = await api('GET', `/api/v1/captainforge/${kind}`);
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.load_items')));
      return;
    }
    setRows((res.data.items ?? []) as ItemRow[]);
    setOrganizations((res.data.organizations ?? []) as Organization[]);
    setLanguages((res.data.languages ?? null) as string[] | null);
    setError(null);
  }

  async function loadTemplates(): Promise<void> {
    const res = await api('GET', `/api/v1/captainforge/templates?part=${kind}`);
    if (res.ok) {
      setTemplates({ ready: (res.data.ready ?? []) as Template[], own: (res.data.own ?? []) as Template[] });
    }
  }

  useEffect(() => {
    void Promise.all([loadList(), loadTemplates()]).finally(finishLoading);
  }, []);

  async function fetchItem(id: string): Promise<Item | null> {
    setOpening(true);
    const res = await api('GET', `/api/v1/captainforge/${kind}/${id}`);
    setOpening(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.load_items')));
      return null;
    }
    return res.data.item as Item;
  }

  async function open(id: string): Promise<void> {
    const item = await fetchItem(id);
    if (item) {
      setView({ name: 'edit', item, start: formOf(item) });
    }
  }

  async function copy(id: string): Promise<void> {
    const item = await fetchItem(id);
    if (!item) {
      return;
    }
    if (item.has_secret) {
      toast.info(t('toast.copy_key'));
    }
    const form = formOf(item);
    setView({ name: 'edit', item: null, start: { ...form, name: t('item.copy_name', { name: form.name }).slice(0, 80) } });
  }

  function begin(way: Way): void {
    const start = emptyForm(way);
    const example = templates.ready.find((x) => x.starter && x.file === start.language);
    setView({ name: 'edit', item: null, start: way === 'code' && example ? { ...start, contents: example.text, results: example.results ?? [] } : start });
  }

  async function closed(): Promise<void> {
    setView({ name: 'list' });
    await loadList();
  }

  const modal = draft ? (
    <SaveTemplateModal
      part={kind}
      draft={draft.template}
      uploaded={draft.uploaded}
      targets={[]}
      onClose={() => setDraft(null)}
      onSaved={async () => {
        setDraft(null);
        toast.success(t('toast.template_saved'));
        await loadTemplates();
      }}
    />
  ) : null;

  if (view.name === 'edit') {
    return (
      <>
        <ItemEditor
          key={view.item?.id ?? 'new'}
          kind={kind}
          item={view.item}
          start={view.start}
          organizations={organizations}
          languages={languages}
          onClose={() => void closed()}
          onSaved={open}
          onDeleted={closed}
          onTemplate={(form) => setDraft({ template: draftOf(form), uploaded: false })}
          onGo={onGo}
        />
        {modal}
      </>
    );
  }

  if (view.name === 'templates') {
    return (
      <>
        <TemplatePicker
          part={kind}
          {...templates}
          targets={[]}
          onClose={() => setView({ name: 'list' })}
          onAdd={async (file, text, results, name) => {
            const start = formFromTemplate(file, text, results, name);
            if (start) {
              setView({ name: 'edit', item: null, start });
            } else {
              toast.error(t('error.template_text'));
            }
          }}
          onUpload={(template) => setDraft({ template, uploaded: true })}
          onDeleted={loadTemplates}
        />
        {modal}
      </>
    );
  }

  const start = (
    <>
      <Button onClick={() => setView({ name: 'templates' })} viewOk>{t('action.template')}</Button>
      <Button variant="primary" onClick={() => (kind === 'agi' ? setView({ name: 'new' }) : begin('dialplan'))}>{t(`action.new_${kind}`)}</Button>
    </>
  );

  if (view.name === 'new') {
    return (
      <Page title={t('new.title')} lede={t('new.lede')} back={{ label: t(`page.title.${kind}`), onClick: () => setView({ name: 'list' }) }}>
        <ul className="fg-tiles">
          {NEW_WAYS.map((way) => (
            <li key={way}>
              <button type="button" className="fg-tile" onClick={() => begin(way)}>
                <strong>{t(`way.${way}`)}</strong>
                <span>{t(`way.${way}.about`)}</span>
              </button>
            </li>
          ))}
          <li>
            <button type="button" className="fg-tile ax-view-ok" onClick={() => setView({ name: 'templates' })}>
              <strong>{t('action.template')}</strong>
              <span>{t('new.template_about')}</span>
            </button>
          </li>
        </ul>
      </Page>
    );
  }

  return (
    <Page title={t(`page.title.${kind}`)} lede={t(`page.lede.${kind}`)} loading={loading} actions={rows.length > 0 ? start : undefined}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {opening ? <Spinner block /> : null}
      {rows.length === 0 ? (
        <section className="ax-panel">
          <EmptyState title={t(`empty.title.${kind}`)} action={<div className="fg-actions">{start}</div>}>
            {t(`empty.body.${kind}`)}
          </EmptyState>
        </section>
      ) : (
        <DataTable
          label={t(`page.title.${kind}`)}
          rows={rows}
          rowKey={(row) => row.id}
          onRow={(row) => void open(row.id)}
          columns={[
            {
              key: 'name',
              label: t('item.name'),
              render: (row) => (
                <>
                  <button type="button" className="ax-linkbtn ax-view-ok" onClick={() => void open(row.id)}>{row.name}</button>
                  {kind === 'agi' ? <CellSub>{row.way === 'code' && row.language ? t(`language.${row.language}`) : t(`way.${row.way}`)}</CellSub> : null}
                </>
              ),
            },
            { key: 'results', label: t('answers.title'), help: t('answers.col_help'), render: (row) => (row.results.length > 0 ? row.results.join(', ') : '–') },
            { key: 'who', label: t('who.title'), help: t('who.help'), render: (row) => (row.everyone ? t('who.all') : t('who.some', { count: row.organizations })) },
            {
              key: 'saved',
              label: t('item.changed'),
              render: (row) => (
                <>
                  {row.updated_at ? new Date(row.updated_at).toLocaleString() : '–'}
                  {row.saved_by ? <CellSub>{row.saved_by}</CellSub> : null}
                </>
              ),
            },
            {
              key: 'actions',
              label: t('item.actions'),
              hideLabel: true,
              align: 'end',
              render: (row) => (
                <div className="ax-row-actions">
                  <Button variant="ghost" onClick={() => void copy(row.id)}>{t('action.copy')}</Button>
                </div>
              ),
            },
          ]}
        />
      )}
    </Page>
  );
}

export function AgiScriptsPage({ onGo }: { onGo?: (path: string) => void }) {
  return <ItemsPage key="agi" kind="agi" onGo={onGo} />;
}

export function DialplanPage({ onGo }: { onGo?: (path: string) => void }) {
  return <ItemsPage key="dialplan" kind="dialplan" onGo={onGo} />;
}
