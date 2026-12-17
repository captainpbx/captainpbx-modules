import { useCallback, useEffect, useMemo, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { api, NOTIFICATIONS_CHANGED } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { BRAND_CHANGE_EVENT, readBrandName, readBrandProduct } from '@captaincore/theme';
import { Alert, BootSplash, Button, Page, Tabs, useToast } from '@captaincore/ui';
import { NotesPanel } from './NotesPanel';
import { EndpointAlertsPanel } from './EndpointAlertsPanel';
import './systemwatch.css';

export const routePath = '/systemwatch';

type LayoutItem = { id: string; order: number; x: number; y: number; w: number; h: number; hidden: boolean };

type Widget = {
  id: string;
  title: string;
  order: number;
  w: number;
  h: number;
  data: Record<string, unknown>;
  generated_at?: string;
};

type SystemWatchSnapshot = {
  generated_at?: string;
  workspace?: 'system' | 'tenant';
  widgets?: Widget[];
};

type Metric = { id?: string; name?: string; value?: number | null; unit?: string; detail?: number | null; status?: string };
type StatusRow = { id?: string; label?: string; status?: string; detail?: string };
type FsRow = {
  id?: string;
  mount?: string;
  fstype?: string;
  used_pct?: number | null;
  used_bytes?: number | null;
  free_bytes?: number | null;
  total_bytes?: number | null;
  status?: string;
};
type AlertRow = {
  id?: string;
  severity?: string;
  title?: string;
  body?: string;
  read_at?: string | null;
  href?: string | null;
  action?: string | null;
};
type HistoryPoint = Record<string, unknown>;
type HealthRange = 'today' | '7d' | '30d';

const POLL_MS = 15000;
const MIN_W = 3;
const MAX_W = 12;
const MIN_H = 2;
const MAX_H = 6;
const MAX_Y = 40;
const LAYOUT_VERSION = 10;

const KNOWN_WIDGETS = new Set([
  'system_health',
  'process_status',
  'notes',
  'disk_usage',
  'asterisk_connection',
  'alerts',
  'endpoints',
]);

type Translate = (key: string, vars?: Record<string, string | number>) => string;

function widgetTitle(t: Translate, widget: Widget | undefined, id: string): string {
  return KNOWN_WIDGETS.has(id) ? t('title.' + id) : (widget?.title ?? id);
}

function widgetBlurb(t: Translate, id: string, workspace: 'system' | 'tenant'): string {
  if (!KNOWN_WIDGETS.has(id)) {
    return '';
  }
  return t(id === 'alerts' && workspace === 'tenant' ? 'blurb.alerts_tenant' : 'blurb.' + id);
}

function statusLabel(t: Translate, status: string | undefined): string {
  const known = ['ok', 'up', 'down', 'degraded', 'warning', 'critical', 'error', 'unknown'];
  return t('status.' + (status && known.includes(status) ? status : 'unknown'));
}

function hasError(data: Record<string, unknown>): boolean {
  return typeof data.error === 'string' && data.error !== '';
}

function layoutPrefKeys(workspace: 'system' | 'tenant'): { layout: string; version: string } {
  return workspace === 'tenant'
    ? { layout: 'pulse_layout_tenant', version: 'pulse_layout_tenant_version' }
    : { layout: 'pulse_layout_system', version: 'pulse_layout_system_version' };
}
const HISTORY_KEYS: Record<string, string> = {
  cpu: 'cpu',
  memory: 'memory',
  load: 'load',
  disk: 'disk',
  network: 'network',
  disk_io: 'disk_io',
};
const HEALTH_RANGES = ['today', '7d', '30d'] as const;

function clamp(n: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, n));
}

function statusClass(status: string | undefined): string {
  if (status === 'up' || status === 'ok') return 'is-ok';
  if (status === 'degraded' || status === 'warning') return 'is-warn';
  if (status === 'down' || status === 'critical' || status === 'error') return 'is-bad';
  return 'is-muted';
}

function processRank(status: string | undefined): number {
  if (status === 'down' || status === 'critical' || status === 'error') return 0;
  if (status === 'degraded' || status === 'warning') return 1;
  if (status === 'unknown') return 2;
  return 3;
}

function formatBytes(n: number | null | undefined): string {
  if (typeof n !== 'number' || !Number.isFinite(n) || n < 0) {
    return '—';
  }
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let v = n;
  let i = 0;
  while (v >= 1024 && i < units.length - 1) {
    v /= 1024;
    i++;
  }
  return `${v.toFixed(v >= 10 || i === 0 ? 0 : 1)} ${units[i]}`;
}

function formatRate(bps: number | null | undefined): string {
  if (typeof bps !== 'number' || !Number.isFinite(bps) || bps < 0) {
    return '—';
  }
  return `${formatBytes(bps)}/s`;
}

function formatDuration(sec: unknown): string {
  if (typeof sec !== 'number' || !Number.isFinite(sec) || sec < 0) {
    return '—';
  }
  const d = Math.floor(sec / 86400);
  const h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60);
  if (d > 0) {
    return `${d}d ${h}h`;
  }
  if (h > 0) {
    return `${h}h ${m}m`;
  }
  return `${m}m`;
}

function formatUpdated(iso: string | undefined): string {
  if (!iso) {
    return '';
  }
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
}

function asList<T>(value: unknown): T[] {
  return Array.isArray(value) ? (value as T[]) : [];
}

function rectsOverlap(a: LayoutItem, b: LayoutItem): boolean {
  return a.x < b.x + b.w && a.x + a.w > b.x && a.y < b.y + b.h && a.y + a.h > b.y;
}

function packItems(items: LayoutItem[]): LayoutItem[] {
  const byId = new Map(items.map((row) => [row.id, { ...row }]));
  let x = 0;
  let y = 0;
  let rowH = 0;
  const visible = [...items].filter((row) => !row.hidden).sort((a, b) => a.order - b.order);
  for (const item of visible) {
    const row = byId.get(item.id);
    if (!row) {
      continue;
    }
    if (x + row.w > MAX_W) {
      x = 0;
      y += rowH;
      rowH = 0;
    }
    row.x = x;
    row.y = y;
    row.order = y * MAX_W + x;
    x += row.w;
    rowH = Math.max(rowH, row.h);
  }
  return items.map((row) => byId.get(row.id) ?? row);
}

