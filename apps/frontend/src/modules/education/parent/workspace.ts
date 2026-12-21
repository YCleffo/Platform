import { computed, ref, shallowRef, watch } from 'vue';
import { defineStore } from 'pinia';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { mediaController } from '@/shared/media/mediaController';
import { applyContextLocale } from '@/shared/i18n';
import type { ParentChild, ParentContext } from './api';

export const parentChildKey = (child: Pick<ParentChild, 'organizationId' | 'id'>): string =>
  `${child.organizationId}:${child.id}`;

export const useParentWorkspace = defineStore('educationParentWorkspace', () => {
  const context = shallowRef<ParentContext | null>(null);
  const selectedKey = ref('');
  const child = computed(
    () =>
      context.value?.children.find((item) => parentChildKey(item) === selectedKey.value) ?? null,
  );
  const revision = ref(0);
  const loading = ref(false);
  const error = shallowRef<unknown>(null);
  let controller: AbortController | null = null;
  let generation = 0;

  function leave(): void {
    generation++;
    controller?.abort();
    revision.value++;
    context.value = null;
    loading.value = false;
    error.value = null;
  }
  function reset(): void {
    leave();
    selectedKey.value = '';
  }
  watch(coreAdminSessionEpoch, reset, { flush: 'sync' });
  watch(
    selectedKey,
    (next, previous) => {
      if (previous && next !== previous) mediaController.reset();
    },
    { flush: 'sync' },
  );

  function select(key: string): void {
    if (key === selectedKey.value) return;
    revision.value++;
    selectedKey.value = key;
  }
  function chooseChild(key: string): void {
    if (context.value?.children.some((item) => parentChildKey(item) === key)) select(key);
  }
  function denyChild(): void {
    const denied = selectedKey.value;
    if (!denied) return;
    controller?.abort();
    generation++;
    select('');
    if (context.value)
      context.value = {
        ...context.value,
        children: context.value.children.filter((item) => parentChildKey(item) !== denied),
      };
  }
  function clearSelection(): void {
    select('');
  }
  async function loadContext(preferredKey?: string): Promise<void> {
    if (!coreAdminSession.accessToken()) {
      reset();
      return;
    }
    controller?.abort();
    const request = new AbortController();
    controller = request;
    const version = ++generation;
    const epoch = coreAdminSession.epoch();
    if (preferredKey && preferredKey !== selectedKey.value) select('');
    const selectionAtStart = selectedKey.value;
    const expected = preferredKey ?? selectionAtStart;
    error.value = null;
    loading.value = context.value === null;
    const current = () =>
      !request.signal.aborted && version === generation && epoch === coreAdminSession.epoch();
    try {
      const { parentApi } = await import('./api');
      if (!current()) return;
      const result = await parentApi.context(request.signal);
      if (!current()) return;
      const changedWhileLoading = selectionAtStart !== selectedKey.value;
      const desired = changedWhileLoading ? selectedKey.value : expected;
      const chosen = result.children.some((item) => parentChildKey(item) === desired)
        ? desired
        : changedWhileLoading || preferredKey || !result.children[0]
          ? ''
          : parentChildKey(result.children[0]);
      if (context.value && context.value.personId !== result.personId) {
        revision.value++;
        mediaController.reset();
      }
      select(chosen);
      // The layout reconciles the latest URL synchronously when the context arrives.
      context.value = result;
      applyContextLocale(result.locale);
    } catch (failure) {
      if (current()) {
        select('');
        context.value = null;
        error.value = failure;
      }
    } finally {
      if (current()) loading.value = false;
    }
  }
  return {
    context,
    selectedKey,
    child,
    revision,
    loading,
    error,
    reset,
    leave,
    chooseChild,
    denyChild,
    clearSelection,
    loadContext,
  };
});
