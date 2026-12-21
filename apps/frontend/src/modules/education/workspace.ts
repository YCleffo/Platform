import { defineStore } from 'pinia';
import { ref, watch } from 'vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { clearEducationCache, invalidateEducationCache, scopeEducationCache } from './cache';
import { mediaController } from '@/shared/media/mediaController';
import { applyContextLocale } from '@/shared/i18n';
import type { EducationContext, Header } from './educationTypes';

export const useEducationWorkspace = defineStore('educationWorkspace', () => {
  const context = ref<EducationContext | null>(null);
  const organizationId = ref('');
  const header = ref<Header | null>(null);
  const revision = ref(0);
  const loading = ref(false);
  const headerLoading = ref(false);
  const error = ref<unknown>(null);
  const headerError = ref<unknown>(null);
  let contextRequest: { controller: AbortController; result: Promise<void> } | null = null;
  let headerController: AbortController | null = null;
  let headerReceivedAt = 0;

  function estimatedNow(): number {
    if (!header.value) return Number.NaN;
    return Date.parse(header.value.now) + Math.max(0, performance.now() - headerReceivedAt);
  }

  function cancelRequests(): void {
    contextRequest?.controller.abort();
    contextRequest = null;
    headerController?.abort();
    headerController = null;
    loading.value = false;
    headerLoading.value = false;
  }
  function reset(): void {
    clearEducationCache();
    cancelRequests();
    revision.value++;
    context.value = null;
    organizationId.value = '';
    header.value = null;
    error.value = null;
    headerError.value = null;
    loading.value = false;
  }
  watch(coreAdminSessionEpoch, reset, { flush: 'sync' });
  function chooseOrganization(id: string): void {
    if (id === organizationId.value) return;
    if (
      id &&
      !context.value?.organizations.some((item) => item.id === id && (item.teacher || item.student))
    )
      return;
    scopeEducationCache(id);
    headerController?.abort();
    headerController = null;
    headerLoading.value = false;
    revision.value++;
    header.value = null;
    headerError.value = null;
    organizationId.value = id;
  }
  async function refreshHeader(
    mode: 'background' | 'settings' | 'reconcileProfile' = 'background',
  ): Promise<void> {
    const org = organizationId.value;
    if (!org) return;
    if (
      context.value?.organizations.find((item) => item.id === org)?.parent &&
      !context.value.organizations.some((item) => item.id === org && (item.teacher || item.student))
    )
      return;
    if (mode === 'background' && headerController) return;
    if (mode !== 'background') invalidateEducationCache(['header', 'lessons', 'profile']);
    headerController?.abort();
    const controller = new AbortController();
    headerController = controller;
    const version = revision.value;
    const epoch = coreAdminSession.epoch();
    scopeEducationCache(org);
    headerLoading.value = true;
    headerError.value = null;
    try {
      const { educationApi } = await import('./api');
      if (controller.signal.aborted || epoch !== coreAdminSession.epoch()) return;
      const result =
        mode === 'reconcileProfile'
          ? await educationApi.profile(org, controller.signal)
          : await educationApi.header(org, controller.signal);
      if (
        controller.signal.aborted ||
        version !== revision.value ||
        epoch !== coreAdminSession.epoch()
      )
        return;
      headerReceivedAt = performance.now();
      header.value = result;
      applyContextLocale(result.locale);
    } catch (caught) {
      if (
        !controller.signal.aborted &&
        version === revision.value &&
        epoch === coreAdminSession.epoch()
      ) {
        headerError.value = caught;
      }
    } finally {
      if (headerController === controller) {
        headerController = null;
        headerLoading.value = false;
      }
    }
  }
  watch(
    organizationId,
    (next, previous) => {
      if (previous && next !== previous) mediaController.reset();
      void refreshHeader();
    },
    { flush: 'sync' },
  );
  function loadContext(preferred?: string, strict = false): Promise<void> {
    if (contextRequest) return contextRequest.result;
    const controller = new AbortController();
    const epoch = coreAdminSession.epoch();
    loading.value = true;
    error.value = null;
    const result = import('./api')
      .then(({ educationApi }) => {
        controller.signal.throwIfAborted();
        return educationApi.context(controller.signal);
      })
      .then((loaded) => {
        if (controller.signal.aborted || epoch !== coreAdminSession.epoch()) return;
        context.value = loaded;
        applyContextLocale(loaded.locale);
        const workspaces = loaded.organizations.filter((item) => item.teacher || item.student);
        const requested = typeof preferred === 'string' ? preferred : undefined;
        const id = requested ?? organizationId.value;
        const next = workspaces.some((item) => item.id === id)
          ? id
          : !strict && workspaces.length === 1
            ? workspaces[0]!.id
            : '';
        if (next && next === organizationId.value) void refreshHeader();
        else chooseOrganization(next);
      })
      .catch((caught: unknown) => {
        if (!controller.signal.aborted && epoch === coreAdminSession.epoch()) error.value = caught;
      })
      .finally(() => {
        if (contextRequest?.controller === controller) {
          contextRequest = null;
          loading.value = false;
        }
      });
    contextRequest = { controller, result };
    return result;
  }
  return {
    context,
    organizationId,
    header,
    revision,
    loading,
    headerLoading,
    error,
    headerError,
    reset,
    cancelRequests,
    chooseOrganization,
    loadContext,
    refreshHeader,
    estimatedNow,
  };
});
