import type { RouteLocationNormalized, Router } from 'vue-router';

function scoped(route: Pick<RouteLocationNormalized, 'meta' | 'path'>): boolean {
  return (
    route.meta.requiresEducationAuth === true ||
    (route.meta.requiresAdminAuth === true && !route.path.startsWith('/admin'))
  );
}

// Undefined means the link did not request a scope. An invalid scope must never
// select the first membership or silently fall back to the current one.
export function linkedOrganization(
  route: Pick<RouteLocationNormalized, 'meta' | 'path' | 'query'>,
): string | undefined {
  const value = route.query.workspaceOrg;
  if (value === undefined || !scoped(route)) return undefined;
  return typeof value === 'string' ? value : '';
}

export function workspaceDestination(
  router: Router,
  path?: string,
  organizationId?: string | null,
): string | undefined {
  if (!path || !/^\/(?!\/)/.test(path) || path.includes('\\')) return undefined;
  const route = router.resolve(path);
  if (!route.matched.length || route.name === 'not-found') return undefined;
  const query = { ...route.query };
  delete query.workspaceOrg;
  if (organizationId && scoped(route) && !route.meta.notificationStudent)
    query.workspaceOrg = organizationId;
  return router.resolve({ path: route.path, query, hash: route.hash }).fullPath;
}

// A deliberate change of organization leaves the resource that belonged to the old one.
export function switchLinkedOrganization(router: Router, id: string): boolean {
  const route = router.currentRoute.value;
  const query = { ...route.query };
  if (linkedOrganization(route) === undefined && !('deviceId' in query) && !('fileId' in query))
    return false;
  delete query.deviceId;
  delete query.fileId;
  delete query.assetId;
  void router.replace({
    path: route.path,
    query: { ...query, workspaceOrg: id },
    hash: route.hash,
  });
  return true;
}