function resolveOverlaps(items: LayoutItem[], movedId: string): LayoutItem[] {
  const next = items.map((row) => ({ ...row }));
  const moved = next.find((row) => row.id === movedId);
  if (!moved || moved.hidden) {
    return next;
  }
  moved.x = clamp(moved.x, 0, MAX_W - moved.w);
  moved.y = clamp(moved.y, 0, MAX_Y);
  let changed = true;
  let guard = 0;
  while (changed && guard < 48) {
    changed = false;
    guard += 1;
    for (const other of next) {
      if (other.id === moved.id || other.hidden) {
        continue;
      }
      if (rectsOverlap(moved, other)) {
        other.y = clamp(moved.y + moved.h, 0, MAX_Y);
        other.order = other.y * MAX_W + other.x;
        changed = true;
      }
    }
  }
  moved.order = moved.y * MAX_W + moved.x;
  return next;
}

function hasPlacement(saved: LayoutItem[]): boolean {
  return saved.some((row) => row.x > 0 || row.y > 0);
}

function layoutHasOverlap(items: LayoutItem[]): boolean {
  const vis = items.filter((row) => !row.hidden);
  for (let i = 0; i < vis.length; i++) {
    for (let j = i + 1; j < vis.length; j++) {
      if (rectsOverlap(vis[i], vis[j])) {
        return true;
      }
    }
  }
  return false;
}

function catalogSizes(widgets: Widget[], items: LayoutItem[], showAll = false): LayoutItem[] {
  const byId = new Map(widgets.map((w) => [w.id, w]));
  return items.map((row, index) => {
    const w = byId.get(row.id);
    return {
      ...row,
      hidden: showAll ? false : (row.hidden ?? false),
      order: w?.order ?? row.order ?? index,
      x: 0,
      y: 0,
      w: clamp(w?.w ?? row.w ?? 6, MIN_W, MAX_W),
      h: clamp(w?.h ?? row.h ?? 3, MIN_H, MAX_H),
    };
  });
}

function mergeLayout(widgets: Widget[], saved: LayoutItem[], forcePack = false): LayoutItem[] {
  const byId = new Map(saved.map((row) => [row.id, row]));
  const merged = widgets.map((w, index) => {
    const row = byId.get(w.id);
    return {
      id: w.id,
      order: row?.order ?? w.order ?? index,
      x: row?.x ?? 0,
      y: row?.y ?? 0,
      w: clamp(row?.w ?? w.w ?? 6, MIN_W, MAX_W),
      h: clamp(row?.h ?? w.h ?? 3, MIN_H, MAX_H),
      hidden: row?.hidden ?? false,
    };
  });
  if (forcePack || saved.length === 0 || !hasPlacement(merged) || layoutHasOverlap(merged)) {
    return packItems(catalogSizes(widgets, merged, forcePack || saved.length === 0));
  }
  return merged;
}

