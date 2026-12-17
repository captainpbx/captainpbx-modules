import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Page, usePageLoading, useToast } from '@captaincore/ui';
import './conferences.css';

type Member = { channel: string; caller_number: string; caller_name: string; admin: boolean; muted: boolean; talking: boolean };
type LiveRoom = { id: string; number: string; name: string; members: Member[]; can_manage: boolean; can_invite: boolean };

export function PortalConferencePage() {
  const t = useT('conferences');
  const toast = useToast();
  const [rooms, setRooms] = useState<LiveRoom[]>([]);
  const [error, setError] = useState('');
  const [loading, finishLoading] = usePageLoading();

  useEffect(() => {
    let stop = false;
    const tick = async () => {
      try {
        const res = await api('GET', '/api/v1/portal/conferences/live');
        if (!res.ok) throw new Error(String(res.data.message ?? 'load_failed'));
        if (!stop) {
          setRooms((res.data.rooms as LiveRoom[]) ?? []);
          setError('');
        }
      } catch (err) {
        if (!stop) setError(err instanceof Error ? err.message : 'load_failed');
      } finally {
        if (!stop) finishLoading();
      }
    };
    void tick();
    const id = window.setInterval(() => void tick(), 4000);
    return () => {
      stop = true;
      window.clearInterval(id);
    };
  }, [finishLoading]);

  async function act(roomId: string, action: string, channel?: string): Promise<void> {
    const res = await api('POST', `/api/v1/portal/conferences/${roomId}/actions`, { action, channel });
    if (!res.ok || res.data.ok === false) {
      toast.error(t('toast.action_fail'));
      return;
    }
    toast.success(t('toast.action_ok'));
  }

  return (
    <Page title={t('page.title')} lede={t('live.portal_lede')} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rooms.length === 0 ? (
        <EmptyState title={t('live.empty')}>{t('live.empty_hint')}</EmptyState>
      ) : (
        rooms.map((r) => (
          <section key={r.id} className="ax-card conf-room-card">
            <header className="ax-card__head">
              <h2>{r.name}</h2>
              <span className="ax-help-text">{r.number}</span>
            </header>
            <div className="ax-card__body">
            {r.members.length === 0 ? <p className="conf-live-idle">{t('live.idle')}</p> : null}
            {r.members.map((m) => (
              <div key={m.channel} className="conf-member">
                <div className="conf-member__meta">
                  <strong>{m.caller_name || m.caller_number || m.channel}</strong>
                  <small>{m.caller_number}{m.muted ? t('text.muted') : ''}{m.talking ? t('text.talking') : ''}</small>
                </div>
                {r.can_manage ? (
                  <div className="ax-row-actions">
                    <Button type="button" variant="ghost" onClick={() => void act(r.id, m.muted ? 'unmute' : 'mute', m.channel)}>
                      {m.muted ? t('action.unmute') : t('action.mute')}
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => void act(r.id, 'kick', m.channel)}>
                      {t('action.kick')}
                    </Button>
                  </div>
                ) : null}
              </div>
            ))}
            </div>
          </section>
        ))
      )}
    </Page>
  );
}
