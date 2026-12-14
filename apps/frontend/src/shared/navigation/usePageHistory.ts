import { computed } from 'vue';
import type { Router } from 'vue-router';

export function usePageHistory(router?: Router) {
  const state = computed(() => {
    void router?.currentRoute.value;
    return router?.options.history.state;
  });
  const canGoBack = computed(() => typeof state.value?.back === 'string');
  const canGoForward = computed(() => typeof state.value?.forward === 'string');

  return {
    canGoBack,
    canGoForward,
    goBack: () => {
      if (canGoBack.value) router?.back();
    },
    goForward: () => {
      if (canGoForward.value) router?.forward();
    },
  };
}
