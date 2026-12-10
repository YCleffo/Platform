<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useEducationI18n } from '../i18n';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { applyContextLocale } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import type { EducationContext } from '../api';
import { educationApi } from '../api';
import { scopeEducationCache } from '../cache';
import { studentSession } from './session';
import EducationState from '../EducationState.vue';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import AppShellPreferences from '@/app/layouts/AppShellPreferences.vue';
import type { MenuGroup } from '@/app/layouts/appNavigationLinks';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import {
  Home,
  Calendar,
  LayoutGrid,
  CircleCheck,
  Bell,
  Message,
  LogOut,
  TransferHorizontal,
} from '@/shared/ui/icons';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import '../education.css';

const { t } = useEducationI18n();
const route = useRoute();
const auth = useAdminAuthStore();
const operations = useOperationsCenter();
const activeSection = computed(() => activeNavigationRoute(route, 'studentNavigation'));
const navigation = computed(() => [
  { label: t('education.studentHome'), icon: Home, routeName: 'education-student-home' },
  { label: t('education.myDiary'), icon: Calendar, routeName: 'education-student-diary' },
  { label: t('education.myHomework'), icon: LayoutGrid, routeName: 'education-student-homework' },
  { label: t('education.messages'), icon: Message, routeName: 'education-student-messages' },
  { label: t('education.myProgress'), icon: CircleCheck, routeName: 'education-student-progress' },
]);
const shortcuts = computed(() => [
  { label: t('education.parentschedule'), routeName: 'education-student-schedule' },
  { label: t('education.activities'), routeName: 'education-student-activities' },
  { label: t('education.achievements'), routeName: 'education-student-achievements' },
  { label: t('education.documents'), routeName: 'education-student-documents' },
]);
const groups = computed<MenuGroup[]>(() => [
  {
    key: 'student-shortcuts',
    title: t('education.studentCabinet'),
    links: [
      ...shortcuts.value.map((item) => ({ ...item, icon: LayoutGrid })),
      {
        label: t('education.notifications'),
        routeName: 'education-student-notifications',
        icon: Bell,
      },
      {
        label: t('education.changeContext'),
        routeName: 'education-contexts',
        icon: TransferHorizontal,
      },
      { label: t('education.profile'), routeName: 'admin-profile', icon: CircleCheck },
    ],
  },
]);
const shortcutTabItems = computed<AppTabItem[]>(() =>
  shortcuts.value.map((item) => ({
    value: item.routeName,
    label: item.label,
    to: { name: item.routeName },
  })),
);
const studentTabItems = computed<AppTabItem[]>(() => [
  ...navigation.value.map((item) => ({
    value: item.routeName,
    label: item.label,
    to: { name: item.routeName },
  })),
  ...shortcutTabItems.value,
]);
const data = shallowRef<EducationContext | null>(null),
  loading = ref(false),
  error = shallowRef<unknown>(null);
