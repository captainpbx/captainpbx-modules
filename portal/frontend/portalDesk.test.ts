import { describe, expect, it } from 'vitest';
import {
  abandonPct,
  activeCallerForMember,
  answeredPct,
  applyLive,
  collectStaff,
  deskCallerLabel,
  isBusyQueue,
  longestWaitTone,
  memberState,
  presenceOf,
  queueHeat,
  readyTone,
  serviceLevelSeconds,
  waitPressurePct,
  waitTone,
} from './portalDesk';

describe('queue tile heat', () => {
  it('stays calm when nobody is waiting', () => {
    expect(queueHeat({ waiting: 0, longestWait: 0, ready: 0, servicelevel: 60 })).toBe('calm');
    expect(waitTone(0)).toBe('good');
  });

  it('warns when callers wait under the service level', () => {
    expect(queueHeat({ waiting: 1, longestWait: 20, ready: 2, servicelevel: 60 })).toBe('warn');
    expect(longestWaitTone(20, 1, 60)).toBe('good');
    expect(longestWaitTone(60, 1, 60)).toBe('warn');
  });

  it('goes hot when wait is twice the service level or nobody is ready', () => {
    expect(queueHeat({ waiting: 1, longestWait: 120, ready: 2, servicelevel: 60 })).toBe('hot');
    expect(queueHeat({ waiting: 1, longestWait: 10, ready: 0, servicelevel: 60 })).toBe('hot');
    expect(readyTone(0, 1)).toBe('hot');
    expect(isBusyQueue({ waiting: 1, longest_wait: 10, servicelevel: 60, ready: 0 } as never, 0, 10)).toBe(true);
  });

  it('does not treat answer rate as service level', () => {
    expect(answeredPct(95, 5)).toBe(95);
    expect(abandonPct(95, 5)).toBe(5);
    expect(queueHeat({ waiting: 0, longestWait: 0, ready: 3, servicelevel: 60 })).toBe('calm');
    expect(serviceLevelSeconds(0)).toBe(60);
    expect(waitPressurePct(60, 1, 60)).toBe(50);
  });
});

describe('memberState and activeCallerForMember', () => {
  const member = {
    extension_id: 'E1',
    number: '1003',
    display_name: 'Pat',
    mode: 'static',
    paused: false,
    logged_in: true,
  };

  it('shows ringing while talk is ringing, not talking', () => {
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'busy', talk: 'ringing' } })).toBe('ringing');
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'busy', talk: 'inuse' } })).toBe('talking');
  });

  it('maps presence that blocks queue offers into Status', () => {
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'dnd', talk: 'idle' } })).toBe('dnd');
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'away', talk: 'idle' } })).toBe('unavailable');
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'offline', talk: 'idle' } })).toBe(
      'unavailable',
    );
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'available', talk: 'idle' } })).toBe('ready');
  });

  it('uses queue.live active when presence talk is idle', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 1,
      answered_today: 1,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [{ uniqueid: 'c1', caller: '02079460000', agent_number: '1003' }],
      members: [member],
    };
    expect(memberState(member, { E1: { extension_id: 'E1', state: 'available', talk: 'idle' } }, queue)).toBe(
      'talking',
    );
  });

  it('resolves caller while talking even when talk snap is idle', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 1,
      answered_today: 1,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [{ uniqueid: 'c1', caller: '02079460000', agent_number: '1003' }],
      members: [member],
    };
    const state = memberState(member, { E1: { extension_id: 'E1', state: 'available', talk: 'idle' } }, queue);
    expect(deskCallerLabel(queue, member, state, 'Unknown')).toBe('02079460000');
  });

  it('resolves the connected caller for an agent from live active rows', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 1,
      answered_today: 1,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [
        {
          uniqueid: 'c1',
          caller: '02079460000',
          caller_name: 'Acme',
          agent_number: '1003',
          agent_interface: 'Local/1003@acme-from-internal',
        },
      ],
      members: [member],
    };
    expect(activeCallerForMember(queue, member)).toBe('Acme (02079460000)');
  });

  it('shows head waiter on ringing when offers have not landed yet', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 1,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [{ caller: '1004', caller_name: 'QASara', uniqueid: 'w1' }],
      active: [],
      members: [member],
    };
    expect(deskCallerLabel(queue, member, 'ringing', 'Unknown')).toBe('QASara (1004)');
  });

  it('matches an agent with empty active.caller then falls back to ring offer', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 1,
      answered_today: 1,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [
        {
          uniqueid: 'agent-leg',
          caller: '',
          agent_number: '1003',
          agent_interface: 'Local/1003@acme-queue-agent/n',
        },
      ],
      offers: { '1003': { caller: '02079460011', uniqueid: 'caller-1' } },
      members: [member],
    };
    expect(activeCallerForMember(queue, member)).toBe('02079460011');
  });

  it('falls back to sole waiter when active matches but caller is empty', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 1,
      talking: 1,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [{ caller: '02079460022', uniqueid: 'w1' }],
      active: [{ uniqueid: 'a1', caller: 'unknown', agent_number: '1003' }],
      members: [member],
    };
    expect(activeCallerForMember(queue, member)).toBe('02079460022');
  });

  it('deskCallerLabel stays dash for conference presence without queue active', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [],
      members: [member],
    };
    expect(deskCallerLabel(queue, member, 'talking', 'Unknown')).toBe('—');
  });

  it('deskCallerLabel shows Unknown only when queue-implicated without CID', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 1,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [{ uniqueid: 'a1', caller: '', agent_number: '1003' }],
      members: [member],
    };
    expect(deskCallerLabel(queue, member, 'talking', 'Unknown')).toBe('Unknown');
  });

  it('deskCallerLabel hides stale ring offer when agent is Ready', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor',
      callers: [],
      active: [],
      offers: { '1003': { caller: '1005', uniqueid: 'old' } },
      members: [member],
    };
    expect(deskCallerLabel(queue, member, 'ready', 'Unknown')).toBe('—');
  });
});

