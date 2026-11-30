import { type PointerEvent as ReactPointerEvent, type ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { AudioPlayer, Badge, Button, EmptyState, Page } from '@captaincore/ui';
import { IconSettings } from '@captaincore/icons';
import { useT } from '@captaincore/i18n';
import { formatDuration, formatWhen, isMissed, peerOf } from './format';
import {
  GRID_COLS,
  MAX_H,
  MAX_W,
  MAX_Y,
  MIN_H,
  MIN_W,
  clamp,
  defaultHomeLayout,
  mergeHomeLayout,
  resolveOverlaps,
  type TileId,
  type TileLayout,
} from './portalHomeLayout';
import { TileResizeHandles, type TileResizeAxis } from './TileResizeHandles';
import { ParkedCallsPanel } from '@modules/parking/frontend/ParkedCallsPanel';
import type { ParkedOccupant } from '@modules/parking/frontend/useParkedCalls';
import type { PortalCall, PortalExtension, PortalHome, PortalVm } from './types';
import { notifyVoicemailChanged } from './voicemailEvents';

type Props = {
  home: PortalHome;
  onGoCalls: () => void;
  onGoVoicemail: () => void;
  onGoSettings: () => void;
  parkedSlots?: ParkedOccupant[];
  parkedCalls?: ParkedOccupant[];
  pickupBusy?: boolean;
  onPickupParked?: (slot: string) => void;
};

export function PortalHomePage({
  home,
  onGoCalls,
  onGoVoicemail,
  onGoSettings,
  parkedSlots = [],
  parkedCalls = [],
  pickupBusy = false,
  onPickupParked,
}: Props) {
  const t = useT('portal');
  const ext = home.extension;
  const name = ext?.display_name || home.user.username || '';
  const [layout, setLayout] = useState<TileLayout[]>(defaultHomeLayout);
  const [dragging, setDragging] = useState<TileId | null>(null);
  const [layoutReady, setLayoutReady] = useState(false);
  const layoutRef = useRef(layout);
  const gridRef = useRef<HTMLDivElement | null>(null);
  layoutRef.current = layout;

  const voicemail = useMemo(
    () => (Array.isArray(home.voicemail) ? (home.voicemail as PortalVm[]) : []),
    [home.voicemail],
  );
  const calls = useMemo(() => (Array.isArray(home.calls) ? (home.calls as PortalCall[]) : []), [home.calls]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const res = await api('GET', '/api/v1/auth/preferences');
      if (cancelled) {
        return;
      }
      if (!res.ok || !res.data.preferences || typeof res.data.preferences !== 'object') {
        setLayoutReady(true);
        return;
      }
      const bag = res.data.preferences as { portal_home_layout?: unknown };
      const next = mergeHomeLayout(bag.portal_home_layout);
      setLayout(next);
      layoutRef.current = next;
      setLayoutReady(true);
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  function persist(next: TileLayout[]): void {
    setLayout(next);
    layoutRef.current = next;
    if (!layoutReady) {
      return;
    }
    // Save immediately - debounce after pointer-up lost rearranges on logout/navigation.
    void api('PUT', '/api/v1/auth/preferences', { portal_home_layout: next });
  }

  function resetLayout(): void {
    persist(defaultHomeLayout());
  }

  function gridMetrics(): { colW: number; rowPitch: number } {
    const grid = gridRef.current;
    if (!grid) {
      return { colW: 80, rowPitch: 84 };
    }
    const styles = getComputedStyle(grid);
    const rowH = parseFloat(styles.gridAutoRows) || 72;
    const gap = parseFloat(styles.rowGap) || 0;
    return { colW: grid.clientWidth / GRID_COLS, rowPitch: rowH + gap };
  }

  function onMovePointerDown(e: ReactPointerEvent<HTMLElement>, id: TileId): void {
    if (e.button !== 0) {
      return;
    }
    const tile = layoutRef.current.find((row) => row.id === id);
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
        setDragging(id);
      }
      ev.preventDefault();
      const { colW, rowPitch } = gridMetrics();
      const x = clamp(originX + Math.round(dx / colW), 0, GRID_COLS - tile.w);
      const y = clamp(originY + Math.round(dy / rowPitch), 0, MAX_Y);
      const next = layoutRef.current.map((row) => (row.id === id ? { ...row, x, y } : row));
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      setDragging(null);
      if (started) {
        persist(resolveOverlaps(layoutRef.current, id));
      }
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  function onResizePointerDown(e: ReactPointerEvent<HTMLSpanElement>, id: TileId, axis: TileResizeAxis): void {
    e.preventDefault();
    e.stopPropagation();
    const tile = layoutRef.current.find((row) => row.id === id);
    if (!tile) {
      return;
    }
    const startX = e.clientX;
    const startY = e.clientY;
    const startW = tile.w;
    const startH = tile.h;
    const startCol = tile.x;

    function move(ev: PointerEvent): void {
      const { colW, rowPitch } = gridMetrics();
      const w = axis === 'y' ? startW : clamp(startW + Math.round((ev.clientX - startX) / colW), MIN_W, MAX_W);
      const h = axis === 'x' ? startH : clamp(startH + Math.round((ev.clientY - startY) / rowPitch), MIN_H, MAX_H);
      const x = clamp(startCol, 0, GRID_COLS - w);
      const next = layoutRef.current.map((row) => (row.id === id ? { ...row, w, h, x } : row));
      setLayout(next);
      layoutRef.current = next;
    }

    function up(): void {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      persist(resolveOverlaps(layoutRef.current, id));
    }

    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  return (
    <Page
      title={t('home.hello', { name })}
      lede={t('home.lede')}
      actions={
        ext ? (
          <Button variant="ghost" onClick={resetLayout}>
            {t('tile.reset')}
          </Button>
        ) : null
      }
    >
      {!ext ? (
        <EmptyState title={t('home.no_extension')} />
      ) : (
        <div
          ref={gridRef}
          className={`portal-tiles${dragging ? ' is-rearranging' : ''}`}
          aria-label={t('tile.board')}
        >
          {[...layout].sort((a, b) => a.y - b.y || a.x - b.x).map((tile) => (
            <article
              key={tile.id}
              className={`portal-tile${dragging === tile.id ? ' is-dragging' : ''}`}
              style={{
                gridColumn: `${tile.x + 1} / span ${tile.w}`,
                gridRow: `${tile.y + 1} / span ${tile.h}`,
              }}
            >
              {tile.id === 'status' ? (
                <StatusTile ext={ext} onGoSettings={onGoSettings} onMove={(e) => onMovePointerDown(e, tile.id)} />
              ) : null}
              {tile.id === 'voicemail' ? (
                <VoicemailTile
                  unread={home.unread_voicemail}
                  rows={voicemail}
                  onGoVoicemail={onGoVoicemail}
                  onMove={(e) => onMovePointerDown(e, tile.id)}
                />
              ) : null}
              {tile.id === 'calls' ? (
                <CallsTile
                  myNumber={ext.number}
                  rows={calls}
                  onGoCalls={onGoCalls}
                  onMove={(e) => onMovePointerDown(e, tile.id)}
                />
              ) : null}
              {tile.id === 'parked' ? (
                <HomeParkedTile
                  slots={parkedSlots}
                  calls={parkedCalls}
                  pickupBusy={pickupBusy}
                  onPickup={onPickupParked}
                  onMove={(e) => onMovePointerDown(e, tile.id)}
                />
              ) : null}
              <TileResizeHandles onResize={(event, axis) => onResizePointerDown(event, tile.id, axis)} />
            </article>
          ))}
        </div>
      )}
    </Page>
  );
}

function TileHead({
  title,
  badge,
  action,
  onMove,
}: {
  title: string;
  badge?: ReactNode;
  action?: ReactNode;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  return (
    <header className="portal-tile-head" onPointerDown={onMove}>
      <button type="button" className="portal-tile-grip" aria-label={title}>
        <span aria-hidden="true" />
        <span aria-hidden="true" />
        <span aria-hidden="true" />
      </button>
      <h2>{title}</h2>
      {badge}
      <div className="portal-tile-actions" onPointerDown={(e) => e.stopPropagation()}>
        {action}
      </div>
    </header>
  );
}

function HomeParkedTile({
  slots,
  calls,
  pickupBusy,
  onPickup,
  onMove,
}: {
  slots: ParkedOccupant[];
  calls: ParkedOccupant[];
  pickupBusy: boolean;
  onPickup?: (slot: string) => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  const occupied = calls.length;
  return (
    <>
      <TileHead
        title={t('tile.parked')}
        onMove={onMove}
        badge={occupied > 0 ? <Badge tone="ok">{occupied}</Badge> : undefined}
      />
      <div className="portal-tile-body">
        <ParkedCallsPanel variant="tile" slots={slots} calls={calls} pickupBusy={pickupBusy} onPickup={onPickup} />
      </div>
    </>
  );
}

function StatusRow({
  label,
  on,
  tone = 'ok',
  detail,
  value,
}: {
  label: string;
  on?: boolean;
  tone?: 'ok' | 'warn';
  detail?: string;
  value?: string;
}) {
  const t = useT('portal');
  const setting = (value ?? '').trim();
  return (
    <li className={setting !== '' || on ? 'is-on' : 'is-off'}>
      <span className="portal-status-label">{label}</span>
      <span className="portal-status-value">
        {setting !== '' ? (
          <span className="portal-status-detail">{setting}</span>
        ) : (
          <>
            <Badge tone={on ? tone : 'muted'}>{on ? t('toggle.on') : t('toggle.off')}</Badge>
            {detail ? <span className="portal-status-detail">{detail}</span> : null}
          </>
        )}
      </span>
    </li>
  );
}

function StatusTile({
  ext,
  onGoSettings,
  onMove,
}: {
  ext: PortalExtension;
  onGoSettings: () => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  return (
    <>
      <TileHead
        title={t('tile.status')}
        onMove={onMove}
        action={
          <button type="button" className="portal-tile-icon-btn" onClick={onGoSettings} aria-label={t('tile.open_settings')}>
            <IconSettings />
          </button>
        }
      />
      <div className="portal-tile-body">
        <div className="portal-status-list">
          <ul className="portal-status-rows" aria-label={t('settings.features')}>
            <StatusRow label={t('feat.dnd')} on={ext.dnd} tone="warn" />
            <StatusRow label={t('feat.cw')} on={ext.call_waiting} />
            <StatusRow
              label={t('feat.ring_devices')}
              value={ext.device_ring_mode === 'ordered' ? t('feat.ring_ordered') : t('feat.ring_together')}
            />
          </ul>
          <div className="portal-status-group">
            <h3>{t('settings.forwarding')}</h3>
            <ul className="portal-status-rows">
              <StatusRow label={t('feat.fwd_always')} on={ext.fwd_always !== ''} detail={ext.fwd_always} />
              <StatusRow label={t('feat.fwd_busy')} on={ext.fwd_busy !== ''} detail={ext.fwd_busy} />
              <StatusRow label={t('feat.fwd_noanswer')} on={ext.fwd_noanswer !== ''} detail={ext.fwd_noanswer} />
              <StatusRow label={t('feat.fwd_unavailable')} on={ext.fwd_unavailable !== ''} detail={ext.fwd_unavailable} />
            </ul>
          </div>
          <ul className="portal-status-rows">
            <StatusRow
              label={t('feat.fmfm')}
              on={ext.fmfm_enabled}
              detail={
                ext.fmfm_enabled
                  ? `${ext.fmfm_strategy === 'ringall' ? t('feat.fmfm_ringall') : t('feat.fmfm_hunt')}${ext.fmfm_list ? ` · ${ext.fmfm_list}` : ''}`
                  : undefined
              }
            />
          </ul>
        </div>
      </div>
    </>
  );
}

function VoicemailTile({
  unread,
  rows,
  onGoVoicemail,
  onMove,
}: {
  unread: number;
  rows: PortalVm[];
  onGoVoicemail: () => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  const heard = useRef<Set<string>>(new Set());
  const [, bump] = useState(0);

  async function markHeardOnListenEnd(row: PortalVm): Promise<void> {
    if (heard.current.has(row.id)) {
      return;
    }
    heard.current.add(row.id);
    bump((n) => n + 1);
    const res = await api('POST', `/api/v1/voicemail/messages/${row.id}/read`, {});
    if (!res.ok) {
      heard.current.delete(row.id);
      bump((n) => n + 1);
      return;
    }
    notifyVoicemailChanged({
      unread: Math.max(0, unread - rows.filter((r) => heard.current.has(r.id)).length),
    });
  }

  const visible = rows.filter((row) => !heard.current.has(row.id));
  const pendingHeard = rows.filter((row) => heard.current.has(row.id)).length;
  const shownUnread = Math.max(0, unread - pendingHeard);

  return (
    <>
      <TileHead
        title={t('tile.voicemail')}
        onMove={onMove}
        badge={shownUnread > 0 ? <Badge tone="ok">{shownUnread}</Badge> : undefined}
        action={
          <button type="button" className="portal-tile-link" onClick={onGoVoicemail}>
            {t('home.open_voicemail')}
          </button>
        }
      />
      <div className="portal-tile-body">
      {visible.length === 0 ? (
        <EmptyState title={t('vm.empty')} />
      ) : (
        <ul className="portal-media-list">
          {visible.map((row) => (
            <li key={row.id} className={row.is_new ? 'is-new' : undefined}>
              <div className="portal-media-meta">
                <strong>{row.caller_name || row.caller_id || t('vm.unknown')}</strong>
                <small>
                  {row.caller_id && row.caller_name ? row.caller_id + ' · ' : ''}
                  {formatWhen(row.received_at)}
                </small>
              </div>
              {row.audio_url ? (
                <AudioPlayer
                  fetchUrl={row.audio_url}
                  durationMs={row.duration_ms}
                  className="portal-tile-player"
                  onEnded={() => void markHeardOnListenEnd(row)}
                />
              ) : (
                <small>{t('vm.no_audio')}</small>
              )}
            </li>
          ))}
        </ul>
      )}
      </div>
    </>
  );
}

function CallsTile({
  myNumber,
  rows,
  onGoCalls,
  onMove,
}: {
  myNumber: string;
  rows: PortalCall[];
  onGoCalls: () => void;
  onMove: (e: ReactPointerEvent<HTMLElement>) => void;
}) {
  const t = useT('portal');
  return (
    <>
      <TileHead
        title={t('tile.calls')}
        onMove={onMove}
        action={
          <button type="button" className="portal-tile-link" onClick={onGoCalls}>
            {t('home.all_calls')}
          </button>
        }
      />
      <div className="portal-tile-body">
      {rows.length === 0 ? (
        <EmptyState title={t('home.no_calls')} />
      ) : (
        <ul className="portal-media-list">
          {rows.map((row) => {
            const peer = peerOf(row.source, row.destination, myNumber);
            const missed = isMissed(row.disposition, row.direction);
            const dirKey = `calls.dir.${row.direction}`;
            const dir = t(dirKey) === dirKey ? row.direction : t(dirKey);
            return (
              <li key={row.id}>
                <div className="portal-media-meta">
                  <strong>{peer}</strong>
                  <small>
                    {dir}
                    {' · '}
                    {formatWhen(row.start_at)}
                    {' · '}
                    {formatDuration(row.duration)}
                  </small>
                </div>
                <div className="portal-media-end">
                  <Badge tone={missed ? 'bad' : row.disposition?.toUpperCase() === 'ANSWERED' ? 'ok' : 'muted'}>
                    {row.disposition || '—'}
                  </Badge>
                  {row.recording?.stream_url ? (
                    <AudioPlayer fetchUrl={row.recording.stream_url} className="portal-tile-player" />
                  ) : null}
                </div>
              </li>
            );
          })}
        </ul>
      )}
      </div>
    </>
  );
}
