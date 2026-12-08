import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { describe, expect, it } from 'vitest';
import { useUnsavedChangesGuard } from './useUnsavedChangesGuard';

describe('useUnsavedChangesGuard', () => {
  it('keeps the dirty route on dismissal and lets it leave only after confirmation', async () => {
    const dirty = ref(true);
    let guard!: ReturnType<typeof useUnsavedChangesGuard>;
    const Editor = defineComponent({
      setup() {
        guard = useUnsavedChangesGuard(dirty);
        return () => h('main');
      },
    });
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/edit', component: Editor },
        { path: '/other', component: defineComponent(() => () => h('main')) },
      ],
    });
    await router.push('/edit');
    const wrapper = mount(RouterView, { global: { plugins: [router] } });
    try {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      expect(event.defaultPrevented).toBe(true);

      const first = router.push('/other');
      await flushPromises();
      expect(guard.discardOpen.value).toBe(true);
      guard.discardOpen.value = false;
      await first;
      expect(router.currentRoute.value.path).toBe('/edit');

      const second = router.push('/other');
      await flushPromises();
      expect(guard.discardOpen.value).toBe(true);
      guard.confirmDiscard();
      await second;
      expect(router.currentRoute.value.path).toBe('/other');
      expect(guard.discardOpen.value).toBe(false);
      const after = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(after);
      expect(after.defaultPrevented).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