export function SystemWatchPage({
  tenantId = '',
  onGo,
}: {
  tenantId?: string;
  onGo?: (path: string) => void;
}) {
  const t = useT('systemwatch');
  const [brand, setBrand] = useState(() => `${readBrandName()} ${readBrandProduct()}`.trim());
  const [pulse, setPulse] = useState<SystemWatchSnapshot | null>(null);
  const [layout, setLayout] = useState<LayoutItem[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [dragging, setDragging] = useState<string | null>(null);
  const [catalogOpen, setCatalogOpen] = useState(false);
  const [loaded, setLoaded] = useState<Set<string>>(() => new Set());
  const [failed, setFailed] = useState<Set<string>>(() => new Set());
  const layoutRef = useRef(layout);
  const draggingRef = useRef<string | null>(null);
  const gridRef = useRef<HTMLDivElement | null>(null);
  const catalogRef = useRef<HTMLDivElement | null>(null);
  const saveTimer = useRef<number | null>(null);

  useEffect(() => {
    layoutRef.current = layout;
  }, [layout]);

  useEffect(() => {
    const sync = (): void => setBrand(`${readBrandName()} ${readBrandProduct()}`.trim());
    window.addEventListener(BRAND_CHANGE_EVENT, sync);
    return () => window.removeEventListener(BRAND_CHANGE_EVENT, sync);
  }, []);

  useEffect(() => {
    if (!catalogOpen) {
      return;
    }
    function onDoc(e: MouseEvent): void {
      if (catalogRef.current && !catalogRef.current.contains(e.target as Node)) {
        setCatalogOpen(false);
      }
    }
    document.addEventListener('mousedown', onDoc);
    return () => document.removeEventListener('mousedown', onDoc);
  }, [catalogOpen]);

  const pulseRef = useRef(pulse);
  const genRef = useRef(0);
  const inFlight = useRef(new Set<string>());

  useEffect(() => {
    pulseRef.current = pulse;
  }, [pulse]);

  const applyWidget = useCallback((tile: Widget, generatedAt?: string) => {
    setPulse((prev: SystemWatchSnapshot | null) => {
      const widgets = [...(prev?.widgets ?? [])];
      const idx = widgets.findIndex((row: Widget) => row.id === tile.id);
      if (idx === -1) {
        widgets.push(tile);
      } else {
        widgets[idx] = { ...widgets[idx], ...tile };
      }
      const nextAt =
        generatedAt && (!prev?.generated_at || generatedAt > prev.generated_at)
          ? generatedAt
          : prev?.generated_at;
      return { ...prev, generated_at: nextAt, widgets };
    });
    setLoaded((prev: Set<string>) => {
      if (prev.has(tile.id)) {
        return prev;
      }
      const next = new Set(prev);
      next.add(tile.id);
      return next;
    });
    setFailed((prev: Set<string>) => {
      if (!prev.has(tile.id)) {
        return prev;
      }
      const next = new Set(prev);
      next.delete(tile.id);
      return next;
    });
    setError(null);
  }, []);

  const loadWidget = useCallback(
    async (id: string, gen: number, force = false) => {
      if (!force && inFlight.current.has(id)) {
        return;
      }
      inFlight.current.add(id);
      try {
        const res = await api('GET', '/api/v1/systemwatch/widgets/' + encodeURIComponent(id));
        if (gen !== genRef.current) {
          return;
        }
        if (!res.ok) {
          const hadData = (pulseRef.current?.widgets ?? []).some(
            (row: Widget) => row.id === id && row.data && Object.keys(row.data).length > 0,
          );
          if (hadData) {
            return;
          }
          setFailed((prev: Set<string>) => {
            if (prev.has(id)) {
              return prev;
            }
            const next = new Set(prev);
            next.add(id);
            return next;
          });
          setLoaded((prev: Set<string>) => {
            if (prev.has(id)) {
              return prev;
            }
            const next = new Set(prev);
            next.add(id);
            return next;
          });
          return;
        }
        const tile = res.data.widget as Widget | undefined;
        if (tile && typeof tile.id === 'string') {
          applyWidget(tile, typeof tile.generated_at === 'string' ? tile.generated_at : undefined);
        }
      } finally {
        inFlight.current.delete(id);
      }
    },
    [applyWidget],
  );

  const loadWidgets = useCallback(
    (ids: string[], gen: number) => {
      for (const id of ids) {
        void loadWidget(id, gen);
      }
    },
    [loadWidget],
  );

  useEffect(() => {
    const gen = ++genRef.current;
    inFlight.current.clear();
    setLoaded(new Set());
    setFailed(new Set());
    setError(null);
    setPulse((prev: SystemWatchSnapshot | null) =>
      prev
        ? {
            ...prev,
            widgets: (prev.widgets ?? []).map((row: Widget) => ({ ...row, data: {} })),
          }
        : prev,
    );

    void (async () => {
      try {
        const [prefs, cat] = await Promise.all([
          api('GET', '/api/v1/auth/preferences'),
          api('GET', '/api/v1/systemwatch/widgets'),
        ]);
        if (gen !== genRef.current) {
          return;
        }
        if (!cat.ok) {
          if (cat.status === 403) {
            setError(t('error.no_access'));
            return;
          }
          const detail =
            typeof cat.data.message === 'string' && cat.data.message.trim() !== ''
              ? cat.data.message
              : cat.status === 401
                ? 'Sign in again.'
                : 'HTTP ' + String(cat.status);
          setError(t('error.unavailable', { detail }));
          return;
        }
        const shells = (Array.isArray(cat.data.widgets) ? (cat.data.widgets as Widget[]) : []).map((row) => ({
          ...row,
          data: {},
        }));
        const workspace: 'system' | 'tenant' = cat.data.workspace === 'tenant' ? 'tenant' : 'system';
        setPulse({
          workspace,
          widgets: shells,
        });
        let saved: LayoutItem[] = [];
        let savedVersion = 0;
        const keys = layoutPrefKeys(workspace);
        if (prefs.ok && prefs.data.preferences && typeof prefs.data.preferences === 'object') {
          const bag = prefs.data.preferences as Record<string, unknown>;
          const layoutRaw = bag[keys.layout];
          const versionRaw = bag[keys.version];
          savedVersion = typeof versionRaw === 'number' ? versionRaw : 0;
          saved = (Array.isArray(layoutRaw) ? (layoutRaw as LayoutItem[]) : []).map((row) => ({
            ...row,
            x: typeof row.x === 'number' ? row.x : 0,
            y: typeof row.y === 'number' ? row.y : 0,
          }));
        }
        const stale = savedVersion !== LAYOUT_VERSION;
        const merged = mergeLayout(shells, saved, stale);
        setLayout(merged);
        layoutRef.current = merged;
        if (stale || saved.length === 0 || !hasPlacement(merged) || layoutHasOverlap(merged)) {
          void api('PUT', '/api/v1/auth/preferences', {
            [keys.layout]: merged,
            [keys.version]: LAYOUT_VERSION,
          });
        }
        loadWidgets(
          shells.map((row: Widget) => row.id),
          gen,
        );
      } catch {
        if (gen === genRef.current) {
          setError(t('error.unavailable_network'));
        }
      }
    })();

    const onAlerts = (): void => void loadWidget('alerts', genRef.current, true);
    window.addEventListener(NOTIFICATIONS_CHANGED, onAlerts);
    const pollTimer = window.setInterval(() => {
      if (document.hidden) {
        return;
      }
      const ids = (pulseRef.current?.widgets ?? []).map((row: Widget) => row.id);
      loadWidgets(ids, genRef.current);
    }, POLL_MS);
    return () => {
      window.clearInterval(pollTimer);
      window.removeEventListener(NOTIFICATIONS_CHANGED, onAlerts);
      genRef.current += 1;
    };
  }, [loadWidget, loadWidgets, tenantId, t]);

  function persistLayout(next: LayoutItem[]): void {
    const ordered = next.map((row) => ({ ...row, order: row.y * MAX_W + row.x }));
    setLayout(ordered);
    layoutRef.current = ordered;
    if (saveTimer.current !== null) {
      window.clearTimeout(saveTimer.current);
    }
    const keys = layoutPrefKeys(pulseRef.current?.workspace === 'tenant' ? 'tenant' : 'system');
    saveTimer.current = window.setTimeout(() => {
      void api('PUT', '/api/v1/auth/preferences', {
        [keys.layout]: ordered,
        [keys.version]: LAYOUT_VERSION,
      });
    }, 250);
  }

  function resetLayout(): void {
    const widgets = pulse?.widgets ?? [];
    if (widgets.length === 0) {
      return;
    }
    persistLayout(packItems(catalogSizes(widgets, layoutRef.current, true)));
  }

  function patchTile(id: string, patch: Partial<LayoutItem>): void {
    let next = layoutRef.current.map((row: LayoutItem) => (row.id === id ? { ...row, ...patch } : row));
    if (patch.hidden === false) {
      next = resolveOverlaps(next, id);
    }
    persistLayout(next);
  }

  function gridMetrics(): { colW: number; rowPitch: number } {
    const grid = gridRef.current;
    if (!grid) {
      return { colW: 80, rowPitch: 84 };
    }
    const styles = getComputedStyle(grid);
    const rowH = parseFloat(styles.gridAutoRows) || 84;
    const gap = parseFloat(styles.rowGap) || 0;
    return { colW: grid.clientWidth / MAX_W, rowPitch: rowH + gap };
  }

  function onMovePointerDown(e: ReactPointerEvent<HTMLElement>, id: string): void {
    if (e.button !== 0) {
      return;
    }
    const tile = layoutRef.current.find((row: LayoutItem) => row.id === id);
    if (!tile || !gridRef.current) {
      return;
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const originX = tile.x;
    const originY = tile.y;
    let started = false;

    function move(ev: PointerEvent): void {
      const dx = ev.clientX - startX;
      const dy = ev.clientY - startY;
      if (!started) {
        if (Math.hypot(dx, dy) < 8) {
          return;
        }
        started = true;
        draggingRef.current = id;
        setDragging(id);
      }
      ev.preventDefault();
      const { colW, rowPitch } = gridMetrics();
      const x = clamp(originX + Math.round(dx / colW), 0, MAX_W - tile.w);
      const y = clamp(originY + Math.round(dy / rowPitch), 0, MAX_Y);
      const next = layoutRef.current.map((row: LayoutItem) => (row.id === id ? { ...row, x, y } : row));
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      window.removeEventListener('pointercancel', up);
      draggingRef.current = null;
      setDragging(null);
      if (started) {
        persistLayout(resolveOverlaps(layoutRef.current, id));
      }
    }

    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
  }

  function onResizePointerDown(e: ReactPointerEvent<HTMLSpanElement>, id: string): void {
    e.preventDefault();
    e.stopPropagation();
    const grid = gridRef.current;
    const tile = layoutRef.current.find((row: LayoutItem) => row.id === id);
    if (!grid || !tile) {
      return;
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const startW = tile.w;
    const startH = tile.h;
    const startCol = tile.x;

    function move(ev: PointerEvent): void {
      const { colW, rowPitch } = gridMetrics();
      const w = clamp(startW + Math.round((ev.clientX - startX) / colW), MIN_W, MAX_W);
      const h = clamp(startH + Math.round((ev.clientY - startY) / rowPitch), MIN_H, MAX_H);
      const x = clamp(startCol, 0, MAX_W - w);
      const next = layoutRef.current.map((row: LayoutItem) => (row.id === id ? { ...row, w, h, x } : row));
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      persistLayout(layoutRef.current);
    }

    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
  }

  const widgetsById = useMemo(() => {
    const map = new Map<string, Widget>();
    for (const w of pulse?.widgets ?? []) {
      map.set(w.id, w);
    }
    return map;
  }, [pulse]);

  const visible = layout.filter((row) => !row.hidden);
  const workspace = pulse?.workspace === 'tenant' ? 'tenant' : 'system';
  const pageTitle = workspace === 'tenant' ? t('page.title_tenant') : t('page.title_platform');
  const pageLede =
    workspace === 'tenant'
      ? t('page.lede_tenant', { brand: brand || 'CaptainPBX' })
      : t('page.lede_platform', { brand: brand || 'CaptainPBX' });

  return (
    <Page
      className="pulse"
      title={pageTitle}
      lede={pageLede}
      meta={pulse?.generated_at ? <small>{t('updated', { when: formatUpdated(pulse.generated_at) })}</small> : null}
      actions={
        <>
          <Button
            variant="secondary"
            viewOk
            disabled={refreshing}
            onClick={() => {
              setRefreshing(true);
              const ids = (pulseRef.current?.widgets ?? []).map((row: Widget) => row.id);
              const gen = genRef.current;
              Promise.all(ids.map((id: string) => loadWidget(id, gen, true))).finally(() => setRefreshing(false));
            }}
          >
            {refreshing ? t('action.refreshing') : t('action.refresh')}
          </Button>
          <Button variant="secondary" viewOk onClick={resetLayout}>{t('action.reset_layout')}</Button>
          <div className="pulse-catalog-wrap" ref={catalogRef}>
            <Button
              variant="secondary"
              viewOk
              aria-expanded={catalogOpen}
              aria-haspopup="true"
              onClick={() => setCatalogOpen((open: boolean) => !open)}
            >
              {t('action.widgets')}
            </Button>
            {catalogOpen ? (
              <div className="pulse-catalog" role="menu" aria-label={t('aria-label.widgets')}>
                <p className="pulse-catalog-heading">
                  {workspace === 'tenant' ? t('catalog.heading_tenant') : t('catalog.heading_platform')}
                </p>
                {layout.map((row: LayoutItem) => {
                  const title = widgetTitle(t, widgetsById.get(row.id), row.id);
                  const blurb = widgetBlurb(t, row.id, workspace);
                  return (
                    <label key={row.id} className="pulse-catalog-item">
                      <input
                        type="checkbox"
                        checked={!row.hidden}
                        onChange={() => patchTile(row.id, { hidden: !row.hidden })}
                      />
                      <span className="pulse-catalog-item__text">
                        <strong>{title}</strong>
                        {blurb ? <small>{blurb}</small> : null}
                      </span>
                    </label>
                  );
                })}
              </div>
            ) : null}
          </div>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!pulse && !error ? <BootSplash embed /> : null}
      {pulse && visible.length === 0 ? <p className="ax-page-lede">{t('empty.enable_widgets')}</p> : null}
      <div className={`pulse-grid${dragging !== null ? ' is-rearranging' : ''}`} ref={gridRef}>
        {visible.map((tile: LayoutItem) => {
          const widget = widgetsById.get(tile.id);
          if (!widget) {
            return null;
          }
          const ready = loaded.has(tile.id);
          const isFailed = failed.has(tile.id) || (ready && hasError(widget.data));
          const title = widgetTitle(t, widget, tile.id);
          return (
            <article
              key={`${tile.id}:${tenantId}`}
              className={`pulse-tile${dragging === tile.id ? ' is-dragging' : ''}${!ready ? ' is-loading' : ''}`}
              style={{
                gridColumn: `${tile.x + 1} / span ${tile.w}`,
                gridRow: `${tile.y + 1} / span ${tile.h}`,
              }}
            >
              <header
                className="pulse-tile-head"
                onPointerDown={(e) => onMovePointerDown(e, tile.id)}
              >
                <strong>{title}</strong>
                <div className="pulse-tile-meta" onPointerDown={(e) => e.stopPropagation()}>
                  {ready && !isFailed ? <WidgetHead widget={widget} /> : null}
                </div>
              </header>
              <div className="pulse-tile-body">
                {!ready ? (
                  <WidgetSkeleton />
                ) : isFailed ? (
                  <p className="pulse-empty">{t('widget.load_failed')}</p>
                ) : (
                  <WidgetBody widget={widget} workspace={workspace} onGo={onGo} />
                )}
              </div>
              <span
                className="pulse-resize"
                role="presentation"
                aria-label={t('aria-label.resize_widget', { title })}
                onPointerDown={(e) => onResizePointerDown(e, tile.id)}
                onDragStart={(e) => e.preventDefault()}
              />
            </article>
          );
        })}
      </div>
    </Page>
  );
}

function WidgetSkeleton() {
  return (
    <div className="pulse-skel" aria-hidden="true">
      <span style={{ width: '42%' }} />
      <span style={{ width: '78%' }} />
      <span style={{ width: '61%' }} />
      <span style={{ width: '54%' }} />
    </div>
  );
}

function AsteriskConnectionPanel({ data }: { data: Record<string, unknown> }) {
  const t = useT('systemwatch');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const ami = Boolean(data.ami);
  const secretSet = Boolean(data.ami_secret_set);
  const eventsOn = Boolean(data.ami_events_enabled);

  async function testAmi(): Promise<void> {
    setBusy(true);
    setMessage(null);
    const res = await api('POST', '/api/v1/asterisk/test', {});
    setBusy(false);
    if (!res.ok) {
      setMessage(t('ami.test_failed'));
      return;
    }
    setMessage(res.data.ami ? t('ami.reachable') : t('ami.unreachable'));
  }

  return (
    <div className="pulse-ami">
      <dl className="pulse-ami-rows">
        <div className="pulse-ami-row">
          <dt>{t('ami.link')}</dt>
          <dd className={ami ? 'is-ok' : 'is-bad'}>{ami ? t('ami.connected') : t('ami.down')}</dd>
        </div>
        <div className="pulse-ami-row">
          <dt>{t('ami.secret')}</dt>
          <dd className={secretSet ? 'is-ok' : 'is-warn'}>{secretSet ? t('ami.set') : t('ami.missing')}</dd>
        </div>
        <div className="pulse-ami-row">
          <dt>{t('ami.events')}</dt>
          <dd className={eventsOn ? 'is-ok' : 'is-warn'}>{eventsOn ? t('ami.enabled') : t('ami.disabled')}</dd>
        </div>
        <div className="pulse-ami-row">
          <dt>{t('ami.lag')}</dt>
          <dd><code>{String(data.event_lag ?? 0)}</code></dd>
        </div>
        <div className="pulse-ami-row">
          <dt>{t('ami.apply')}</dt>
          <dd><code>{String(data.apply_state ?? '—')}</code></dd>
        </div>
        <div className="pulse-ami-row">
          <dt>{t('ami.endpoint')}</dt>
          <dd>
            <code>
              {String(data.ami_host ?? '—')}:{String(data.ami_port ?? '—')} · {String(data.ami_username ?? 'captain')}
            </code>
          </dd>
        </div>
      </dl>
      <div className="pulse-ami-actions">
        <Button type="button" variant="secondary" busy={busy} onClick={() => void testAmi()}>
          {busy ? t('ami.testing') : t('ami.test')}
        </Button>
        {message ? <small role="status">{message}</small> : null}
      </div>
    </div>
  );
}

function AlertsPanel({
  data,
  workspace,
  onGo,
}: {
  data: Record<string, unknown>;
  workspace: 'system' | 'tenant';
  onGo?: (path: string) => void;
}) {
  const t = useT('systemwatch');
  const toast = useToast();
  const [busy, setBusy] = useState('');
  const items = asList<AlertRow>(data.items);

  async function resolve(id: string): Promise<void> {
    setBusy(id);
    const res = await api('POST', `/api/v1/captaincore/notifications/${encodeURIComponent(id)}/dismiss`, {});
    setBusy('');
    if (!res.ok) {
      toast.error(t('alerts.resolve_failed'));
      return;
    }
    window.dispatchEvent(new Event(NOTIFICATIONS_CHANGED));
  }

  if (items.length === 0) {
    return (
      <div className="pulse-alerts-empty">
        <strong>{t('alerts.none')}</strong>
        <small>{workspace === 'tenant' ? t('alerts.none_hint_tenant') : t('alerts.none_hint_platform')}</small>
      </div>
    );
  }
  return (
    <ul className="pulse-alerts">
      {items.map((a) => {
        const href = typeof a.href === 'string' && a.href.startsWith('/') ? a.href : '';
        const action = typeof a.action === 'string' && a.action.trim() !== '' ? a.action : t('alerts.open');
        const sev = a.severity === 'critical' || a.severity === 'warning' ? a.severity : 'info';
        return (
          <li key={a.id ?? a.title} className={`pulse-alert is-${sev}${a.read_at ? '' : ' is-unread'}`}>
            <div className="pulse-alert-main">
              <span className="pulse-alert-sev">{t('severity.' + sev)}</span>
              <strong>{a.title}</strong>
              {a.body ? <small>{a.body}</small> : null}
            </div>
            <div className="ax-row-actions">
              {href && onGo ? (
                <Button variant="secondary" viewOk onClick={() => onGo(href)}>
                  {action}
                </Button>
              ) : null}
              {a.id ? (
                <Button variant="secondary" disabled={busy !== ''} onClick={() => void resolve(String(a.id))}>
                  {t('alerts.resolve')}
                </Button>
              ) : null}
            </div>
          </li>
        );
      })}
    </ul>
  );
}

function WidgetBody({
  widget,
  workspace,
  onGo,
}: {
  widget: Widget;
  workspace: 'system' | 'tenant';
  onGo?: (path: string) => void;
}) {
  const data = widget.data;
  if (widget.id === 'system_health') {
    return <SystemHealthPanel data={data} />;
  }
  if (widget.id === 'process_status') {
    const processes = asList<StatusRow>(data.processes).slice().sort(
      (a, b) => processRank(a.status) - processRank(b.status),
    );
    return <ProcessPanel processes={processes} />;
  }
  if (widget.id === 'alerts') {
    return <AlertsPanel data={data} workspace={workspace} onGo={onGo} />;
  }
  if (widget.id === 'endpoints' || widget.id === 'endpoint_alerts') {
    return <EndpointsBody data={data} onGo={onGo} />;
  }
  if (widget.id === 'disk_usage') {
    return <FilesystemPanel data={data} />;
  }
  if (widget.id === 'asterisk_connection') {
    return <AsteriskConnectionPanel data={data} />;
  }
  if (widget.id === 'notes') {
    return <NotesPanel hint={typeof data.hint === 'string' ? data.hint : undefined} />;
  }
  return <WidgetEmpty />;
}

function ProcessPanel({ processes }: { processes: StatusRow[] }) {
  const t = useT('systemwatch');
  if (processes.length === 0) {
    return <WidgetEmpty />;
  }
  return (
    <div className="pulse-stack pulse-stack-cols">
      {processes.map((p) => (
        <article key={p.id} className={`pulse-row ${statusClass(p.status)}`}>
          <div className="pulse-row-main">
            <strong>{p.label}</strong>
            <small>{p.detail}</small>
          </div>
          <em className="pulse-row-status">{statusLabel(t, p.status)}</em>
        </article>
      ))}
    </div>
  );
}

type EndpointItem = { id?: string; alert_key?: string; severity?: string; title?: string; message?: string; body?: string };

function EndpointsBody({ data, onGo }: { data: Record<string, unknown>; onGo?: (path: string) => void }) {
  const raw = JSON.stringify(data.items ?? []);
  const items = useMemo(
    () =>
      asList<EndpointItem>(JSON.parse(raw)).map((a) => ({
        id: a.id,
        alert_key: a.alert_key,
        severity: a.severity,
        title: a.title,
        message: a.message ?? a.body,
      })),
    [raw],
  );
  return (
    <EndpointAlertsPanel
      total={typeof data.total === 'number' ? data.total : undefined}
      online={typeof data.online === 'number' ? data.online : undefined}
      offline={typeof data.offline === 'number' ? data.offline : undefined}
      initialItems={items}
      onOpenEndpointWatch={onGo ? () => onGo('/endpointwatch') : undefined}
    />
  );
}

function WidgetEmpty() {
  const t = useT('systemwatch');
  return <p className="pulse-empty">{t('empty.no_data')}</p>;
}

function SystemWatchHelp({ textKey }: { textKey: string }) {
  const t = useT('systemwatch');
  const [open, setOpen] = useState(false);
  return (
    <span className="pulse-help-wrap">
      <button
        type="button"
        className="ax-help"
        aria-label={t('aria-label.what_these_statuses_mean')}
        aria-expanded={open}
        title={t(textKey)}
        onClick={() => setOpen((v) => !v)}
      >
        ?
      </button>
      {open ? (
        <p className="pulse-help-pop" role="note">
          {t(textKey)}
        </p>
      ) : null}
    </span>
  );
}

function WidgetHead({ widget }: { widget: Widget }) {
  const t = useT('systemwatch');
  const data = widget.data;
  if (widget.id === 'system_health') {
    const overall = String(data.overall ?? 'unknown');
    return (
      <>
        <span className="pulse-head-uptime">{t('health.uptime', { time: formatDuration(data.uptime_sec) })}</span>
        <span className={`pulse-head-status ${statusClass(overall)}`}>{statusLabel(t, overall)}</span>
        <SystemWatchHelp textKey="help.health_status" />
      </>
    );
  }
  if (widget.id === 'process_status') {
    const rows = asList<StatusRow>(data.processes);
    const up = rows.filter((p) => p.status === 'up' || p.status === 'ok').length;
    const tone = rows.length === 0 ? 'is-muted' : up === rows.length ? 'is-ok' : up === 0 ? 'is-bad' : 'is-warn';
    return (
      <>
        <span className={`pulse-head-status ${tone}`}>{t('process.summary', { up, total: rows.length })}</span>
        <SystemWatchHelp textKey="help.process_status" />
      </>
    );
  }
  if (widget.id === 'alerts') {
    const unread = typeof data.unread === 'number' ? data.unread : 0;
    return (
      <span className={`pulse-head-status ${unread > 0 ? 'is-warn' : 'is-muted'}`}>
        {t('alerts.unread', { count: unread })}
      </span>
    );
  }
  if (widget.id === 'disk_usage') {
    const pct = typeof data.used_pct === 'number' ? Math.round(data.used_pct) : null;
    if (pct == null) {
      return null;
    }
    const tone = pct >= 90 ? 'is-bad' : pct >= 70 ? 'is-warn' : 'is-ok';
    return <span className={`pulse-head-status ${tone}`}>{t('disk.root_used', { pct })}</span>;
  }
  if (widget.id === 'asterisk_connection') {
    const ami = Boolean(widget.data.ami);
    return <span className={`pulse-head-status ${ami ? 'is-ok' : 'is-bad'}`}>{statusLabel(t, ami ? 'up' : 'down')}</span>;
  }
  if (widget.id === 'endpoints' || widget.id === 'endpoint_alerts') {
    const online = typeof data.online === 'number' ? data.online : 0;
    const total = typeof data.total === 'number' ? data.total : 0;
    const tone = total === 0 ? 'is-muted' : online === 0 ? 'is-bad' : online < total ? 'is-warn' : 'is-ok';
    return <span className={`pulse-head-status ${tone}`}>{t('endpoints.online_of', { online, total })}</span>;
  }
  return null;
}

function metricExtra(
  t: Translate,
  metric: Metric,
  memTotal: number | null,
  memAvail: number | null,
): string | null {
  if (metric.id === 'memory' && memTotal != null && memAvail != null) {
    return t('size.of', { used: formatBytes(memTotal - memAvail), total: formatBytes(memTotal) });
  }
  if (metric.id === 'network' && typeof metric.detail === 'number') {
    return formatRate(metric.detail);
  }
  return null;
}

function metricName(t: Translate, metric: Metric): string {
  const known = ['cpu', 'memory', 'load', 'disk', 'network', 'disk_io'];
  return metric.id && known.includes(metric.id) ? t('metric.' + metric.id) : (metric.name ?? '');
}

function SystemHealthPanel({ data }: { data: Record<string, unknown> }) {
  const t = useT('systemwatch');
  const [range, setRange] = useState<HealthRange>('today');
  const [openMetric, setOpenMetric] = useState<Metric | null>(null);
  const metrics = asList<Metric>(data.metrics);
  const historyBag = data.history && typeof data.history === 'object' ? (data.history as Record<string, unknown>) : {};
  const series = asList<HistoryPoint>(historyBag[range]);
  const memTotal =
    typeof data.mem_total_kb === 'number' ? (data.mem_total_kb as number) * 1024 : null;
  const memAvail =
    typeof data.mem_available_kb === 'number' ? (data.mem_available_kb as number) * 1024 : null;

  return (
    <div className="pulse-health">
      <div className="pulse-health-toolbar">
        <span className="pulse-health-label">{t('health.history')}</span>
        <RangeTabs range={range} onChange={setRange} />
      </div>
      <div className="pulse-metrics pulse-metrics-charts">
        {metrics.map((m) => {
          const key = HISTORY_KEYS[m.id ?? ''] ?? m.id ?? '';
          const extra = metricExtra(t, m, memTotal, memAvail);
          const name = metricName(t, m);
          return (
            <article
              key={m.id ?? m.name}
              className={statusClass(m.status)}
              role="button"
              tabIndex={0}
              aria-label={t('aria-label.open_chart', { name })}
              onClick={() => setOpenMetric(m)}
              onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault();
                  setOpenMetric(m);
                }
              }}
            >
              <span>{name}</span>
              <strong>
                {m.value == null ? '—' : m.value}
                {m.unit ? m.unit : ''}
              </strong>
              {extra ? <small>{extra}</small> : null}
              <Sparkline points={series} metric={key} current={typeof m.value === 'number' ? m.value : null} />
            </article>
          );
        })}
      </div>
      {openMetric ? (
        <MetricChartPopup
          metric={openMetric}
          name={metricName(t, openMetric)}
          extra={metricExtra(t, openMetric, memTotal, memAvail)}
          history={historyBag}
          initialRange={range}
          onClose={() => setOpenMetric(null)}
        />
      ) : null}
    </div>
  );
}

