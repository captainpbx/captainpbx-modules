import './directory.css';

export type DirCaps = {
  office: number;
  team: number;
  apply: number;
  hard: number;
  blf: number;
  soft: number;
};

export const DEFAULT_DIR_CAPS: DirCaps = {
  office: 15,
  team: 40,
  apply: 40,
  hard: 500,
  blf: 40,
  soft: 200,
};

export function capsFromApi(data: Record<string, unknown> | undefined): DirCaps {
  const raw = (data?.caps as Record<string, unknown> | undefined) ?? {};
  return {
    office: Number(raw.office_starter ?? DEFAULT_DIR_CAPS.office),
    team: Number(raw.team_starter ?? DEFAULT_DIR_CAPS.team),
    apply: Number(raw.starter_apply ?? DEFAULT_DIR_CAPS.apply),
    hard: Number(raw.favorites_hard ?? data?.hard_cap ?? DEFAULT_DIR_CAPS.hard),
    blf: Number(raw.favorites_blf ?? data?.blf_slice ?? DEFAULT_DIR_CAPS.blf),
    soft: Number(raw.favorites_soft ?? data?.soft_cap ?? DEFAULT_DIR_CAPS.soft),
  };
}

export function fillLimits(template: string, caps: DirCaps, extra: Record<string, string | number> = {}): string {
  let out = template;
  const map: Record<string, string | number> = {
    office: caps.office,
    team: caps.team,
    apply: caps.apply,
    hard: caps.hard,
    blf: caps.blf,
    soft: caps.soft,
    ...extra,
  };
  for (const [key, value] of Object.entries(map)) {
    out = out.split('{' + key + '}').join(String(value));
  }
  return out;
}

export function LimitsHelp({
  t,
  caps,
  count,
  compact = false,
}: {
  t: (key: string) => string;
  caps: DirCaps;
  count?: number;
  compact?: boolean;
}) {
  if (count == null) {
    return null;
  }
  return (
    <div className={compact ? 'dir-limits is-compact' : 'dir-limits'} role="note">
      <p className="dir-fav-meta">{fillLimits(t('favorites.meta'), caps, { count })}</p>
    </div>
  );
}
