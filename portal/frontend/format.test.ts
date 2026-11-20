import { describe, expect, it } from 'vitest';
import { partyLabel } from './format';

describe('partyLabel', () => {
  it('joins a distinct display name and extension', () => {
    expect(partyLabel('Ada', '1001')).toBe('Ada | 1001');
  });

  it('uses only the extension when the name is empty or the same', () => {
    expect(partyLabel('', '1001')).toBe('1001');
    expect(partyLabel('1001', '1001')).toBe('1001');
    expect(partyLabel('  1006  ', '1006')).toBe('1006');
  });

  it('falls back to whichever part exists', () => {
    expect(partyLabel('Ada', '')).toBe('Ada');
    expect(partyLabel(null, null)).toBe('');
  });
});
