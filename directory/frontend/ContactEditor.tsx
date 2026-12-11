import { type FormEvent } from 'react';
import { Field, Fields } from '@captaincore/ui';

export type ContactKind = 'external' | 'private';

export type ContactDraft = {
  kind: ContactKind;
  name: string;
  number: string;
  secondary: string;
  email: string;
  organization: string;
  notes: string;
  team_id: string;
};

export type TeamOpt = { id: string; name: string };

export function emptyDraft(kind: ContactKind = 'external'): ContactDraft {
  return { kind, name: '', number: '', secondary: '', email: '', organization: '', notes: '', team_id: '' };
}

export function draftFromContact(row: {
  kind: string;
  name: string;
  number?: string;
  primary_number?: string;
  secondary_number?: string | null;
  email?: string | null;
  organization?: string | null;
  notes?: string | null;
  team_id?: string | null;
}): ContactDraft {
  return {
    kind: row.kind === 'private' ? 'private' : 'external',
    name: row.name,
    number: row.number || row.primary_number || '',
    secondary: row.secondary_number ?? '',
    email: row.email ?? '',
    organization: row.organization ?? '',
    notes: row.notes ?? '',
    team_id: row.team_id ?? '',
  };
}

export function contactPayload(draft: ContactDraft): Record<string, unknown> {
  const payload: Record<string, unknown> = {
    kind: draft.kind,
    name: draft.name.trim(),
    primary_number: draft.number.trim(),
    secondary_number: draft.secondary.trim() || null,
    email: draft.email.trim() || null,
    organization: draft.organization.trim() || null,
    notes: draft.notes.trim() || null,
  };
  if (draft.kind === 'external') {
    payload.team_id = draft.team_id.trim() || null;
  }
  return payload;
}

export function contactPatch(draft: ContactDraft): Record<string, unknown> {
  const payload = contactPayload(draft);
  delete payload.kind;
  return payload;
}

export function contactSaveError(
  status: number,
  data: Record<string, unknown>,
  t: (key: string) => string,
): string {
  // codes holds the raw values; fields holds readable text.
  const fields = (data.codes ?? data.fields ?? {}) as Record<string, unknown>;
  const codes: string[] = [];
  for (const value of Object.values(fields)) {
    if (Array.isArray(value)) {
      for (const code of value) {
        if (typeof code === 'string') codes.push(code);
      }
    }
  }
  if (codes.includes('unique')) return t('error.duplicate');
  if (codes.includes('immutable_internal')) return t('error.internal_create');
  if (codes.includes('unknown')) return t('error.team');
  if (status === 403) return t('error.save');
  if (typeof data.message === 'string' && data.message !== '') return data.message;
  return t('error.save');
}

export function kindClass(kind: string): string {
  if (kind === 'internal') return 'dir-kind is-internal';
  if (kind === 'private') return 'dir-kind is-private';
  return 'dir-kind is-external';
}

type Props = {
  formId: string;
  t: (key: string) => string;
  draft: ContactDraft;
  onChange: (next: ContactDraft) => void;
  onSubmit: (e: FormEvent) => void;
  /** Admin company contact: team picker, no kind radios. Portal: personal only. */
  mode: 'admin' | 'portal';
  teams?: TeamOpt[];
};

export function ContactEditor({ formId, t, draft, onChange, onSubmit, mode, teams = [] }: Props) {
  function set(patch: Partial<ContactDraft>): void {
    onChange({ ...draft, ...patch });
  }

  return (
    <form id={formId} onSubmit={onSubmit} className="dir-contact-form">
      <Fields compact>
        <Field name={formId + '-name'} label={t('field.name')} help={t('help.name')}>
          <input
            value={draft.name}
            onChange={(e) => set({ name: e.target.value })}
            required
            maxLength={128}
            autoComplete="off"
            autoFocus
          />
        </Field>
        <Field name={formId + '-number'} label={t('field.number')} help={t('help.number')}>
          <input
            value={draft.number}
            onChange={(e) => set({ number: e.target.value })}
            required
            maxLength={64}
            inputMode="tel"
            autoComplete="off"
          />
        </Field>
        <Field name={formId + '-secondary'} label={t('field.secondary')} help={t('help.secondary')}>
          <input
            value={draft.secondary}
            onChange={(e) => set({ secondary: e.target.value })}
            maxLength={64}
            inputMode="tel"
            autoComplete="off"
          />
        </Field>
        <Field name={formId + '-email'} label={t('field.email')} help={t('help.email')}>
          <input value={draft.email} onChange={(e) => set({ email: e.target.value })} maxLength={255} />
        </Field>
        <Field name={formId + '-org'} label={t('field.organization')} help={t('help.organization')}>
          <input
            value={draft.organization}
            onChange={(e) => set({ organization: e.target.value })}
            maxLength={128}
          />
        </Field>
        {mode === 'admin' ? (
          <Field name={formId + '-team'} label={t('field.team')} help={t('help.contact_team')}>
            <select value={draft.team_id} onChange={(e) => set({ team_id: e.target.value })}>
              <option value="">{t('team.global')}</option>
              {teams.map((team) => (
                <option key={team.id} value={team.id}>
                  {team.name}
                </option>
              ))}
            </select>
          </Field>
        ) : null}
        <Field name={formId + '-notes'} label={t('field.notes')} help={t('help.notes')}>
          <input value={draft.notes} onChange={(e) => set({ notes: e.target.value })} maxLength={255} />
        </Field>
      </Fields>
    </form>
  );
}
