import { onMounted, onScopeDispose, readonly, ref } from 'vue';

/** Use for adaptive content with distinct interaction models, not for cosmetic styling. */
export function useMediaQuery(query: string) {
  const media = typeof window !== 'undefined' ? window.matchMedia?.(query) : undefined;
  const matches = ref(media?.matches ?? false);
  function sync(): void {
    matches.value = media?.matches ?? false;
  }
  onMounted(() => {
    media?.addEventListener('change', sync);
    sync();
  });
  onScopeDispose(() => media?.removeEventListener('change', sync));
  return readonly(matches);
}
