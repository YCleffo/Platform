<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import { ApiError } from '@/shared/api/errors';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import ActivityProgressPanel from '../ActivityProgressPanel.vue';
import { workspaceApi, type WorkspaceDashboardResponse } from '@/shared/api/workspaceApi';
import {
  parentApi,
  type ParentActivityResult,
  type ParentHome,
  type ParentHomework,
  type ParentLesson,
  type ParentProgress,
  type ParentUpcomingAssessment,
} from './api';
import { useParentWorkspace } from './workspace';
import { useParentResource } from './resources';
import ParentLessonList from './ParentLessonList.vue';
import ParentHomeworkList from './ParentHomeworkList.vue';
import UniversalMessenger from '@/modules/chat/UniversalMessenger.vue';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import ParentAnalyticsPanel from './ParentAnalyticsPanel.vue';
const workspace = useParentWorkspace();
const route = useRoute();
const { t, locale } = useEducationI18n();
const section = computed(() => String(route.meta.parentSection ?? 'home'));
const offset = ref(0);
const today = new Intl.DateTimeFormat('en-CA', {
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  timeZone: workspace.context?.timezone ?? 'UTC',
}).format(new Date());
const year = Number(today.slice(0, 4)),
  month = Number(today.slice(5, 7));
const from = ref(section.value === 'schedule' ? today : `${today.slice(0, 7)}-01`);
const to = ref(
  section.value === 'schedule'
    ? new Date(Date.parse(`${today}T12:00:00Z`) + 6 * 86400000).toISOString().slice(0, 10)
    : new Date(Date.UTC(year, month, 0, 12)).toISOString().slice(0, 10),
);
const invalidPeriod = computed(
  () =>
    !from.value ||
    !to.value ||
    from.value > to.value ||
    Date.parse(to.value) - Date.parse(from.value) > 30 * 86400000,
);
const timezone = computed(() => workspace.context?.timezone ?? 'UTC');
watch(
  () => workspace.selectedKey,
  () => {
    offset.value = 0;
  },
);
interface SectionData {
  home?: ParentHome;
  dashboard?: WorkspaceDashboardResponse | null;
  lessons?: ParentLesson[];
  homework?: ParentHomework[];
  progress?: ParentProgress;
  nextOffset?: number | null;
}
const { data, error, loading, refresh } = useParentResource<SectionData>(
  async (child, signal) => {
    switch (section.value) {
      case 'schedule': {
        if (invalidPeriod.value) throw new ApiError(422, 'invalid_period', 'Invalid period');
        const schedule = await parentApi.schedule(child, from.value, to.value, signal);
        return { lessons: schedule.items };
      }
      case 'diary': {
        const page = await parentApi.diary(child, offset.value, signal, from.value, to.value);
        return { lessons: page.items, nextOffset: page.nextOffset };
      }
      case 'homework': {
        const page = await parentApi.homework(child, offset.value, signal);
        return { homework: page.items, nextOffset: page.nextOffset };
      }
      case 'progress':
        return { progress: await parentApi.progress(child, signal, from.value, to.value) };
      case 'notifications':
      case 'messages':
        return {};
      default: {
        const [home, dashboard] = await Promise.all([
          parentApi.home(child, signal),
          workspaceApi
            .getDashboard(child.organizationId, { studentId: child.id, signal })
            .catch(() => null),
        ]);
        return { home, dashboard };
      }
    }
  },
  [section, offset],
);

const dashboardOverview = computed(() => {
  const widget = data.value?.dashboard?.widgets.find((w) => w.id === 'education.overview') as
    | {
        data?: {
          upcomingAssessments?: ParentUpcomingAssessment[];
          activityResults?: ParentActivityResult[];
        };
      }
    | undefined;
  return widget?.data ?? {};
});

const upcomingAssessments = computed<ParentUpcomingAssessment[]>(
  () => dashboardOverview.value.upcomingAssessments ?? data.value?.home?.upcomingAssessments ?? [],
);

