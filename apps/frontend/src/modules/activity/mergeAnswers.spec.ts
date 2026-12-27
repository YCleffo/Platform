import { describe, expect, it } from 'vitest';
import { mergeAnswers, sameAnswers } from './mergeAnswers';

describe('merging attempt answers', () => {
  it.each([
    ['keeps a local change', { a: 1, b: 2 }, { a: 10, b: 2 }, { a: 1, b: 2 }, { a: 10, b: 2 }],
    ['takes a server change', { a: 1, b: 2 }, { a: 1, b: 2 }, { a: 1, b: 20 }, { a: 1, b: 20 }],
    ['joins different answers', { a: 1 }, { a: 1, b: 2 }, { a: 1, c: 3 }, { a: 1, b: 2, c: 3 }],
    ['prefers the local side of a collision', { a: 1 }, { a: 2 }, { a: 3 }, { a: 2 }],
    ['keeps an erased answer erased', { a: 'x' }, { a: '' }, { a: 'x' }, { a: '' }],
    ['keeps a removed answer removed', { a: 'x', b: 1 }, { b: 1 }, { a: 'x', b: 1 }, { b: 1 }],
    [
      'does not count an untouched empty field',
      {},
      { a: '', b: [] },
      { a: 'x', b: [1] },
      { a: 'x', b: [1] },
    ],
    [
      'compares nested values',
      { a: { x: 1, y: [2] } },
      { a: { y: [2], x: 1 } },
      { a: { x: 5 } },
      { a: { x: 5 } },
    ],
  ])('%s', (_name, base, local, server, expected) => {
    expect(mergeAnswers(base, local, server)).toEqual(expected);
  });

  it('does not change its arguments', () => {
    const server = { a: 1 };
    mergeAnswers({}, { b: 2 }, server);
    expect(server).toEqual({ a: 1 });
  });

  it('treats a missing and an empty answer as the same', () => {
    expect(sameAnswers({ a: '', b: 1 }, { b: 1 })).toBe(true);
    expect(sameAnswers({ a: 0 }, {})).toBe(false);
    expect(sameAnswers({ a: [1, 2] }, { a: [2, 1] })).toBe(false);
  });
});
