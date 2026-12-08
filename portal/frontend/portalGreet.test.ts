import { describe, expect, it } from 'vitest';
import { formatAnnounceDuration, greetExtraHeaders, inviteDialOptions } from './portalGreet';

const ID = '01M98CAWWTCYNERNN74F2SSYYA';

describe('portal greet headers', () => {
  it('adds X-Captain-Greet when a pick is set', () => {
    expect(greetExtraHeaders(ID)).toEqual(['X-Captain-Greet: ' + ID]);
    expect(inviteDialOptions(ID, 12).extraHeaders).toEqual(['X-Captain-Greet: ' + ID]);
  });

  it('omits the header when None', () => {
    expect(greetExtraHeaders(undefined)).toBeUndefined();
    expect(greetExtraHeaders('')).toBeUndefined();
    expect(inviteDialOptions(undefined, 12).extraHeaders).toBeUndefined();
  });

  it('formats duration as m:ss style for the picker', () => {
    expect(formatAnnounceDuration(6000)).toBe('0:06');
  });
});
