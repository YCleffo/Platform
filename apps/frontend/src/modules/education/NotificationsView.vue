<script setup lang="ts">
import { computed } from 'vue';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useHomeworkResource } from './homework/resources';
import { studentSession } from './student/session';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';

const props = defineProps<{ attention?: boolean; student?: boolean }>();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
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
  <section>
    <header class="edu-page-title">
      <h1>{{ t(attention ? 'education.attention' : 'education.notifications') }}</h1>
      <RouterLink
        :to="student ? '/student/home' : '/today'"
        class="edu-link"
      >
        {{ t('education.today') }}
      </RouterLink>
    </header>
    <template v-if="attention">
      <EducationState
        :loading="loading"
        :error="error"
        :empty="data && !data.items.length ? t('education.noNotifications') : undefined"
        @retry="refresh"
      />
      <ul
        v-if="data"
        class="edu-list"
      >
        <li
          v-for="item in data.items"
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
    <NotificationsCenterView
      v-else-if="organizationId && personId"
      :organization-id="organizationId"
      :person-id="personId"
      education
      :student="student"
      :timezone="timezone"
    />
  </section>
</template>
