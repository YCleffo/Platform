<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useEducationI18n } from '../i18n';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { applyContextLocale } from '@/shared/i18n';
import type { EducationContext } from '../educationTypes';
import { educationApi } from '../api';
import { scopeEducationCache } from '../cache';
import { studentSession } from './session';
import EducationPortalLayout from '../EducationPortalLayout.vue';
import type { MenuGroup } from '@/app/layouts/appNavigationLinks';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import {
  Home,
  Calendar,
  ClipboardList,
  Play,
  Star,
  FileText,
  LayoutGrid,
  CircleCheck,
  Bell,
  Message,
  TransferHorizontal,
} from '@/shared/ui/icons';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';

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
  {
    label: t('education.parentschedule'),
    routeName: 'education-student-schedule',
    icon: ClipboardList,
  },
  { label: t('education.activities'), routeName: 'education-student-activities', icon: Play },
  { label: t('education.achievements'), routeName: 'education-student-achievements', icon: Star },
  { label: t('education.documents'), routeName: 'education-student-documents', icon: FileText },
]);
const groups = computed<MenuGroup[]>(() => [
  {
    key: 'student-shortcuts',
    title: t('education.studentCabinet'),
    links: [
      ...(current.value
        ? [
            ...shortcuts.value,
            {
              label: t('education.notifications'),
              routeName: 'education-student-notifications',
              icon: Bell,
            },
          ]
        : []),
      {
        label: t('education.changeContext'),
        routeName: 'education-contexts',
        icon: TransferHorizontal,
      },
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
  <EducationPortalLayout
    main-id="education-main"
    :items="current ? navigation : []"
    :active-route="activeSection"
    :groups="groups"
    :tabs="current ? studentTabItems : []"
    :label="t('education.studentCabinet')"
    :identity="
      current
        ? [data?.displayName, studentOrganizations.length === 1 ? current.name : null]
            .filter(Boolean)
            .join(' · ')
        : null
    "
    :shortcuts="current ? shortcutTabItems : []"
    :loading="loading"
    :error="error"
    :selector="
      current && studentOrganizations.length > 1
        ? {
            id: 'education-student-organization',
            value: current.id,
            label: t('education.organization'),
            options: studentOrganizations.map((org) => ({ value: org.id, label: org.name })),
          }
        : undefined
    "
    @select="selectedOrganization = $event"
    @retry="refresh"
  >
    <template #header-actions>
      <AppIconButton
        v-if="current"
        :label="t('education.notifications')"
        :to="{ name: 'education-student-notifications' }"
        :aria-current="activeSection === 'education-student-notifications' ? 'page' : undefined"
      >
        <Bell
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>
    <template v-if="current">
      <RouterView :key="current.id" />
    </template>
    <template v-else-if="!loading && !error">
      <AppContentState :empty="t('education.noStudentOrganization')" />
      <div class="app-inline-actions">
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
      </div>
    </template>
  </EducationPortalLayout>
</template>
