import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Field, Fields, Modal, Page, Table, usePageLoading, useToast } from '@captaincore/ui';
import './groups.css';

type GroupRow = {
  id: string;
  name: string;
  description: string;
  seed_key?: string | null;
  member_count: number;
  calling_outside_policy_id?: string;
  calling_internal_policy_id?: string;
};

type Props = {
  onGo?: (path: string) => void;
};

export const routePath = '/groups';

export function GroupsPage({ onGo }: Props) {
  const toast = useToast();
  const t = useT('groups');
  const [rows, setRows] = useState<GroupRow[]>([]);
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [createOpen, setCreateOpen] = useState(false);
  const [modalError, setModalError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [loading, finishLoading] = usePageLoading();
  const [policyOpen, setPolicyOpen] = useState(false);
  const [policyTeam, setPolicyTeam] = useState<GroupRow | null>(null);
  const [policyOutside, setPolicyOutside] = useState('');
  const [policyInside, setPolicyInside] = useState('');
  const [callingPolicies, setCallingPolicies] = useState<Array<{ id: string; name: string; kind: string; summary: string }>>([]);

  async function reload(): Promise<void> {
    try {
      const groups = await api('GET', '/api/v1/groups');
      if (!groups.ok) {
        setError(groups.status === 409 ? t('error.tenant') : t('error.load'));
        return;
      }
      setError(null);
      const list = Array.isArray(groups.data.groups) ? (groups.data.groups as GroupRow[]) : [];
      setRows(list);
      const pol = await api('GET', '/api/v1/calling-policy');
      if (pol.ok && Array.isArray(pol.data.policies)) {
        setCallingPolicies(
          (pol.data.policies as Array<{ id: string; name: string; kind?: string; summary?: string }>).map((p) => ({
            id: p.id,
            name: p.name,
            kind: p.kind ?? 'outside',
            summary: p.summary ?? '',
          })),
        );
      }
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  function openCreate(): void {
    setName('');
    setDescription('');
    setModalError(null);
    setCreateOpen(true);
  }

  function openPeople(teamId: string): void {
    const path = '/users?team=' + encodeURIComponent(teamId);
    if (onGo) {
      onGo(path);
      return;
    }
    window.history.pushState(null, '', path);
  }

  async function onCreate(): Promise<void> {
    if (saving) {
      return;
    }
    setSaving(true);
    const res = await api('POST', '/api/v1/groups', { name: name.trim(), description: description.trim() });
    setSaving(false);
    if (!res.ok) {
      setModalError(t('error.create'));
      return;
    }
    setCreateOpen(false);
    setName('');
    setDescription('');
    toast.success(t('toast.group_created'));
    await reload();
  }

  function openPolicy(row: GroupRow): void {
    setPolicyTeam(row);
    setPolicyOutside(row.calling_outside_policy_id ?? '');
    setPolicyInside(row.calling_internal_policy_id ?? '');
    setModalError(null);
    setPolicyOpen(true);
  }

  async function savePolicy(): Promise<void> {
    if (!policyTeam || saving) return;
    setSaving(true);
    const res = await api('PATCH', '/api/v1/groups/' + policyTeam.id, {
      calling_outside_policy_id: policyOutside,
      calling_internal_policy_id: policyInside,
    });
    setSaving(false);
    if (!res.ok) {
      setModalError(t('error.policy'));
      return;
    }
    setPolicyOpen(false);
    toast.success(t('toast.policy_saved'));
    await reload();
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button variant="primary" onClick={openCreate}>
          {t('action.create')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState title={t('empty.title')}>{t('empty.body')}</EmptyState>
      ) : (
        <Table className="ax-table-compact">
          <thead>
            <tr>
              <th>{t('col.name')}</th>
              <th>{t('col.description')}</th>
              <th>{t('col.calling')}</th>
              <th className="teams-col-people">{t('col.people')}</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.id}>
                <td><strong>{row.name}</strong></td>
                <td>{row.description}</td>
                <td>
                  <button type="button" className="ax-linkbtn" onClick={() => openPolicy(row)}>
                    {t('action.calling')}
                  </button>
                </td>
                <td className="teams-col-people">
                  <button type="button" className="ax-linkbtn" onClick={() => openPeople(row.id)} title={t('help.people_count')}>
                    {row.member_count}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </Table>
      )}

      {policyOpen && policyTeam ? (
        <Modal
          title={`${t('page.policy_title')}: ${policyTeam.name}`}
          hint={t('help.policy')}
          onClose={() => {
            if (!saving) setPolicyOpen(false);
          }}
          footer={
            <>
              <Button variant="secondary" onClick={() => setPolicyOpen(false)} disabled={saving}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" onClick={() => void savePolicy()} disabled={saving}>
                {t('action.save_policy')}
              </Button>
            </>
          }
        >
          {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
          <Fields>
            <Field name="inside" label={t('label.calling_inside')} help={t('help.calling_inside')}>
              <select value={policyInside} onChange={(e) => setPolicyInside(e.target.value)}>
                <option value="">{t('option.inside_anyone')}</option>
                {callingPolicies
                  .filter((p) => p.kind === 'internal')
                  .map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                      {p.summary ? ` — ${p.summary}` : ''}
                    </option>
                  ))}
              </select>
            </Field>
            <Field name="outside" label={t('label.calling_outside')} help={t('help.calling_outside')}>
              <select value={policyOutside} onChange={(e) => setPolicyOutside(e.target.value)}>
                <option value="">{t('option.outside_unrestricted')}</option>
                {callingPolicies
                  .filter((p) => p.kind !== 'internal')
                  .map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                      {p.summary ? ` — ${p.summary}` : ''}
                    </option>
                  ))}
              </select>
            </Field>
          </Fields>
        </Modal>
      ) : null}

      {createOpen ? (
        <Modal
          title={t('page.create_title')}
          hint={t('help.create')}
          onClose={() => {
            if (!saving) {
              setCreateOpen(false);
            }
          }}
          footer={
            <>
              <Button variant="secondary" onClick={() => setCreateOpen(false)} disabled={saving}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" onClick={() => void onCreate()} disabled={saving || name.trim() === ''}>
                {t('action.create')}
              </Button>
            </>
          }
        >
          {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
          <form
            onSubmit={(e) => {
              e.preventDefault();
              void onCreate();
            }}
          >
            <Fields compact>
              <Field name="team_name" label={t('field.name')} help={t('help.name')}>
                <input value={name} onChange={(e) => setName(e.target.value)} required autoComplete="off" />
              </Field>
              <Field name="team_description" label={t('field.description')} help={t('help.description')}>
                <input value={description} onChange={(e) => setDescription(e.target.value)} />
              </Field>
            </Fields>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
