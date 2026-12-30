import { computed, inject, provide, shallowRef, watch, type Ref, type Slot } from 'vue';
import {
  matchedRouteKey,
  useRoute,
  type RouteLocationNormalizedLoaded,
  type RouteRecordNormalized,
} from 'vue-router';
import {
  registerPageHeading,
  shellPageBack,
  type PageBack,
  shellPageLabel,
  shellPageSummary,
} from '@/shared/ui/pages/pageHeading';
import { platformBranding } from '@/shared/branding';
import { i18n } from '@/shared/i18n';
import { LOCALE_TAGS } from '@/shared/i18n/locales';

const catalogPlan = shallowRef<{ code: string; name?: string }>();
const shellPages = shallowRef<readonly { path: string; label: string }[]>([]);

export function provideShellPageTitle(
  fallback: () => string | undefined,
  desktop: Readonly<Ref<boolean>>,
  metadataLabel = fallback,
) {
  const route = useRoute();
  const shellRecord = inject(matchedRouteKey, undefined)?.value;
  type PageHeading = {
    title: Readonly<Ref<string>>;
    record?: RouteRecordNormalized;
    path: string;
    summary?: Slot;
    back?: Readonly<Ref<PageBack | undefined>>;
  };
  const pageHeadings = shallowRef<readonly PageHeading[]>([]);
  provide(registerPageHeading, (title, record, summary, back) => {
    const heading = { title, record, path: route.path, summary, back };
    pageHeadings.value = [...pageHeadings.value, heading];
    return () => {
      pageHeadings.value = pageHeadings.value.filter((entry) => entry !== heading);
    };
  });

  // Transitions can keep the previous view mounted. Only the most specific
  // primary heading of the current route may contribute to the persistent bar.
  const activeHeading = computed(() => {
    if (shellRecord && !route.matched.includes(shellRecord)) return;
    const headings = pageHeadings.value.filter(({ title }) => title.value.trim()).reverse();
    for (const record of [...route.matched].reverse()) {
      const heading = headings.find((entry) => entry.record === record);
      if (heading) return heading;
    }
    return headings.find((entry) => !entry.record && entry.path === route.path);
  });
  const pageTitle = computed(() => activeHeading.value?.title.value.trim() || metadataLabel());
  const sectionTitle = computed(() => pageTitle.value || fallback() || '');
  const pageSummary = computed(() => (desktop.value ? activeHeading.value?.summary : undefined));
  const pageBack = computed(() => (desktop.value ? undefined : activeHeading.value?.back?.value));
  provide(shellPageBack, pageBack);
  provide(shellPageLabel, sectionTitle);
  provide(shellPageSummary, pageSummary);
  watch(
    [() => route.path, pageTitle],
    ([path, label], _previous, cleanup) => {
      if (label) cleanup(publishShellPageTitle(path, label));
    },
    { immediate: true },
  );
  return { sectionTitle, pageSummary, pageBack };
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
      const introduction = current.name === 'platform';
      const publicPage =
        introduction ||
        current.name === 'catalog' ||
        current.name === 'plans' ||
        (current.name === 'plan-detail' && (plan === undefined || Boolean(plan.name)));
      const shellTitle = shellPages.value
        .filter((page) => page.path === current.path)
        .at(-1)?.label;
      const pageTitle = introduction
        ? t('platform.title')
        : current.name === 'catalog'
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
      const description = introduction
        ? t('platform.description')
        : plan?.name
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
      metadata('og:locale', LOCALE_TAGS[locale].replace('-', '_'), true);
      canonical(url);
    },
    { immediate: true },
  );
}
