import { describe, expect, it } from 'vitest';
import { isNearTimelineBottom, readTimelineAnchor, restoreTimelineAnchor } from './timelineScroll';

function rect(top: number, height = 40): DOMRect {
  return {
    top,
    bottom: top + height,
    height,
    left: 0,
    right: 0,
    width: 0,
    x: 0,
    y: top,
    toJSON: () => ({}),
  } as DOMRect;
}

function makeTimeline() {
  const box = document.createElement('div');
  const first = document.createElement('article');
  first.dataset.messageId = 'message-1';
  const second = document.createElement('article');
  second.dataset.messageId = 'message-2';
  box.append(first, second);
  Object.defineProperty(box, 'scrollHeight', { value: 1000, configurable: true });
  Object.defineProperty(box, 'clientHeight', { value: 400, configurable: true });
  box.getBoundingClientRect = () => rect(100, 400);
  first.getBoundingClientRect = () => rect(80);
  second.getBoundingClientRect = () => rect(140);
  return { box, first, second };
}

describe('timelineScroll', () => {
  it('detects the bottom with a tolerance', () => {
    const { box } = makeTimeline();
    box.scrollTop = 300;
    expect(isNearTimelineBottom(box)).toBe(false);
    box.scrollTop = 500;
    expect(isNearTimelineBottom(box)).toBe(false);
    box.scrollTop = 560;
    expect(isNearTimelineBottom(box)).toBe(true);
  });

  it('reads the first visible message as the anchor', () => {
    const { box } = makeTimeline();
    expect(readTimelineAnchor(box)).toEqual({ id: 'message-1', offset: -20 });
    expect(readTimelineAnchor(null)).toBeNull();
  });

  it('restores the anchor after content height changes', () => {
    const { box, first } = makeTimeline();
    box.scrollTop = 300;
    const anchor = readTimelineAnchor(box);
    first.getBoundingClientRect = () => rect(140);
    expect(restoreTimelineAnchor(box, anchor)).toBe(true);
    expect(box.scrollTop).toBe(360);
  });

  it('does not fake a restore when the anchor is gone', () => {
    const { box } = makeTimeline();
    expect(restoreTimelineAnchor(box, { id: 'missing', offset: 0 })).toBe(false);
  });
});
