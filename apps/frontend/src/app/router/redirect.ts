import type { Router } from 'vue-router';

/** Only known product pages may be used as post-authentication destinations. */
export function platformRedirect(value: unknown, router: Pick<Router, 'resolve'>): string | null {
  if (
    typeof value !== 'string' ||
    !value.startsWith('/') ||
    value.startsWith('//') ||
    value.includes('\\')
  )
    return null;
  try {
    const target = new URL(value, location.origin);
    if (target.origin !== location.origin || target.pathname.startsWith('//')) return null;
    const path = target.pathname + target.search + target.hash;
    const route = router.resolve(path);
    if (route.name === 'not-found' || route.meta.interfaceScope === 'operator') return null;
    return route.meta.workspaceShell ||
      route.meta.requiresEducationAuth ||
      route.name === 'invitation'
      ? path
      : null;
  } catch {
    return null;
  }
}