const homeActivityResults = computed<ParentActivityResult[]>(
  () => dashboardOverview.value.activityResults ?? data.value?.home?.activityResults ?? [],
);

const dashboardRecentNotifications = computed<
  { id: string; title: string; body?: string | null; createdAt: string }[]
>(() => {
  const widget = data.value?.dashboard?.widgets.find((w) => w.id === 'notifications.unread') as
    | {
        data?: { items?: { id: string; title: string; body?: string | null; createdAt: string }[] };
      }
    | undefined;
  return widget?.data?.items ?? [];
});
function childSection(path: string) {
  const child = workspace.child;
  return { path, query: child ? { child: child.id, organization: child.organizationId } : {} };
}
const when = (value: string) =>
  new Intl.DateTimeFormat(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: timezone.value,
  }).format(new Date(value));
</script>
<template>
  <AppPage class="edu-parent-section">
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t(`education.parent${section}`)"
        :heading-level="2"
      >
        <template
          v-if="section !== 'notifications'"
          #actions
        >
          <AppIconButton
            :label="t('education.refresh')"
            :disabled="loading"
            @click="refresh"
          >
            <AppIcon
              name="restart"
              :size="18"
            />
          </AppIconButton>
        </template>
      </AppPageHeader>
    </template>
    <NotificationsCenterView
      v-if="section === 'notifications' && workspace.child && workspace.context"
      :key="`${workspace.selectedKey}:${workspace.revision}`"
      :organization-id="workspace.child.organizationId"
      :person-id="workspace.context.personId"
      :timezone="timezone"
      :parent-student-id="workspace.child.id"
      @access-denied="workspace.denyChild()"
    />
    <AppPageSection v-if="['schedule', 'diary', 'progress'].includes(section)">
      <form
        class="edu-form"
        @submit.prevent="
          offset = 0;
          refresh();
        "
      >
        <div class="edu-form-actions">
          <AppDateRangeField
            id="parent-schedule"
            v-model:from="from"
            v-model:to="to"
            :from-label="t('education.periodFrom')"
            :to-label="t('education.periodTo')"
            :error="invalidPeriod ? t('education.parentPeriodHint') : undefined"
            required
          />
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="invalidPeriod || loading"
            variant="soft"
          >
            {{ t('education.apply') }}
          </AppButton>
        </div>
      </form>
    </AppPageSection>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data && !loading && !error">
      <template v-if="data.home">
        <ParentAnalyticsPanel
          :attendance="data.home.attendance"
          :results="data.home.results"
          :homework="data.home.homework"
          :timezone="timezone"
        />
        <div class="edu-parent-grid">
          <AppPageSection :title="t('education.nextLesson')">
            <ParentLessonList
              :items="data.home.nextLesson ? [data.home.nextLesson] : []"
              :timezone="timezone"
            />
          </AppPageSection>
          <AppPageSection :title="t('education.attendanceHistory')">
            <AppMetadataList
              :columns="3"
              :items="[
                {
                  key: 'present',
                  label: t('education.present'),
                  value: data.home.attendance.present,
                },
                {
                  key: 'absent',
                  label: t('education.absentStatus'),
                  value: data.home.attendance.absent,
                },
                {
                  key: 'total',
                  label: t('education.totalLessons'),
                  value: data.home.attendance.total,
                },
              ]"
            />
          </AppPageSection>
        </div>
        <AppPageSection :title="t('education.resultsHistory')">
          <template #actions>
            <RouterLink
              :to="childSection('/parent/diary')"
              class="edu-link"
            >
              {{ t('education.parentdiary') }}
            </RouterLink>
          </template>
          <ParentLessonList
            :items="data.home.results"
            :timezone="timezone"
            diary
          />
        </AppPageSection>
        <AppPageSection :title="t('education.parentDeadlines')">
          <template #actions>
            <RouterLink
              :to="childSection('/parent/homework')"
              class="edu-link"
            >
              {{ t('education.homework') }}
            </RouterLink>
          </template>
          <ParentHomeworkList
            :items="data.home.homework"
            :timezone="timezone"
            compact
          />
        </AppPageSection>
        <div class="edu-parent-grid">
          <AppPageSection :title="t('education.parentUpcomingAssessments')">
            <EducationState
              v-if="!upcomingAssessments.length"
              :empty="t('education.parentNoUpcomingAssessments')"
            />
            <ul
              v-else
              class="edu-list"
            >
              <li
                v-for="item in upcomingAssessments"
                :key="item.id"
                class="edu-list__item"
              >
                <div>
                  <strong>{{ item.title }}</strong>
                  <p class="edu-subtle">
                    {{ t('education.homeworkDue') }}:
                    {{ item.dueAt ? when(item.dueAt) : t('education.homeworkNoDue') }}
                  </p>
                </div>
                <EducationStatusBadge variant="neutral">{{ item.pluginCode }}</EducationStatusBadge>
              </li>
            </ul>
          </AppPageSection>
          <AppPageSection :title="t('education.parentActivityResults')">
            <EducationState
              v-if="!homeActivityResults.length"
              :empty="t('education.parentNoActivityResults')"
            />
            <ul
              v-else
              class="edu-list"
            >
              <li
                v-for="res in homeActivityResults"
                :key="res.id ?? res.activityName"
                class="edu-list__item"
              >
                <div>
                  <strong>{{ res.activityName }}</strong>
                  <p
                    v-if="res.finishedAt"
                    class="edu-subtle"
                  >
                    {{ when(res.finishedAt) }}
                  </p>
                </div>
                <EducationStatusBadge variant="primary">
                  <template v-if="res.accuracy != null">{{ Math.round(res.accuracy) }}%</template>
                  <template v-else-if="res.rawScore != null && res.maxScore != null">
                    {{ res.rawScore }} / {{ res.maxScore }}
                  </template>
                  <template v-else>{{ res.status ?? 'finished' }}</template>
                </EducationStatusBadge>
              </li>
            </ul>
          </AppPageSection>
        </div>
        <AppPageSection :title="t('education.notifications')">
          <p>{{ t('education.parentUnread', { count: data.home.unreadCount }) }}</p>
          <ul
            v-if="dashboardRecentNotifications.length"
            class="edu-list"
          >
            <li
              v-for="n in dashboardRecentNotifications.slice(0, 3)"
              :key="n.id"
              class="edu-list__item"
            >
              <div>
                <strong>{{ n.title }}</strong>
                <p class="edu-subtle">{{ when(n.createdAt) }}</p>
              </div>
            </li>
          </ul>
          <RouterLink
            :to="childSection('/parent/notifications')"
            class="edu-link"
          >
            {{ t('education.parentnotifications') }}
          </RouterLink>
        </AppPageSection>
      </template>
      <ParentLessonList
        v-if="data.lessons"
        :items="data.lessons"
        :timezone="timezone"
        :diary="section === 'diary'"
      />
      <template v-if="data.homework">
        <p class="edu-subtle">{{ t('education.parentHomeworkHint') }}</p>
        <ParentHomeworkList
          :items="data.homework"
          :timezone="timezone"
        />
      </template>
      <template v-if="data.progress">
        <ParentAnalyticsPanel
          :attendance="data.progress.attendance"
          :results="[]"
          :homework="[]"
          :timezone="timezone"
          hide-debts
        />
        <AppPageSection :title="t('education.programs')">
          <EducationState
            v-if="!data.progress.programs.length"
            :empty="t('education.noAssignedPrograms')"
          />
          <div
            v-for="program in data.progress.programs"
            :key="program.assignmentId"
            class="edu-module"
          >
            <strong>{{ program.name }}</strong>
            <div class="edu-progress">
              <progress
                :value="program.completedLessons"
                :max="program.totalLessons || 1"
                :aria-label="program.name"
              ></progress>
              <span>
                {{ program.completedLessons }} / {{ program.totalLessons }} · {{ program.percent }}%
              </span>
            </div>
            <ul class="edu-list">
              <li
                v-for="module in program.modules"
                :key="module.id ?? module.name"
              >
                <strong>{{ module.name }}</strong>
                <p class="edu-subtle">
                  {{ module.completedLessons }} / {{ module.totalLessons }} · {{ module.percent }}%
                </p>
              </li>
            </ul>
          </div>
        </AppPageSection>
        <div class="edu-parent-grid">
          <AppPageSection :title="t('education.attendanceHistory')">
            <p>{{ t('education.presentCount', { count: data.progress.attendance.present }) }}</p>
            <p>{{ t('education.absentCount', { count: data.progress.attendance.absent }) }}</p>
          </AppPageSection>
          <AppPageSection :title="t('education.homework')">
            <p>{{ t('education.parentHomeworkTotal', { count: data.progress.homework.total }) }}</p>
            <p>
              {{
                t('education.parentHomeworkSubmitted', { count: data.progress.homework.submitted })
              }}
            </p>
            <p>
              {{
                t('education.parentHomeworkReviewed', { count: data.progress.homework.reviewed })
              }}
            </p>
            <p>
              {{
                t('education.parentHomeworkReturned', { count: data.progress.homework.returned })
              }}
            </p>
          </AppPageSection>
        </div>
        <ActivityProgressPanel
          :progress="data.progress.activityProgress"
          show-achievements
        />
        <AppPageSection :title="t('education.parentActivityResults')">
          <EducationState
            v-if="!data.progress.activities.length"
            :empty="t('education.parentNoActivityResults')"
          />
          <ul
            v-else
            class="edu-list"
          >
            <li
              v-for="act in data.progress.activities"
              :key="act.id ?? act.activityName"
              class="edu-list__item"
            >
              <div>
                <strong>{{ act.activityName }}</strong>
                <p
                  v-if="act.finishedAt"
                  class="edu-subtle"
                >
                  {{ when(act.finishedAt) }}
                </p>
              </div>
              <div class="edu-form-actions">
                <EducationStatusBadge
                  v-if="act.rawScore != null && act.maxScore != null"
                  variant="primary"
                >
                  {{ t('education.parentScore') }}: {{ act.rawScore }} / {{ act.maxScore }}
                </EducationStatusBadge>
                <EducationStatusBadge
                  v-if="act.accuracy != null"
                  variant="primary"
                >
                  {{ Math.round(act.accuracy) }}%
                </EducationStatusBadge>
                <EducationStatusBadge
                  v-if="act.passed !== undefined && act.passed !== null"
                  :variant="act.passed ? 'success' : 'danger'"
                >
                  {{ t(act.passed ? 'education.parentPassed' : 'education.parentNotPassed') }}
                </EducationStatusBadge>
              </div>
            </li>
          </ul>
        </AppPageSection>
      </template>
      <template v-if="section === 'messages'">
        <UniversalMessenger
          v-if="workspace.child && workspace.context"
          :key="`${workspace.child.organizationId}:${workspace.child.id}`"
          :organization-id="workspace.child.organizationId"
          :current-person-id="workspace.context.personId"
          context-type="student"
          :context-id="workspace.child.id"
          :timezone="workspace.context.timezone"
          :initial-room-id="typeof route.query.thread === 'string' ? route.query.thread : ''"
        />
      </template>
      <AppPagination
        :label="t(`education.parent${section}`)"
        :offset="offset"
        :limit="50"
        :has-more="data.nextOffset != null"
        @prev="offset = Math.max(0, offset - 50)"
        @next="offset = data.nextOffset ?? 0"
      />
    </template>
  </AppPage>
</template>
