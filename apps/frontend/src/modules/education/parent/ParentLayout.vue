<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon, TransferHorizontal } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import { parentChildKey, useParentWorkspace } from './workspace';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import '../education.css';
import './parent.css';
const workspace = useParentWorkspace();
const operations = useOperationsCenter();
watch(
  () => workspace.child?.organizationId ?? null,
  (orgId) => {
    operations.setOrganizationId(orgId);
  },
  { immediate: true },
);
const auth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();
const { t, locale } = useEducationI18n();
const { isDark, toggleTheme } = useTheme();
const tabs = [
  'home',
  'schedule',
  'diary',
  'homework',
  'progress',
  'messages',
  'notifications',
] as const;
const navigation = ref<HTMLElement | null>(null);
const activeSection = computed(() => route.meta.parentSection);
function alignNavigation(): void {
  const nav = navigation.value;
  if (!nav || nav.scrollWidth <= nav.clientWidth) return;
  const current = nav.querySelector('[aria-current="page"]');
  if (!current) return;
  const viewport = nav.getBoundingClientRect();
  const link = current.getBoundingClientRect();
  if (link.left < viewport.left) nav.scrollLeft += link.left - viewport.left;
  else if (link.right > viewport.right) nav.scrollLeft += link.right - viewport.right;
}
watch([activeSection, locale], alignNavigation, { flush: 'post' });
watch(
  navigation,
  (nav, _, onCleanup) => {
    if (!nav) return;
    alignNavigation();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(alignNavigation);
    observer.observe(nav);
    onCleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
const choices = computed(
  () =>
    workspace.context?.children.map((child) => ({
      value: parentChildKey(child),
      label: `${child.name} · ${child.organizationName}`,
    })) ?? [],
);
watch(
  [() => workspace.context, () => route.query.child, () => route.query.organization],
  () => {
    const child = typeof route.query.child === 'string' ? route.query.child : '';
    const organization =
      typeof route.query.organization === 'string' ? route.query.organization : '';
    if (child && organization && workspace.context) {
      const key = `${organization}:${child}`;
      if (workspace.context.children.some((item) => parentChildKey(item) === key))
        workspace.chooseChild(key);
      else workspace.clearSelection();
    }
  },
  { immediate: true, flush: 'sync' },
);
function refreshContext(): void {
  const child = typeof route.query.child === 'string' ? route.query.child : '';
  const organization = typeof route.query.organization === 'string' ? route.query.organization : '';
  void workspace.loadContext(child && organization ? `${organization}:${child}` : undefined);
}
function chooseChild(value: string): void {
  const child = workspace.context?.children.find((item) => parentChildKey(item) === value);
  if (!child) return;
  workspace.chooseChild(value);
  void router.push({
    path: route.path,
    query: { ...route.query, child: child.id, organization: child.organizationId },
  });
}
watch(
  () => auth.isAuthenticated,
  (value) => {
    if (!value)
      void router.replace({ name: 'education-login', query: { redirect: route.fullPath } });
  },
);
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  refreshContext();
  timer = setInterval(() => {
    if (!document.hidden) refreshContext();
  }, 60000);
});
onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
  workspace.reset();
});
</script>
<template>
  <div class="education-shell education-parent">
    <a
      class="edu-skip"
      href="#parent-main"
    >
      {{ t('education.skipToContent') }}
    </a>
    <header class="edu-parent-topbar">
      <RouterLink
        to="/parent/home"
        class="edu-sidebar__brand"
      >
        {{ $t('app.name') }}
        <strong>{{ $t('moduleNames.education') }}</strong>
      </RouterLink>
      <div class="edu-form-actions">
        <WorkspaceShellControls
          show-notifications
          :show-search-link="true"
          :show-back="true"
          :show-command-palette="false"
          :show-operations="false"
          compact
        />
        <AppIconButton
          :label="t('education.changeContext')"
          to="/education/contexts"
        >
          <TransferHorizontal
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
        <button
          v-tooltip="true"
          :aria-label="t(isDark ? 'education.lightTheme' : 'education.darkTheme')"
          type="button"
          class="edu-link"
          @click="toggleTheme()"
        >
          <AppIcon
            :name="isDark ? 'sun' : 'moon'"
            :size="18"
          />
        </button>
        <button
          type="button"
          class="edu-link"
          lang="ru"
          aria-label="RU — Русский"
          :aria-pressed="locale === 'ru'"
          @click="setLocale('ru')"
        >
          RU
        </button>
        <button
          type="button"
          class="edu-link"
          lang="en"
          aria-label="EN — English"
          :aria-pressed="locale === 'en'"
          @click="setLocale('en')"
        >
          EN
        </button>
        <AppButton
          :label="t('education.signOut')"
          type="button"
          @click="auth.logout()"
          variant="soft"
          tooltip
        >
          <AppIcon
            name="logout"
            :size="18"
          />
        </AppButton>
      </div>
    </header>
    <main
      id="parent-main"
      class="edu-main"
      tabindex="-1"
      data-route-focus
    >
      <header class="edu-page-title">
        <div>
          <h1>{{ t('education.parentCabinet') }}</h1>
          <p class="edu-subtle">{{ workspace.context?.displayName }}</p>
        </div>
        <RouterLink
          to="/parent/activate"
          class="edu-link"
        >
          {{ t('education.activateParentInvitation') }}
        </RouterLink>
      </header>
      <EducationState
        :loading="workspace.loading"
        :error="workspace.error"
        @retry="refreshContext"
      />
      <template v-if="workspace.context">
        <AppCard
          v-if="workspace.context.notices?.length"
          :aria-label="t('education.familyHistory')"
          as="aside"
        >
          <details>
            <summary>{{ t('education.parentAccessNotices') }}</summary>
            <ul class="edu-list">
              <li
                v-for="notice in workspace.context.notices"
                :key="notice.id"
              >
                {{ t(`education.parentNotice_${notice.kind}`) }}
              </li>
            </ul>
          </details>
        </AppCard>
        <AppDropdown
          v-if="choices.length"
          id="education-parent-child"
          class="edu-parent-child"
          :model-value="workspace.selectedKey"
          :options="choices"
          :label="t('education.selectedChild')"
          @update:model-value="(value) => chooseChild(String(value))"
        />
        <template v-if="workspace.child">
          <p class="edu-subtle">
            {{ workspace.child.organizationName }}
            <span v-if="workspace.child.groups.length">
              · {{ workspace.child.groups.map((group) => group.name).join(', ') }}
            </span>
          </p>
          <nav
            ref="navigation"
            class="edu-parent-nav"
            :aria-label="t('education.parentCabinet')"
          >
            <AppButton
              v-for="tab in tabs"
              :key="tab"
              :to="{
                path: `/parent/${tab}`,
                query: { child: workspace.child.id, organization: workspace.child.organizationId },
              }"
              :variant="activeSection === tab ? 'soft' : 'ghost'"
              :aria-current="activeSection === tab ? 'page' : undefined"
              size="l"
            >
              {{ t(`education.parent${tab}`) }}
            </AppButton>
          </nav>
          <RouterView :key="`${workspace.revision}:${workspace.selectedKey}:${route.path}`" />
        </template>
        <EducationState
          v-else
          :empty="
            t(choices.length ? 'education.parentChildUnavailable' : 'education.noParentChildren')
          "
        />
      </template>
    </main>
  </div>
</template>
