import { describe, expect, it } from 'vitest';
import { shouldShowApplianceClock, wallColumns } from './PortalWallboardPage';

describe('wallboard clocks', () => {
  it('shows a second clock when the browser timezone differs from PBX UTC', () => {
    const now = Date.parse('2026-09-21T12:30:00Z');
    expect(shouldShowApplianceClock('Asia/Kolkata', 'UTC', now)).toBe(true);
    expect(shouldShowApplianceClock('America/New_York', 'UTC', now)).toBe(true);
    expect(shouldShowApplianceClock('UTC', 'UTC', now)).toBe(false);
    expect(shouldShowApplianceClock('Etc/UTC', 'UTC', now)).toBe(false);
  });
});

describe('wallboard cards', () => {
  it('picks a number per row that fills the screen', () => {
    expect([1, 2, 3, 4, 5, 6, 8, 9, 12, 20].map(wallColumns)).toEqual([1, 2, 3, 2, 3, 3, 4, 3, 4, 5]);
  });
});
