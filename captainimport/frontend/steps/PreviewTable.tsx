import { Field, Toggle } from '@captaincore/ui';
import { useT } from '@captaincore/i18n';

export type Issue = {
  severity: string;
  code: string;
  field?: string;
  message_params?: Record<string, string | number>;
  suggestion?: Record<string, unknown> | null;
};

export type Item = {
  id: string;
  kind: string;
  source_key: string;
  natural_key: string;
  status: string;
  include?: boolean;
  mode?: string;
  payload?: Record<string, unknown>;
  issues?: Issue[];
  decision?: {
    include?: boolean;
    mode?: string;
    number?: string;
    person_ref?: string;
    owner_ref?: string;
    tenant_admin?: boolean;
    drop_email?: boolean;
    email?: string;
    username?: string;
    link_login?: string;
    destination_type?: string;
    destination_id?: string;
  };
};

type Patch = {
  include?: boolean;
  mode?: string;
  number?: string;
  person_ref?: string;
  owner_ref?: string;
  tenant_admin?: boolean;
  drop_email?: boolean;
  email?: string;
  username?: string;
  link_login?: string;
  destination_type?: string;
  destination_id?: string;
};

function issueText(
  t: (key: string, vars?: Record<string, string | number>) => string,
  issue: Issue,
): string {
  const vars: Record<string, string | number> = {
    code: issue.code,
    field: issue.field ?? '',
    ...(issue.message_params ?? {}),
  };
  const sug = issue.suggestion ?? {};
  if (typeof sug.username === 'string') {
    vars.username = sug.username;
  }
  if (typeof sug.link_login === 'string') {
    vars.link_login = sug.link_login;
  }
  if (typeof sug.number === 'string') {
    vars.suggestion = sug.number;
  }
  if (typeof sug.text === 'string') {
    vars.text = sug.text;
  }
  return t(`issue.${issue.code}`, vars);
}

