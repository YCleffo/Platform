<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { linkedOrganization, switchLinkedOrganization } from '@/modules/workspace/workspaceLinks';
import { useEducationI18n } from '../i18n';
import { activityCatalogLink, useEducationNavigation } from '../secondaryNavigation';
import { provideStudentActivityCatalog } from '../activityCatalog';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { usePlatformSession } from '@/core/auth/platformSession';
import { applyContextLocale } from '@/shared/i18n';
import type { EducationContext } from '../educationTypes';
import { educationApi } from '../api';
import { scopeEducationCache } from '../cache';
import { clearStudentSession, studentSession } from './session';
import EducationPortalLayout from '../EducationPortalLayout.vue';
import type { MenuGroup } from '@/app/layouts/appNavigationLinks';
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
const { canOpen } = useEducationNavigation(provideStudentActivityCatalog());
const route = useRoute();
const router = useRouter();
const requestedOrganization = computed(() => linkedOrganization(route));
const session = usePlatformSession();
const operations = useOperationsCenter();
const activeSection = computed(() => activeNavigationRoute(route, 'studentNavigation'));
const navigation = computed(() =>
  [
    { label: t('education.studentHome'), icon: Home, routeName: 'education-student-home' },
    { label: t('education.myDiary'), icon: Calendar, routeName: 'education-student-diary' },
    { label: t('education.myHomework'), icon: LayoutGrid, routeName: 'education-student-homework' },
    { label: t('education.messages'), icon: Message, routeName: 'education-student-messages' },
    {
      label: t('education.myProgress'),
      icon: CircleCheck,
      routeName: 'education-student-progress',
    },
  ].filter((item) => canOpen(item.routeName)),
);
const shortcuts = computed(() =>
  [
    {
      label: t('education.parentschedule'),
      routeName: 'education-student-schedule',
      icon: ClipboardList,
    },
    { label: t('education.activities'), routeName: 'education-student-activities', icon: Play },
    {
      label: t(activityCatalogLink.label),
      routeName: activityCatalogLink.route,
      icon: activityCatalogLink.icon,
    },
    { label: t('education.achievements'), routeName: 'education-student-achievements', icon: Star },
    { label: t('education.documents'), routeName: 'education-student-documents', icon: FileText },
    {
      label: t('education.notifications'),
      routeName: 'education-student-notifications',
      icon: Bell,
    },
  ].filter((item) => canOpen(item.routeName)),
);
const groups = computed<MenuGroup[]>(() => [
  {
    key: 'student-shortcuts',
    title: t('education.studentCabinet'),
    links: [
      ...(current.value ? shortcuts.value : []),
      {
        label: t('education.changeContext'),
        routeName: 'education-contexts',
        icon: TransferHorizontal,
      },
    ],
  },
]);
const data = shallowRef<EducationContext | null>(null),
  loading = ref(false),
  error = shallowRef<unknown>(null);
const selectedOrganization = ref('');
function selectOrganization(id: string) {
  if (!switchLinkedOrganization(router, id)) selectedOrganization.value = id;
}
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
    clearStudentSession();
    selectedOrganization.value = operations.organizationId ?? '';
    void refresh();
  },
  { immediate: true, flush: 'sync' },
);
onScopeDispose(() => {
  controller?.abort();
  clearStudentSession();
});
const studentOrganizations = computed(() =>
  (data.value?.organizations ?? []).filter((org) => org.student),
);
const current = computed(() => {
  const requested = requestedOrganization.value;
  const selected = studentOrganizations.value.find(
    (org) => org.id === (requested ?? selectedOrganization.value),
  );
  return selected ?? (requested === undefined ? studentOrganizations.value[0] : null) ?? null;
});
watch(
  [data, current],
  ([context, org]) => {
    studentSession.displayName = context?.displayName ?? null;
    studentSession.timezone = context?.timezone ?? 'UTC';
    studentSession.personId = context?.personId ?? '';
    if (org) {
      selectedOrganization.value = org.id;
      scopeEducationCache(org.id);
    }
    studentSession.organizationId = org?.id ?? '';
    if (context) operations.setOrganizationId(org?.id ?? null);
  },
  { immediate: true, flush: 'sync' },
);
</script>
<template>
  <EducationPortalLayout
    main-id="education-main"
    sidebar-id="student"
    :home="{ name: 'education-student-home' }"
    :items="current ? navigation : []"
    :active-route="activeSection"
    :groups="groups"
    :label="t('education.studentCabinet')"
    :identity="
      current
        ? [personLabel(data?.displayName), studentOrganizations.length === 1 ? current.name : null]
            .filter(Boolean)
            .join(' · ')
        : null
    "
    :context-ready="Boolean(current)"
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
    @select="selectOrganization"
    @retry="refresh"
  >
    <template v-if="current">
      <RouterView :key="current.id" />
    </template>
    <AppContentState
      v-else-if="!loading && !error && requestedOrganization"
      error-kind="access-denied"
    />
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
          @click="session.logout().then(() => $router.replace({ name: 'education-login' }))"
        >
          {{ t('education.signOut') }}
        </AppButton>
      </div>
    </template>
  </EducationPortalLayout>
</template>