describe('presenceOf', () => {
  it('uses declared presence and custom label', () => {
    expect(presenceOf({ extension_id: 'E1', state: 'away', custom_label: 'Lunch' })).toEqual({
      state: 'away',
      labelKey: 'presence.away',
      custom: 'Lunch',
    });
  });

  it('falls back to offline when nothing is published', () => {
    expect(presenceOf(undefined).state).toBe('offline');
    expect(presenceOf({ extension_id: 'E1', state: 'unknown' }).labelKey).toBe('presence.offline');
  });
});

describe('agent roster counts', () => {
  const agent = {
    extension_id: 'E1',
    number: '1001',
    display_name: 'Ada',
    desk: 'agent' as const,
    mode: 'static' as const,
    logged_in: true,
    paused: false,
  };
  const supervisor = {
    extension_id: 'E2',
    number: '1002',
    display_name: 'Sam',
    desk: 'supervisor' as const,
    mode: 'static' as const,
    logged_in: true,
    paused: false,
  };

  it('omits supervisor-only members from collectStaff', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor' as const,
      callers: [],
      active: [],
      members: [agent, supervisor],
    };
    const rows = collectStaff([queue], {}, '');
    expect(rows).toHaveLength(1);
    expect(rows[0].member.number).toBe('1001');
  });

  it('prefers active[] length for talking when applying live', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 0,
      talking: 2,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor' as const,
      callers: [],
      active: [],
      members: [agent],
    };
    const next = applyLive(queue, {
      queue_id: 'Q1',
      waiting: 0,
      talking: 5,
      answered_today: 0,
      abandoned_today: 0,
      active: [{ uniqueid: 'c1', agent_number: '1001' }],
    });
    expect(next.talking).toBe(1);
    expect(next.active).toHaveLength(1);
  });

  it('does not wipe waiting callers when a sparse live frame sends empty callers', () => {
    const queue = {
      id: 'Q1',
      name: 'Sales',
      number: '600',
      waiting: 1,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      can_supervise: true,
      my_desk: 'supervisor' as const,
      callers: [{ caller: '1004', caller_name: 'QASara', uniqueid: 'c1' }],
      active: [],
      members: [],
    };
    const next = applyLive(queue, {
      queue_id: 'Q1',
      waiting: 1,
      talking: 0,
      answered_today: 0,
      abandoned_today: 0,
      callers: [],
      active: [],
      seq: 2,
    });
    expect(next.callers).toHaveLength(1);
    expect(next.callers[0]?.caller_name).toBe('QASara');
  });
});