export function PreviewTable({
  items,
  kindLabel,
  viewOnly,
  onPatch,
  onRetryItem,
}: {
  items: Item[];
  kindLabel: (kind: string) => string;
  viewOnly: boolean;
  onPatch: (sourceKey: string, patch: Patch) => void;
  onRetryItem?: (item: Item) => void;
}) {
  const t = useT('captainimport');
  if (items.length === 0) {
    return <p className="captainimport-preview-empty">{kindLabel('empty')}</p>;
  }

  return (
    <table className="captainimport-preview">
      <thead>
        <tr>
          <th>{t('col.kind')}</th>
          <th>{t('col.key')}</th>
          <th>{t('col.status')}</th>
          <th>{t('col.include')}</th>
          <th>{t('col.mode')}</th>
          <th>{t('col.extra')}</th>
        </tr>
      </thead>
      <tbody>
        {items.map((item) => {
          const decision = item.decision ?? {};
          const shown = item.issues ?? [];
          const emailTaken = (item.issues ?? []).find(
            (issue) => issue.code === 'email_taken' || issue.code === 'email_duplicate_in_import',
          );
          const loginTaken = (item.issues ?? []).find((issue) => issue.code === 'login_taken');
          const destPick = (item.issues ?? []).find(
            (issue) =>
              issue.code === 'dest_unmapped' ||
              issue.code === 'dest_unresolved' ||
              issue.code === 'passthrough_lost' ||
              issue.code === 'missing_extension',
          );
          const renumber = (item.issues ?? []).find(
            (issue) => issue.code === 'number_conflict' || issue.code === 'feature_conflict',
          );
          const linkChoice =
            emailTaken &&
            Array.isArray(emailTaken.suggestion?.choices) &&
            (emailTaken.suggestion?.choices as string[]).includes('link_login')
              ? String(emailTaken.suggestion?.link_login ?? '')
              : '';
          return (
            <tr key={item.id}>
              <td>{kindLabel(item.kind)}</td>
              <td>
                {item.natural_key}
                {shown.length > 0 ? (
                  <ul className="captainimport-blockers">
                    {shown.map((issue) => (
                      <li key={`${issue.code}-${issue.field ?? ''}`}>{issueText(t, issue)}</li>
                    ))}
                  </ul>
                ) : null}
              </td>
              <td>
                {t(`item.${item.status}`, { status: item.status })}
                {item.status === 'failed' && onRetryItem ? (
                  <button
                    type="button"
                    className="captainimport-text-btn"
                    disabled={viewOnly}
                    title={t('help.retryItem')}
                    onClick={() => onRetryItem(item)}
                  >
                    {t('action.retryItem')}
                  </button>
                ) : null}
              </td>
              <td>
                <Field name={`inc-${item.id}`} label={t('field.include')} help={t('help.include')}>
                  <Toggle
                    checked={item.include !== false}
                    disabled={viewOnly}
                    onChange={(next) => onPatch(item.source_key, { include: next })}
                    onLabel={t('toggle.yes')}
                    offLabel={t('toggle.no')}
                  />
                </Field>
              </td>
              <td>
                <Field name={`mode-${item.id}`} label={t('field.mode')} help={t('help.mode')}>
                  <select
                    value={item.mode ?? 'create_only'}
                    disabled={viewOnly}
                    onChange={(e) => onPatch(item.source_key, { mode: e.target.value })}
                  >
                    <option value="create_only">{t('mode.create_only')}</option>
                    <option value="merge_empty">{t('mode.merge_empty')}</option>
                    <option value="replace">{t('mode.replace')}</option>
                    <option value="skip">{t('mode.skip')}</option>
                  </select>
                </Field>
              </td>
              <td>
                {item.kind === 'extension' ? (
                  <Field name={`num-${item.id}`} label={t('field.number')} help={t('help.number')}>
                    <input
                      value={String(decision.number ?? item.payload?.number ?? '')}
                      disabled={viewOnly}
                      onChange={(e) => onPatch(item.source_key, { number: e.target.value })}
                    />
                  </Field>
                ) : null}
                {item.kind === 'person_extension_link' ? (
                  <Field name={`person-${item.id}`} label={t('field.person')} help={t('help.person')}>
                    <input
                      value={String(decision.person_ref ?? item.payload?.person_ref ?? '')}
                      disabled={viewOnly}
                      onChange={(e) => onPatch(item.source_key, { person_ref: e.target.value })}
                    />
                  </Field>
                ) : null}
                {item.kind === 'person' || item.kind === 'person_role' ? (
                  <Field name={`admin-${item.id}`} label={t('field.tenantAdmin')} help={t('help.tenantAdmin')}>
                    <Toggle
                      checked={decision.tenant_admin === true}
                      disabled={viewOnly}
                      onChange={(next) => onPatch(item.source_key, { tenant_admin: next })}
                      onLabel={t('toggle.yes')}
                      offLabel={t('toggle.no')}
                    />
                  </Field>
                ) : null}
                {item.kind === 'person' && emailTaken ? (
                  <>
                    <Field name={`drop-${item.id}`} label={t('field.dropEmail')} help={t('help.dropEmail')}>
                      <button
                        type="button"
                        className="captainimport-text-btn"
                        disabled={viewOnly}
                        onClick={() => onPatch(item.source_key, { drop_email: true, email: '', link_login: '' })}
                      >
                        {t('choice.dropEmail')}
                      </button>
                    </Field>
                    <Field name={`email-${item.id}`} label={t('field.email')} help={t('help.emailOverride')}>
                      <input
                        value={String(decision.email ?? '')}
                        disabled={viewOnly}
                        onChange={(e) =>
                          onPatch(item.source_key, { email: e.target.value, drop_email: false, link_login: '' })
                        }
                      />
                    </Field>
                    {linkChoice !== '' ? (
                      <Field name={`link-${item.id}`} label={t('field.linkLogin')} help={t('help.linkLogin')}>
                        <button
                          type="button"
                          className="captainimport-text-btn"
                          disabled={viewOnly}
                          onClick={() =>
                            onPatch(item.source_key, { link_login: linkChoice, drop_email: false })
                          }
                        >
                          {t('choice.linkLogin', { username: linkChoice })}
                        </button>
                      </Field>
                    ) : null}
                  </>
                ) : null}
                {item.kind === 'person' && loginTaken ? (
                  <Field name={`user-${item.id}`} label={t('field.username')} help={t('help.usernameOverride')}>
                    <input
                      value={String(decision.username ?? loginTaken.suggestion?.username ?? '')}
                      disabled={viewOnly}
                      onChange={(e) => onPatch(item.source_key, { username: e.target.value })}
                    />
                  </Field>
                ) : null}
                {destPick ? (
                  <>
                    <Field name={`dest-type-${item.id}`} label={t('field.destination')} help={t('help.destination')}>
                      <input
                        value={String(decision.destination_type ?? '')}
                        disabled={viewOnly}
                        onChange={(e) => onPatch(item.source_key, { destination_type: e.target.value })}
                      />
                    </Field>
                    <Field name={`dest-id-${item.id}`} label={t('field.destinationId')} help={t('help.destination')}>
                      <input
                        value={String(decision.destination_id ?? '')}
                        disabled={viewOnly}
                        onChange={(e) => onPatch(item.source_key, { destination_id: e.target.value })}
                      />
                    </Field>
                  </>
                ) : null}
                {renumber ? (
                  <Field name={`renumber-${item.id}`} label={t('field.number')} help={t('help.renumber')}>
                    <input
                      value={String(decision.number ?? renumber.suggestion?.number ?? '')}
                      disabled={viewOnly}
                      onChange={(e) => onPatch(item.source_key, { number: e.target.value })}
                    />
                  </Field>
                ) : null}
                {item.kind === 'contact' || item.kind === 'contact_list' ? (
                  <Field name={`owner-${item.id}`} label={t('field.owner')} help={t('help.owner')}>
                    <input
                      value={String(decision.owner_ref ?? item.payload?.owner_ref ?? '')}
                      disabled={viewOnly}
                      onChange={(e) => onPatch(item.source_key, { owner_ref: e.target.value })}
                    />
                  </Field>
                ) : null}
              </td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}
