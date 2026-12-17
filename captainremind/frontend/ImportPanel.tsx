import { useMemo, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Panel, Table } from '@captaincore/ui';
import { call, csvCell, downloadText, parseCsv, type Options, type ReminderType } from './remindTypes';

type Result = {
  total: number;
  valid: number;
  created: number;
  updated: number;
  dry_run: boolean;
  errors: { row: number; errors: Record<string, string[]> }[];
};

const BASE_FIELDS = ['contact_name', 'phones', 'due_date', 'due_time', 'external_id', 'email', 'escalation_phone', 'consent'] as const;

/** Header names people commonly use, per field. Matching ignores case and punctuation. */
const GUESS: Record<string, string[]> = {
  contact_name: ['name', 'contactname', 'patient', 'customer', 'client', 'fullname', 'contact'],
  phones: ['phone', 'phones', 'mobile', 'cell', 'telephone', 'tel', 'number', 'phonenumber'],
  due_date: ['date', 'duedate', 'appointmentdate', 'day', 'appointment'],
  due_time: ['time', 'duetime', 'appointmenttime', 'start', 'starttime'],
  external_id: ['id', 'ref', 'reference', 'bookingid', 'appointmentid', 'externalid'],
  email: ['email', 'emailaddress', 'mail'],
  escalation_phone: ['emergencycontact', 'nextofkin', 'carer', 'escalationphone'],
  consent: ['consent', 'optin'],
};

const norm = (s: string): string => s.toLowerCase().replace(/[^a-z0-9]/g, '');

