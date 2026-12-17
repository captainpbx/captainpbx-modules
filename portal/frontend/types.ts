export type PortalDevice = {
  id: string;
  type: string;
  label: string;
  registered: boolean;
  sip_username: string;
};

export type PortalExtension = {
  id: string;
  number: string;
  display_name: string;
  dnd: boolean;
  call_waiting: boolean;
  fwd_always: string;
  fwd_busy: string;
  fwd_noanswer: string;
  fwd_unavailable: string;
  fmfm_enabled: boolean;
  fmfm_strategy: string;
  fmfm_list: string;
  device_ring_mode?: string;
  device_ring_order?: string[];
  device_ring_delay?: number;
  devices?: PortalDevice[];
  registered: boolean;
};

export type PortalHome = {
  user: { id: string; username: string; email: string | null };
  tenant: { id: string; name: string | null; slug: string | null; sip_domain: string | null };
  extension: PortalExtension | null;
  unread_voicemail: number;
  voicemail: Array<Record<string, unknown>>;
  calls: Array<Record<string, unknown>>;
  apply_pending: boolean;
  queue_desk?: 'none' | 'agent' | 'supervisor' | 'both';
  phone_load?: Record<string, unknown>;
  /** Echo test code; empty when it is turned off. */
  echo_code?: string;
};

export type PortalCall = {
  id: string;
  source: string;
  destination: string;
  direction: string;
  disposition: string;
  start_at: string | null;
  end_at?: string | null;
  answer_at?: string | null;
  duration: number;
  billsec?: number;
  ringsec?: number;
  did?: string | null;
  recording?: { stream_url?: string | null } | null;
};

export type PortalVm = {
  id: string;
  caller_id: string;
  caller_name: string;
  duration_ms: number;
  folder?: string;
  is_new: boolean;
  bytes?: number;
  received_at: string | null;
  audio_url: string;
};
