import { inject, watch, type WatchSource } from 'vue';
import { routeLocationKey, routerKey } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { isUuid } from '@/shared/api/guards';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import { linkedOrganization } from './workspaceLinks';

// File and device views also render embedded, outside their full-page routes.
export function useWorkspaceResource(
  routeName: string,
  key: 'assetId' | 'fileId' | 'deviceId',
  organization: WatchSource<string>,
  open: (org: string, id: string, signal: AbortSignal) => Promise<void>,
  visibleId: () => string | null | undefined,
  close: () => void,
): void {
  const route = inject(routeLocationKey, null);
  const router = inject(routerKey, null);
  if (!route || !router) return;
  const toast = useToast();
  watch(
    [
      () => (route.name === routeName ? route.query[key] : undefined),
      organization,
      () => linkedOrganization(route),
      coreAdminSessionEpoch,
    ],
    async ([id, org, requested, epoch], previous, onCleanup) => {
      if (!org || id === undefined || (requested !== undefined && requested !== org)) return;
      if (
        previous[0] === id &&
        previous[1] &&
        (previous[1] !== org || previous[3] !== epoch) &&
        previous[2] === requested
      )
        return;
      if (!isUuid(id)) {
        toast.error(i18n.global.t('common.notFoundTitle'));
        return;
      }
      const controller = new AbortController();
      // Closing a deep-linked preview must not reopen it on reload or remove the
      // organization selected by the link. Scope changes dispose this listener first.
      const stop = watch(
        visibleId,
        (current, previous) => {
          if (
            previous !== id ||
            current === id ||
            controller.signal.aborted ||
            route.name !== routeName ||
            route.query[key] !== id
          )
            return;
          const query = { ...route.query };
          delete query[key];
          void router
            .replace({ path: route.path, query, hash: route.hash })
            .catch((error: unknown) => toast.error(resolveErrorMessage(error)));
        },
        { flush: 'post' },
      );
      onCleanup(() => {
        controller.abort();
        stop();
        if (visibleId() === id) close();
      });
      try {
        await open(org, id, controller.signal);
      } catch (error) {
        if (!controller.signal.aborted && coreAdminSessionEpoch.value === epoch)
          toast.error(resolveErrorMessage(error));
      }
    },
    { immediate: true, flush: 'sync' },
  );
}
