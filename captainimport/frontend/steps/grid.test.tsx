import { describe, expect, it } from 'vitest';
import { pageList } from './grid';

describe('pageList', () => {
  it('shows every page when there are few', () => {
    expect(pageList(2, 5)).toEqual([1, 2, 3, 4, 5]);
  });
  it('keeps first and last with gaps around the current page', () => {
    expect(pageList(1, 80)).toEqual([1, 2, 3, 4, 5, null, 80]);
    expect(pageList(40, 80)).toEqual([1, null, 39, 40, 41, null, 80]);
    expect(pageList(80, 80)).toEqual([1, null, 76, 77, 78, 79, 80]);
  });
});
