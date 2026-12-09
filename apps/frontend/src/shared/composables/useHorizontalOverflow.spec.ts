import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import { afterEach, expect, it, vi } from 'vitest';
import { useHorizontalOverflow } from './useHorizontalOverflow';

afterEach(() => vi.unstubAllGlobals());

it('measures actual width and rechecks after content or viewport resize', async () => {
  let measured: () => void = () => {};
  const disconnect = vi.fn();
  vi.stubGlobal(
    'ResizeObserver',
    class {
      constructor(callback: () => void) {
        measured = callback;
      }
      observe() {}
      disconnect = disconnect;
    },
  );
  let contentWidth = 400;
  let regionWidth = 500;
  const region = document.createElement('div');
  region.append(document.createElement('table'));
  Object.defineProperties(region, {
    clientWidth: { get: () => regionWidth },
    scrollWidth: { get: () => contentWidth },
  });
  const target = ref<HTMLElement | null>(null);
  const wrapper = mount(
    defineComponent({
      setup() {
        const overflowing = useHorizontalOverflow(target);
        return () => h('p', String(overflowing.value));
      },
    }),
  );
  target.value = region;
  await flushPromises();
  expect(wrapper.text()).toBe('false');
  regionWidth = 360;
  measured();
  await flushPromises();
  expect(wrapper.text()).toBe('true');
  contentWidth = 300;
  measured();
  await flushPromises();
  expect(wrapper.text()).toBe('false');
  wrapper.unmount();
  expect(disconnect).toHaveBeenCalled();
});