export function ImportPanel({ options, types, onImported }: { options: Options; types: ReminderType[]; onImported: () => void }) {
  const t = useT('captainremind');
  const [typeId, setTypeId] = useState(types[0]?.id ?? '');
  const [fileName, setFileName] = useState('');
  const [headers, setHeaders] = useState<string[]>([]);
  const [rows, setRows] = useState<Record<string, string>[]>([]);
  const [mapping, setMapping] = useState<Record<string, string>>({});
  const [result, setResult] = useState<Result | null>(null);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [over, setOver] = useState(false);
  const type = types.find((x) => x.id === typeId);

  const fields = useMemo(
    () => [...BASE_FIELDS.map((f) => ({ key: f as string, label: t(`import.field.${f}`), required: ['contact_name', 'phones', 'due_date'].includes(f) })),
      ...(type?.variables ?? []).map((v) => ({ key: `var.${v.key}`, label: v.label, required: v.required }))],
    [type, t],
  );

  function guess(hs: string[], list: { key: string; label: string }[]): Record<string, string> {
    const map: Record<string, string> = {};
    for (const f of list) {
      const names = f.key.startsWith('var.') ? [norm(f.key.slice(4)), norm(f.label)] : (GUESS[f.key] ?? []);
      const hit = hs.find((h) => names.includes(norm(h)));
      if (hit) {
        map[f.key] = hit;
      }
    }
    return map;
  }

  function load(file: File): void {
    setError('');
    setResult(null);
    const reader = new FileReader();
    reader.onload = () => {
      const parsed = parseCsv(String(reader.result ?? ''));
      if (parsed.headers.length === 0 || parsed.rows.length === 0) {
        setError(t('import.empty'));
        return;
      }
      setFileName(file.name);
      setHeaders(parsed.headers);
      setRows(parsed.rows);
      setMapping(guess(parsed.headers, fields));
    };
    reader.readAsText(file);
  }

  async function run(dry: boolean): Promise<void> {
    setBusy(dry ? 'check' : 'import');
    setError('');
    try {
      const res = await call<Result>('POST', '/api/v1/captainremind/import', { type_id: typeId, rows, mapping, dry_run: dry });
      setResult(res);
      if (!dry) {
        onImported();
      }
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy('');
    }
  }

  function sample(): void {
    const cols = ['Name', 'Mobile', 'Date', 'Time', 'Reference', ...(type?.variables ?? []).map((v) => v.label)];
    const line = ['Alex Morgan', '07700 900123', new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10), '10:30', 'A-1001', ...(type?.variables ?? []).map((v) => v.example ?? '')];
    downloadText(`${(type?.name ?? 'reminders').replace(/\s+/g, '-').toLowerCase()}-sample.csv`, [cols, line].map((r) => r.map(csvCell).join(',')).join('\n') + '\n');
  }

  const missing = fields.filter((f) => f.required && !mapping[f.key]);

  return (
    <div>
      <Panel title={t('import.title')}>
        <p className="rm-muted">{t('import.lede')}</p>
        <Fields>
          <Field name="import_type" label={t('field.type')} help={t('help.import_type')}>
            <select
              value={typeId}
              onChange={(e) => {
                setTypeId(e.target.value);
                setResult(null);
              }}
            >
              {types.map((x) => (
                <option key={x.id} value={x.id}>
                  {x.name}
                </option>
              ))}
            </select>
          </Field>
        </Fields>
        <div
          className={`rm-drop${over ? ' is-over' : ''}`}
          onDragOver={(e) => {
            e.preventDefault();
            setOver(true);
          }}
          onDragLeave={() => setOver(false)}
          onDrop={(e) => {
            e.preventDefault();
            setOver(false);
            const f = e.dataTransfer.files[0];
            if (f) {
              load(f);
            }
          }}
        >
          <strong>{fileName ? t('import.loaded', { file: fileName, rows: rows.length }) : t('import.drop')}</strong>
          <span className="rm-inline">
            <label className="rm-inline">
              <input
                type="file"
                accept=".csv,text/csv"
                onChange={(e) => {
                  const f = e.target.files?.[0];
                  if (f) {
                    load(f);
                  }
                }}
              />
            </label>
            <Button type="button" variant="ghost" viewOk onClick={sample} disabled={!type}>
              {t('import.sample')}
            </Button>
          </span>
          <span className="rm-muted">{t('import.formats')}</span>
        </div>
      </Panel>

      {headers.length ? (
        <Panel title={t('import.mapping')}>
          <p className="rm-muted">{t('import.mapping_lede')}</p>
          <div className="rm-mapping">
            {fields.map((f) => (
              <Field key={f.key} name={`map_${f.key}`} label={f.label + (f.required ? ' *' : '')} help={t(f.key.startsWith('var.') ? 'help.map_variable' : `help.map.${f.key}`)}>
                <select value={mapping[f.key] ?? ''} onChange={(e) => setMapping({ ...mapping, [f.key]: e.target.value })}>
                  <option value="">{t('import.not_in_file')}</option>
                  {headers.map((h) => (
                    <option key={h} value={h}>
                      {h}
                    </option>
                  ))}
                </select>
              </Field>
            ))}
          </div>
          <h4 className="rm-section-title">{t('import.preview')}</h4>
          <Table
            columns={fields.filter((f) => mapping[f.key]).map((f) => ({ key: f.key, header: f.label }))}
            rows={rows.slice(0, 5).map((r, i) => {
              const row: Record<string, string> & { key: string } = { key: String(i) };
              for (const f of fields) {
                if (mapping[f.key]) {
                  row[f.key] = r[mapping[f.key]] ?? '';
                }
              }
              return row;
            })}
          />
          {missing.length ? <Alert tone="warning">{t('import.missing', { fields: missing.map((f) => f.label).join(', ') })}</Alert> : null}
          <div className="rm-inline rm-panel-gap">
            <Button type="button" variant="secondary" busy={busy === 'check'} disabled={missing.length > 0 || !options.can.write} onClick={() => void run(true)}>
              {t('import.check')}
            </Button>
            <Button variant="primary" type="button" busy={busy === 'import'} disabled={missing.length > 0 || !options.can.write} onClick={() => void run(false)}>
              {t('import.run', { rows: rows.length })}
            </Button>
          </div>
        </Panel>
      ) : null}

      {error ? <Alert tone="danger">{error}</Alert> : null}
      {result ? (
        <Panel title={result.dry_run ? t('import.check_result') : t('import.done')}>
          <p>
            {result.dry_run
              ? t('import.summary_dry', { valid: result.valid, total: result.total })
              : t('import.summary', { created: result.created, updated: result.updated, total: result.total })}
          </p>
          {result.errors.length ? (
            <Table
              columns={[
                { key: 'row', header: t('import.col.row') },
                { key: 'problem', header: t('import.col.problem') },
              ]}
              rows={result.errors.map((e) => ({
                key: String(e.row),
                row: e.row,
                problem: Object.entries(e.errors)
                  .map(([k, v]) => `${k.replace('variables.', '')}: ${(v as string[]).map((x) => t(`error.${x}`)).join(', ')}`)
                  .join(' · '),
              }))}
            />
          ) : null}
        </Panel>
      ) : null}
    </div>
  );
}
