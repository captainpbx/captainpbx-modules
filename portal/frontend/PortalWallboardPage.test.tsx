import { describe, expect, it } from 'vitest';
import { shouldShowApplianceClock } from './PortalWallboardPage';

describe('wallboard clocks', () => {
  it('shows a second clock when the browser timezone differs from PBX UTC', () => {
    const now = Date.parse('2026-09-21T12:30:00Z');
    expect(shouldShowApplianceClock('Asia/Kolkata', 'UTC', now)).toBe(true);
    expect(shouldShowApplianceClock('America/New_York', 'UTC', now)).toBe(true);
    expect(shouldShowApplianceClock('UTC', 'UTC', now)).toBe(false);
    expect(shouldShowApplianceClock('Etc/UTC', 'UTC', now)).toBe(false);
  });
});