function RangeTabs({ range, onChange }: { range: HealthRange; onChange: (next: HealthRange) => void }) {
  const t = useT('systemwatch');
  return (
    <Tabs
      size="sm"
      className="pulse-range"
      aria-label={t('aria-label.health_history')}
      tabs={HEALTH_RANGES.map((id) => ({ id, label: t('range.' + id) }))}
      current={range}
      onChange={(id) => onChange(id as HealthRange)}
    />
  );
}

function MetricChartPopup({
  metric,
  name,
  extra,
  history,
  initialRange,
  onClose,
}: {
  metric: Metric;
  name: string;
  extra: string | null;
  history: Record<string, unknown>;
  initialRange: HealthRange;
  onClose: () => void;
}) {
  const t = useT('systemwatch');
  const [range, setRange] = useState<HealthRange>(initialRange);
  const [size, setSize] = useState({ w: 680, h: 440 });
  const series = asList<HistoryPoint>(history[range]);
  const key = HISTORY_KEYS[metric.id ?? ''] ?? metric.id ?? '';

  useEffect(() => {
    function onKey(e: KeyboardEvent): void {
      if (e.key === 'Escape') {
        onClose();
      }
    }
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  function onResizePointerDown(e: ReactPointerEvent<HTMLSpanElement>): void {
    e.preventDefault();
    e.stopPropagation();
    const startX = e.clientX;
    const startY = e.clientY;
    const startW = size.w;
    const startH = size.h;
    function move(ev: PointerEvent): void {
      setSize({
        w: clamp(startW + ev.clientX - startX, 360, Math.min(1100, window.innerWidth - 48)),
        h: clamp(startH + ev.clientY - startY, 280, Math.min(800, window.innerHeight - 48)),
      });
    }
    function up(): void {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
    }
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
  }

  return (
    <div className="pulse-chart-backdrop" onClick={onClose} role="presentation">
      <div
        className="pulse-chart-dialog"
        role="dialog"
        aria-modal="true"
        aria-label={t('aria-label.chart', { name })}
        style={{ width: size.w, height: size.h }}
        onClick={(e) => e.stopPropagation()}
      >
        <header className="pulse-chart-head">
          <div>
            <strong>{name}</strong>
            <span>
              {metric.value == null ? '—' : metric.value}
              {metric.unit ? metric.unit : ''}
              {extra ? ` · ${extra}` : ''}
            </span>
          </div>
          <button type="button" className="pulse-chart-close" onClick={onClose} aria-label={t('aria-label.close_chart')}>
            {t('action.close')}
          </button>
        </header>
        <div className="pulse-chart-toolbar">
          <RangeTabs range={range} onChange={setRange} />
        </div>
        <div className="pulse-chart-body">
          <Sparkline
            points={series}
            metric={key}
            current={typeof metric.value === 'number' ? metric.value : null}
            detailed
          />
        </div>
        <span
          className="pulse-chart-resize"
          role="presentation"
          aria-label={t('aria-label.resize_chart')}
          onPointerDown={onResizePointerDown}
        />
      </div>
    </div>
  );
}

function FilesystemPanel({ data }: { data: Record<string, unknown> }) {
  const t = useT('systemwatch');
  const listed = asList<FsRow>(data.filesystems);
  const fallbackUsed =
    typeof data.used_bytes === 'number'
      ? data.used_bytes
      : typeof data.total_bytes === 'number' && typeof data.free_bytes === 'number'
        ? data.total_bytes - data.free_bytes
        : null;
  const rows =
    listed.length > 0
      ? listed
      : [
          {
            mount: String(data.mount ?? '/'),
            used_pct: typeof data.used_pct === 'number' ? data.used_pct : null,
            used_bytes: typeof fallbackUsed === 'number' ? fallbackUsed : null,
            free_bytes: typeof data.free_bytes === 'number' ? data.free_bytes : null,
            total_bytes: typeof data.total_bytes === 'number' ? data.total_bytes : null,
            status:
              typeof data.used_pct === 'number'
                ? data.used_pct >= 90
                  ? 'critical'
                  : data.used_pct >= 70
                    ? 'degraded'
                    : 'ok'
                : 'unknown',
          },
        ];
  const ioPct = typeof data.io_used_pct === 'number' ? clamp(data.io_used_pct, 0, 100) : null;

  return (
    <div className="pulse-stack">
      {rows.map((row) => {
        const pct = typeof row.used_pct === 'number' ? clamp(row.used_pct, 0, 100) : null;
        const usedLabel =
          row.used_bytes != null && row.total_bytes != null
            ? t('size.of', { used: formatBytes(row.used_bytes), total: formatBytes(row.total_bytes) })
            : row.free_bytes != null
              ? t('size.free', { free: formatBytes(row.free_bytes) })
              : null;
        return (
          <article key={row.id ?? row.mount} className={`pulse-row ${statusClass(row.status)}`}>
            <div className="pulse-row-main">
              <strong>{row.mount ?? '/'}</strong>
              <small>
                {[row.fstype, usedLabel].filter(Boolean).join(' · ') || t('disk.unavailable')}
              </small>
              <div
                className="pulse-fs-track"
                role="meter"
                aria-label={t('aria-label.mount_used', { mount: row.mount ?? '/' })}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={pct ?? 0}
              >
                <span style={{ width: `${pct ?? 0}%` }} />
              </div>
            </div>
            <em className="pulse-row-status">{pct == null ? '—' : `${pct}%`}</em>
          </article>
        );
      })}
      {ioPct != null || typeof data.io_bps === 'number' ? (
        <article className="pulse-row is-muted">
          <div className="pulse-row-main">
            <strong>{t('metric.disk_io')}</strong>
            <small>{typeof data.io_bps === 'number' ? formatRate(data.io_bps) : t('disk.io_hint')}</small>
          </div>
          <em className="pulse-row-status">{ioPct == null ? '—' : `${ioPct}%`}</em>
        </article>
      ) : null}
    </div>
  );
}

function formatChartTime(ts: number): string {
  const d = new Date(ts * 1000);
  if (Number.isNaN(d.getTime())) {
    return '';
  }
  return d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function Sparkline({
  points,
  metric,
  current,
  detailed = false,
}: {
  points: HistoryPoint[];
  metric: string;
  current?: number | null;
  detailed?: boolean;
}) {
  const samples = points
    .map((p) => ({
      value: typeof p[metric] === 'number' ? (p[metric] as number) : null,
      ts: typeof p.ts === 'number' ? (p.ts as number) : null,
    }))
    .filter((p): p is { value: number; ts: number | null } => p.value !== null && Number.isFinite(p.value));
  if (typeof current === 'number' && Number.isFinite(current)) {
    samples.push({ value: current, ts: Math.floor(Date.now() / 1000) });
  }
  const w = detailed ? 720 : 120;
  const h = detailed ? 300 : 36;
  const padL = detailed ? 42 : 2;
  const padR = detailed ? 10 : 2;
  const padT = detailed ? 12 : 2;
  const padB = detailed ? 28 : 2;
  const innerW = w - padL - padR;
  const innerH = h - padT - padB;
  if (samples.length === 0) {
    return (
      <svg className={`pulse-spark${detailed ? ' is-detailed' : ''}`} viewBox={`0 0 ${w} ${h}`} aria-hidden="true">
        <line x1={padL} y1={h - padB} x2={w - padR} y2={h - padB} className="pulse-spark-empty" />
      </svg>
    );
  }
  const values = samples.map((s) => s.value);
  const max = Math.max(...values, 0.001);
  const min = detailed ? Math.min(...values, 0) : 0;
  const span = Math.max(max - min, 0.001);
  const pointAt = (i: number, v: number): string => {
    const x = padL + (samples.length === 1 ? innerW / 2 : (i / (samples.length - 1)) * innerW);
    const y = padT + (1 - (v - min) / span) * innerH;
    return `${x.toFixed(1)},${y.toFixed(1)}`;
  };
  const coords = values.map((v, i) => pointAt(i, v));
  const last = coords[coords.length - 1] ?? `${padL},${padT + innerH}`;
  const area = `${padL},${padT + innerH} ${coords.join(' ')} ${last.split(',')[0]},${padT + innerH}`;
  const ticks = detailed ? [max, (max + min) / 2, min] : [];
  const firstTs = samples[0]?.ts;
  const lastTs = samples[samples.length - 1]?.ts;
  return (
    <svg
      className={`pulse-spark${detailed ? ' is-detailed' : ''}`}
      viewBox={`0 0 ${w} ${h}`}
      preserveAspectRatio="none"
      role={detailed ? 'img' : undefined}
      aria-hidden={detailed ? undefined : true}
    >
      {detailed
        ? ticks.map((tick) => {
            const y = padT + (1 - (tick - min) / span) * innerH;
            return (
              <g key={tick}>
                <line x1={padL} y1={y} x2={w - padR} y2={y} className="pulse-spark-grid" />
                <text x={padL - 6} y={y + 3} className="pulse-spark-axis" textAnchor="end">
                  {tick.toFixed(tick >= 10 ? 0 : 1)}
                </text>
              </g>
            );
          })
        : null}
      <polygon className="pulse-spark-fill" points={area} />
      {samples.length === 1 ? (
        <line
          x1={padL}
          y1={Number(coords[0]?.split(',')[1] ?? padT + innerH)}
          x2={w - padR}
          y2={Number(coords[0]?.split(',')[1] ?? padT + innerH)}
          className="pulse-spark-line"
        />
      ) : (
        <polyline className="pulse-spark-line" fill="none" points={coords.join(' ')} />
      )}
      {detailed && firstTs != null && lastTs != null ? (
        <>
          <text x={padL} y={h - 8} className="pulse-spark-axis">
            {formatChartTime(firstTs)}
          </text>
          <text x={w - padR} y={h - 8} className="pulse-spark-axis" textAnchor="end">
            {formatChartTime(lastTs)}
          </text>
        </>
      ) : null}
    </svg>
  );
}
