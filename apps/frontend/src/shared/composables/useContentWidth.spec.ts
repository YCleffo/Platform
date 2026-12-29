import { createApp, h, watch } from 'vue';
import { expect, it, vi } from 'vitest';
import { mockContentWidth } from '@/test/contentWidth';
import { useContentWidth } from './useContentWidth';

it('measures a new host immediately and reflows once outside observer delivery', async () => {
  const resize = mockContentWidth('.host', 960);
  const widths: number[] = [];
  const app = createApp({
    setup() {
      const { width, measure } = useContentWidth();
      watch(width, (value) => widths.push(value), { flush: 'sync' });
      return () => h('div', { ref: measure, class: 'host' });
    },
  });
  try {
    app.mount(document.createElement('div'));
    expect(widths).toEqual([960]);
    const frames = [resize(780), resize(760), resize(640)];
    expect(widths).toEqual([960]);
    await Promise.all(frames);
    expect(widths).toEqual([960, 640]);
    await Promise.all([resize(920), resize(640)]);
    expect(widths).toEqual([960, 640]);
    const pending = resize(720);
    app.unmount();
    await pending;
    expect(widths).toEqual([960, 640]);
  } finally {
    vi.unstubAllGlobals();
  }
});
