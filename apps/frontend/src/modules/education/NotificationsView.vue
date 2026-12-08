<script setup lang="ts">
import { computed } from 'vue';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useHomeworkResource } from './homework/resources';
import { studentSession } from './student/session';
import { useEducationI18n } from './i18n';
import { useEducationError } from './resources';

const props = defineProps<{ attention?: boolean; student?: boolean }>();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const issue = useEducationError();
const organizationId = computed(() =>
  props.student ? studentSession.organizationId : workspace.organizationId,
);
const personId = computed(() =>
  props.student ? studentSession.personId : workspace.context?.personId,
);
const timezone = computed(() =>
  props.student ? studentSession.timezone : (workspace.header?.timezone ?? 'UTC'),
);
const { data, loading, error, refresh } = useHomeworkResource(
  () => (props.attention ? organizationId.value : ''),
  (org, signal) => educationApi.attention(org, signal),
);
</script>

<template>
  <AppCollectionPage
    v-if="attention || !organizationId || !personId"
    :title="t(attention ? 'education.attention' : 'education.notifications')"
    :loading="attention && loading"
    :error="attention && error ? issue(error) : null"
    :empty="attention && data && !data.items.length ? t('education.noNotifications') : null"
    :show-pagination="false"
    :heading-level="student ? 2 : 1"
    :access-denied="!attention && (!organizationId || !personId)"
    :access-denied-message="t('workspace.notificationsNoScope')"
    @retry="refresh"
  >
    <template #header-actions>
      <RouterLink
        :to="student ? '/student/home' : '/today'"
        class="edu-link"
      >
        {{ t('education.today') }}
      </RouterLink>
    </template>
    <template v-if="attention">
      <ul class="edu-list">
        <li
          v-for="item in data?.items ?? []"
          :key="item.id"
        >
          <RouterLink
            :to="`/lessons/${item.id}/participants`"
            class="edu-list__item"
          >
            <strong>{{ item.title }}</strong>
            <span>{{ t('education.absent', { count: item.absentCount }) }}</span>
          </RouterLink>
        </li>
      </ul>
    </template>
  </AppCollectionPage>
  <AppPage v-else>
    <NotificationsCenterView
      :organization-id="organizationId"
      :person-id="personId"
      education
      :student="student"
      :timezone="timezone"
      :heading-level="student ? 2 : 1"
      :back-to="student ? '/student/home' : '/today'"
      :back-label="t('education.today')"
    />
  </AppPage>
</template>
