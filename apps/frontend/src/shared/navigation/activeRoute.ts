import type { Component } from 'vue';
import type { RouteLocationRaw, RouteMeta } from 'vue-router';

export interface NavigationItem {
  label: string;
  icon: Component;
  routeName: string;
  to?: RouteLocationRaw;
}

export function navigationLocation(
  item: Pick<NavigationItem, 'routeName' | 'to'>,
): RouteLocationRaw {
  return item.to ?? { name: item.routeName };
}

export function activeNavigationRoute(
  route: { meta: RouteMeta; name?: string | symbol | null },
  sectionKey = 'primaryNavigation',
): string {
  const section = route.meta[sectionKey];
  return typeof section === 'string' ? section : typeof route.name === 'string' ? route.name : '';
}