const selectedOrganization = ref('');
let controller: AbortController | null = null;
async function refresh(): Promise<void> {
  controller?.abort();
  const request = new AbortController();
  controller = request;
  const epoch = coreAdminSession.epoch();
  data.value = null;
  error.value = null;
  loading.value = !!coreAdminSession.accessToken();
  if (!coreAdminSession.accessToken()) return;
  try {
    const context = await educationApi.context(request.signal);
    if (!request.signal.aborted && epoch === coreAdminSession.epoch()) {
      data.value = context;
      applyContextLocale(context.locale);
    }
  } catch (failure) {
    if (!request.signal.aborted && epoch === coreAdminSession.epoch()) error.value = failure;
  } finally {
    if (!request.signal.aborted && epoch === coreAdminSession.epoch()) loading.value = false;
  }
}
watch(
  coreAdminSessionEpoch,
  () => {
    studentSession.organizationId = '';
    studentSession.displayName = null;
    studentSession.timezone = 'UTC';
    studentSession.personId = '';
    selectedOrganization.value = '';
    void refresh();
  },
  { immediate: true, flush: 'sync' },
);
onScopeDispose(() => {
  controller?.abort();
  studentSession.organizationId = '';
  studentSession.displayName = null;
  studentSession.timezone = 'UTC';
  studentSession.personId = '';
});
const studentOrganizations = computed(() =>
  (data.value?.organizations ?? []).filter((org) => org.student),
);
const current = computed(
  () =>
    studentOrganizations.value.find((org) => org.id === selectedOrganization.value) ??
    studentOrganizations.value[0] ??
    null,
);
watch(
  [data, current],
  ([context, org]) => {
    studentSession.displayName = context?.displayName ?? null;
    studentSession.timezone = context?.timezone ?? 'UTC';
    studentSession.personId = context?.personId ?? '';
    if (org) scopeEducationCache(org.id);
    studentSession.organizationId = org?.id ?? '';
    operations.setOrganizationId(org?.id ?? null);
  },
  { immediate: true, flush: 'sync' },
);
</script>
<template>
  <AppWorkspaceShell
    class="education-shell edu-student"
    main-id="education-main"
    :items="current ? navigation : []"
    :active-route="activeSection"
    :groups="groups"
    wrap-actions
  >
    <template #header-context="{ desktop }">
      <div
        v-if="desktop && current"
        class="edu-student-tabs"
      >
        <AppTabs
          :model-value="activeSection"
          :items="studentTabItems"
          :label="t('education.studentCabinet')"
          size="s"
        />
      </div>
    </template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-search-link="true"
        :show-command-palette="false"
        :show-operations="false"
        compact
      />
      <AppIconButton
        :label="t('education.notifications')"
        :to="{ name: 'education-student-notifications' }"
        :aria-current="activeSection === 'education-student-notifications' ? 'page' : undefined"
      >
        <Bell
          :size="18"
          aria-hidden="true"
        />
      </AppIconButton>
      <template v-if="desktop">
        <AppIconButton
          :label="t('education.changeContext')"
          to="/education/contexts"
        >
          <TransferHorizontal
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
        <AppShellPreferences />
        <AppIconButton
          :label="t('education.signOut')"
          data-testid="logout"
          @click="auth.logout()"
        >
          <LogOut
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
        <RouterLink
          to="/admin/profile"
          class="edu-link"
        >
          {{ t('education.profile') }}
        </RouterLink>
      </template>
    </template>
    <template #menu-footer="{ close }">
      <AppButton
        block
        variant="secondary"
        leading-icon="logout"
        @click="
          close();
          auth.logout();
        "
      >
        {{ t('education.signOut') }}
      </AppButton>
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="current">
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.studentCabinet')"
      >
        <template #meta>
          <p class="edu-subtle">
            {{ data?.displayName ?? '' }}
            <template v-if="studentOrganizations.length === 1">· {{ current.name }}</template>
          </p>
        </template>
      </AppPageHeader>
      <AppDropdown
        v-if="studentOrganizations.length > 1"
        id="education-student-organization"
        :model-value="current.id"
        :options="studentOrganizations.map((org) => ({ value: org.id, label: org.name }))"
        :label="t('education.organization')"
        @update:model-value="(value) => (selectedOrganization = String(value))"
      />
      <AppTabs
        class="edu-student-shortcuts"
        :model-value="activeSection"
        :items="shortcutTabItems"
        :label="t('education.studentCabinet')"
        size="s"
      />
      <RouterView :key="current.id" />
    </template>
    <template v-else-if="!loading && !error">
      <EducationState :empty="t('education.noStudentOrganization')" />
      <p>
        <AppButton
          to="/education/student-activate"
          variant="soft"
        >
          {{ t('education.activateStudentAccount') }}
        </AppButton>
        <AppButton
          variant="secondary"
          data-testid="logout"
          @click="auth.logout()"
        >
          {{ t('education.signOut') }}
        </AppButton>
      </p>
    </template>
  </AppWorkspaceShell>
</template>
<style scoped>
.edu-student-tabs {
  min-inline-size: 0;
  max-inline-size: 100%;
}
.edu-student-shortcuts {
  margin-block: var(--space-12);
}
@media (min-width: 768px) {
  .edu-student-shortcuts {
    display: none;
  }
}
</style>
