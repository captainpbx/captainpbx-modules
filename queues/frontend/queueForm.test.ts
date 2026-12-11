import { describe, expect, it } from 'vitest';
import {
  canAssignSupervisorDesk,
  deskSupervises,
  occupiedSupervisorIds,
  parseQueuePath,
  parseSupervisorSeats,
} from './queueForm';

describe('supervisor seats', () => {
  it('reads used and max from the queues list payload', () => {
    expect(parseSupervisorSeats({ supervisor_seats: { used: 5, max: 5 } })).toEqual({ used: 5, max: 5 });
    expect(parseSupervisorSeats({
      fields: { members: ['supervisor_cap'], supervisor_seats: ['4', '5'] },
    })).toEqual({ used: 4, max: 5 });
    expect(parseSupervisorSeats({
      fields: { supervisor_seats: ['Validation failed', 'Validation failed'] },
      codes: { members: ['supervisor_cap'], supervisor_seats: ['3', '5'] },
    })).toEqual({ used: 3, max: 5 });
    expect(parseSupervisorSeats({})).toBeNull();
  });

  it('counts distinct supervisor desks across queues, using the form for the open queue', () => {
    const occupied = occupiedSupervisorIds(
      [
        {
          id: 'q1',
          members: [
            { extension_id: 'e1', desk: 'supervisor' },
            { extension_id: 'e2', desk: 'agent' },
          ],
        },
        {
          id: 'q2',
          members: [{ extension_id: 'e1', desk: 'both' }],
        },
      ],
      'q1',
      [
        { extension_id: 'e2', desk: 'agent' },
        { extension_id: 'e3', desk: 'both' },
      ],
    );
    expect([...occupied].sort()).toEqual(['e1', 'e3']);
  });

  it('blocks a new supervisor only when the seat cap is full', () => {
    const occupied = new Set(['e1', 'e2']);
    expect(canAssignSupervisorDesk(occupied, 'e1', 2)).toBe(true);
    expect(canAssignSupervisorDesk(occupied, 'e3', 2)).toBe(false);
    expect(canAssignSupervisorDesk(occupied, 'e3', 3)).toBe(true);
    expect(deskSupervises('both')).toBe(true);
    expect(deskSupervises('agent')).toBe(false);
  });
});

describe('queue paths', () => {
  it('reads list, create, settings, and agents pages', () => {
    expect(parseQueuePath('/queues')).toEqual({ kind: 'list' });
    expect(parseQueuePath('/queues/new')).toEqual({ kind: 'new' });
    expect(parseQueuePath('/queues/q1')).toEqual({ kind: 'settings', id: 'q1' });
    expect(parseQueuePath('/queues/q1/agents')).toEqual({ kind: 'agents', id: 'q1' });
    expect(parseQueuePath('/queues/q1/agents/extra')).toEqual({ kind: 'list' });
  });
});
