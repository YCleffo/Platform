import { computed, inject, provide, shallowRef, watch, type Ref } from 'vue';
import {
  matchedRouteKey,
  useRoute,
  type RouteLocationNormalizedLoaded,
  type RouteRecordNormalized,
} from 'vue-router';
import { registerPageHeading, shellPageLabel } from '@/shared/ui/pages/pageHeading';
import { platformBranding } from '@/shared/branding';
import { i18n } from '@/shared/i18n';

const catalogPlan = shallowRef<{ code: string; name?: string }>();
const shellPages = shallowRef<readonly { path: string; label: string }[]>([]);

export function provideShellPageTitle(
  pageLabel: () => string | undefined,
  desktop: Readonly<Ref<boolean>>,
): void {
  const route = useRoute();
  provide(
    shellPageLabel,
    computed(() => (desktop.value ? (pageLabel() ?? '') : '')),
  );
  const shellRecord = inject(matchedRouteKey, undefined)?.value;
  type PageHeading = {
    title: Readonly<Ref<string>>;
    record?: RouteRecordNormalized;
    path: string;
  };
  const pageHeadings = shallowRef<readonly PageHeading[]>([]);
  provide(registerPageHeading, (title, record) => {
    const heading = { title, record, path: route.path };
    pageHeadings.value = [...pageHeadings.value, heading];
    return () => {
      pageHeadings.value = pageHeadings.value.filter((entry) => entry !== heading);
    };
  });
  const pageTitle = computed(() => {
    if (shellRecord && !route.matched.some((record) => record === shellRecord)) return '';
    const label = pageLabel();
    if (label) return label;
    const headings = pageHeadings.value.filter(({ title }) => title.value.trim());
    for (const record of [...route.matched].reverse()) {
      const heading = headings.filter((entry) => entry.record === record).at(-1);
      if (heading) return heading.title.value.trim();
    }
    return (
      headings
        .filter((entry) => !entry.record && entry.path === route.path)
        .at(-1)
        ?.title.value.trim() ?? ''
    );
  });
  watch(
    [() => route.path, pageTitle],
    ([path, label], _previous, cleanup) => {
      if (label) cleanup(publishShellPageTitle(path, label));
    },
    { immediate: true },
  );
}

function publishShellPageTitle(path: string, label: string): () => void {
  const page = { path, label };
  shellPages.value = [...shellPages.value, page];
  return () => {
    shellPages.value = shellPages.value.filter((entry) => entry !== page);
  };
}

export function setPlanMetadata(plan?: { code: string; name?: string }): void {
  catalogPlan.value = plan;
}

function metadata(name: string, value: string, property = false): void {
  const attr = property ? 'property' : 'name';
  const tag =
    document.head.querySelector<HTMLMetaElement>('meta[' + attr + '="' + name + '"]') ??
    document.createElement('meta');
  tag.setAttribute(attr, name);
  tag.content = value;
  if (!tag.isConnected) document.head.appendChild(tag);
}

function canonical(url?: string): void {
  const current = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]');
  if (!url) {
    current?.remove();
    return;
  }
  const link = current ?? document.createElement('link');
  link.rel = 'canonical';
  link.href = url;
  if (!link.isConnected) document.head.appendChild(link);
}

export function initPageMetadata(route: Ref<RouteLocationNormalizedLoaded>) {
  return watch(
    () => {
      const current = route.value;
      const brand = platformBranding.name;
      const { t } = i18n.global;
      const locale = i18n.global.locale.value;
      const plan =
        current.name === 'plan-detail' && current.params.code === catalogPlan.value?.code
          ? catalogPlan.value
          : undefined;
      const publicPage =
        current.name === 'catalog' ||
        current.name === 'plans' ||
        (current.name === 'plan-detail' && (plan === undefined || Boolean(plan.name)));
      const shellTitle = shellPages.value
        .filter((page) => page.path === current.path)
        .at(-1)?.label;
      const pageTitle =
        current.name === 'catalog'
          ? ''
          : current.name === 'plans'
            ? t('plans.compareTitle')
            : (plan?.name ??
              (current.name === 'plan-detail'
                ? t('nav.catalog')
                : current.name === 'search'
                  ? t('workspace.searchTitle')
                  : (shellTitle ?? '')));
      const title = pageTitle ? pageTitle + ' · ' + brand : brand;
      const description = plan?.name
        ? t('seo.plan', { plan: plan.name, brand })
        : current.name === 'plans'
          ? t('plans.compareSubtitle')
          : t('seo.description', { brand });
      const path = current.path.replace(/\/+$/, '') || '/';
      const url = publicPage ? new URL(path, location.origin).href : undefined;
      return { title, description, url, locale };
    },
    ({ title, description, url, locale }) => {
      document.title = title;
      metadata('description', description);
      metadata('robots', url ? 'index, follow' : 'noindex, nofollow');
      metadata('og:title', title, true);
      metadata('og:description', description, true);
      metadata('og:locale', locale === 'ru' ? 'ru_RU' : 'en_US', true);
      canonical(url);
    },
    { immediate: true },
  );
}
