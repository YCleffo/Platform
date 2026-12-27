<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  addCalendarDays,
  calendarWeek,
  monthEnd,
  monthStart,
  zonedDay,
} from '@/shared/formatting/calendar';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import { formatNumber, formatPercent, formatUnit } from '@/shared/formatting/number';
import { actT } from '@/modules/activity/activityI18n';
import UniversalMessenger from '@/modules/chat/UniversalMessenger.vue';
import { chatLocation } from '@/modules/chat/chatLocation';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import { useEducationI18n } from '../i18n';
import { useParentResource } from '../parent/resources';
import { useParentWorkspace } from '../parent/workspace';
import { parentApi, type ParentHomework, type ParentProgress } from '../parent/api';
import type { Page, PortalLesson } from '../educationTypes';
import { studentPortalApi, type ActivityAttemptSummary, type TypingHistory } from '../student/api';
import { studentSession } from '../student/session';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { activityApi } from '../activityApi';
import { useStudentActivityCatalog } from '../activityCatalog';
import type { ActivityProgress } from '../activityTypes';
import EducationLessonList from '../EducationLessonList.vue';
import ActivityProgressPanel from '../ActivityProgressPanel.vue';
import CurriculumProgressList from '../CurriculumProgressList.vue';
import StudentCurriculumProgress from '../StudentCurriculumProgress.vue';
import ParentHomeworkList from '../parent/ParentHomeworkList.vue';
import HomeworkSummary from '../homework/HomeworkSummary.vue';
import LearningAnalytics from './LearningAnalytics.vue';
import ActivityResultList from './ActivityResultList.vue';
import LearningOverview from './LearningOverview.vue';
import LearningCalendar from './LearningCalendar.vue';
import { loadFamilyHome, loadStudentHome, type PortalHome } from './portalHome';
const { stateError } = useEducationFeedback();

interface SectionData {
  home?: PortalHome;
  lessons?: PortalLesson[];
  homework?: ParentHomework[];
  familyProgress?: ParentProgress;
  progress?: ActivityProgress;
  nextOffset?: number | null;
}

const route = useRoute();
const router = useRouter();
// The active layout supplies the authorized family or student context.
const family = route.meta.parentSection ? useParentWorkspace() : null;
const catalog = family ? null : useStudentActivityCatalog();
const familyThread = computed(() => {
  const child = family?.child;
  if (!child || (route.query.child && route.query.child !== child.id)) return '';
  if (route.query.organization && route.query.organization !== child.organizationId) return '';
  return typeof route.query.thread === 'string' ? route.query.thread : '';
});
function openFamilyThread(id = ''): void {
  const child = family?.child;
  if (!child || familyThread.value === id) return;
  void router.push(chatLocation({ child: child.id, organization: child.organizationId }, id));
}
const { t, locale } = useEducationI18n();
const section = computed(() =>
  String(family ? route.meta.parentSection : route.meta.studentSection),
);
const timezone = computed(() =>
  family ? (family.context?.timezone ?? 'UTC') : studentSession.timezone,
);
const title = computed(() => {
  if (family) return t(`education.parent${section.value}`);
  if (section.value === 'schedule') return t('education.parentschedule');
  if (section.value === 'diary') return t('education.myDiary');
  if (section.value === 'progress') return t('education.myProgress');
  return t('education.studentHome');
});
const hasCalendar = computed(() => ['diary', 'schedule', 'progress'].includes(section.value));
const calendar = ref(false);
const today = () => zonedDay(new Date().toISOString(), timezone.value);
function defaultPeriod() {
  const date = today();
  if (section.value !== 'schedule') return { from: monthStart(date), to: monthEnd(date) };
  const from = family ? date : calendarWeek(date)[0]!;
  return { from, to: addCalendarDays(from, 6) };
}
const list = ref({ period: defaultPeriod(), offset: 0 });
const period = computed(() => list.value.period);
const from = ref(period.value.from);
const to = ref(period.value.to);
const offset = computed({
  get: () => list.value.offset,
  set: (value) => {
    list.value = { ...list.value, offset: value };
  },
});
const invalidPeriod = computed(
  () =>
    !from.value ||
    !to.value ||
    from.value > to.value ||
    Date.parse(to.value) - Date.parse(from.value) > 30 * 86400000,
);
watch(
  section,
  () => {
    list.value = { period: defaultPeriod(), offset: 0 };
    calendar.value = false;
    from.value = period.value.from;
    to.value = period.value.to;
  },
  { flush: 'sync' },
);
watch(
  () => family?.selectedKey,
  () => {
    offset.value = 0;
  },
  { flush: 'sync' },
);

const resource = family
  ? useParentResource<SectionData>(
      async (child, signal) => {
        if (calendar.value) return {};
        const { from, to } = period.value;
        switch (section.value) {
          case 'schedule':
            return { lessons: (await parentApi.schedule(child, from, to, signal)).items };
          case 'diary': {
            const page = await parentApi.diary(child, offset.value, signal, from, to);
            return { lessons: page.items, nextOffset: page.nextOffset };
          }
          case 'progress': {
            const familyProgress = await parentApi.progress(child, signal, from, to);
            return { familyProgress, progress: familyProgress.activityProgress };
          }
          case 'homework': {
            const page = await parentApi.homework(child, offset.value, signal);
            return { homework: page.items, nextOffset: page.nextOffset };
          }
          case 'home':
            return { home: await loadFamilyHome(child, signal) };
          default:
            return {};
        }
      },
      [list, calendar],
    )
  : useOrganizationResource<SectionData>(
      () => (calendar.value ? '' : studentSession.organizationId),
      async (org, signal) => {
        switch (section.value) {
          case 'home':
            return { home: await loadStudentHome(org, signal) };
          case 'schedule':
            return {
              lessons: (
                await studentPortalApi.schedule(org, period.value.from, period.value.to, signal)
              ).items,
            };
          case 'diary': {
            const page = await studentPortalApi.diary(org, offset.value, signal);
            return { lessons: page.items, nextOffset: page.nextOffset };
          }
          case 'progress':
            return { progress: await activityApi.progress(org, signal) };
          default:
            return {};
        }
      },
      [list],
    );
const { data, loading, error, refresh } = resource;
const attemptQuery = ref({ typingOnly: false, offset: 0 });
watch(
  [section, () => studentSession.organizationId],
  () => {
    attemptQuery.value = { typingOnly: false, offset: 0 };
  },
  { flush: 'sync' },
);
const attempts = useOrganizationResource<Page<ActivityAttemptSummary> | TypingHistory>(
  () =>
    !family && section.value === 'progress' && !calendar.value ? studentSession.organizationId : '',
  (org, signal) =>
    attemptQuery.value.typingOnly
      ? studentPortalApi.typingHistory(org, attemptQuery.value.offset, signal)
      : studentPortalApi.attempts(org, attemptQuery.value.offset, signal),
  [() => attemptQuery.value.typingOnly, () => attemptQuery.value.offset],
);
function refreshSection() {
  void refresh();
  if (!family && section.value === 'progress') void attempts.refresh();
}
if (catalog) {
  watch(catalog.changes, (change) => {
    if (!change || calendar.value || !['home', 'progress'].includes(section.value)) return;
    if (attemptQuery.value.typingOnly && !catalog.has('platform-typing')) {
      attemptQuery.value = { typingOnly: false, offset: 0 };
      void refresh();
    } else refreshSection();
  });
}
const bestTyping = computed(() => {
  const page = attempts.data.value;
  return page && 'best' in page ? page.best : null;
});
const history = computed(() => {
  const page = attempts.data.value;
  if (!page) return [];
  if (!('best' in page)) return page.items;
  return page.items.map((row) => ({
    id: row.attemptId,
    activityName: [
      row.language.toUpperCase(),
      formatUnit(row.durationSeconds, 'second', locale.value),
      `${t('education.errors')}: ${formatNumber(row.errors, locale.value)}`,
    ].join(' · '),
    finishedAt: row.createdAt,
    wpm: row.wpm,
    speedMeasured: row.speedMeasured,
    accuracy: row.accuracy,
  }));
});
function applyPeriod() {
  if (invalidPeriod.value || loading.value) return;
  if (offset.value === 0 && period.value.from === from.value && period.value.to === to.value) {
    void refresh();
    return;
  }
  list.value = { period: { from: from.value, to: to.value }, offset: 0 };
}
function shiftWeek(direction: number) {
  from.value = addCalendarDays(period.value.from, direction * 7);
  to.value = addCalendarDays(from.value, 6);
  applyPeriod();
}
function sectionLink(name: string) {
  const child = family?.child;
  return {
    path: `/${family ? 'parent' : 'student'}/${name}`,
    query: child ? { child: child.id, organization: child.organizationId } : {},
  };
}
const lessonLink = family
  ? undefined
  : (id: string) => ({ name: 'education-student-lesson', params: { id } });
</script>

<template>
  <NotificationsCenterView
    v-if="section === 'notifications' && family?.child && family.context"
    :heading-level="1"
    :key="`${family.selectedKey}:${family.revision}`"
    :organization-id="family.child.organizationId"
    :person-id="family.context.personId"
    :timezone="timezone"
    :parent-student-id="family.child.id"
    @access-denied="family.denyChild()"
  />
  <AppPage
    v-else
    width="full"
    :contained-body="section === 'messages'"
  >
    <template
      v-if="!['notifications', 'messages'].includes(section)"
      #header
    >
      <AppPageHeader
        class="edu-page-title"
        :title="title"
      >
        <template #actions>
          <RouterLink
            v-if="section === 'progress' && !family"
            to="/student/achievements"
            class="app-compact-link"
          >
            {{ t('education.achievements') }}
          </RouterLink>
          <RouterLink
            v-if="section === 'schedule' || section === 'diary'"
            :to="sectionLink(section === 'schedule' ? 'diary' : 'schedule')"
            class="app-compact-link"
          >
            {{ t(section === 'schedule' ? 'education.parentdiary' : 'education.parentschedule') }}
          </RouterLink>
          <AppIconButton
            v-if="!calendar"
            icon="restart"
            :label="t('education.refresh')"
            :disabled="loading"
            @click="refreshSection"
          />
        </template>
      </AppPageHeader>
    </template>
    <AppTabs
      v-if="hasCalendar"
      :model-value="calendar ? 'calendar' : 'list'"
      :label="t('education.learningView')"
      :items="[
        { value: 'list', label: t('education.learningList') },
        { value: 'calendar', label: t('education.calendar') },
      ]"
      @update:model-value="calendar = $event === 'calendar'"
    />
    <LearningCalendar
      v-if="calendar && hasCalendar"
      :family="Boolean(family)"
      :timezone="timezone"
      :initial-date="period.from <= today() && today() <= period.to ? today() : period.from"
      :homework-link="sectionLink('homework')"
      :lesson-link="lessonLink"
    />
    <template v-else>
      <UniversalMessenger
        v-if="section === 'messages' && family?.child && family.context"
        :heading-level="1"
        :key="family.selectedKey"
        :organization-id="family.child.organizationId"
        :current-person-id="family.context.personId"
        context-type="student"
        :context-id="family.child.id"
        :timezone="timezone"
        :initial-room-id="familyThread"
        :initial-message-id="
          familyThread && typeof route.query.messageId === 'string' ? route.query.messageId : ''
        "
        @select-room="openFamilyThread"
        @close-room="openFamilyThread()"
      />
      <AppPageSection v-if="(hasCalendar && family) || section === 'schedule'">
        <AppFormPage
          width="full"
          :submit-disabled="invalidPeriod || loading"
          :submit-label="t('education.apply')"
          :show-cancel="false"
          @submit="applyPeriod"
        >
          <AppDateRangeField
            :id="family ? 'parent-schedule' : 'student-schedule'"
            v-model:from="from"
            v-model:to="to"
            :from-label="t('education.periodFrom')"
            :to-label="t('education.periodTo')"
            :error="invalidPeriod ? t('education.parentPeriodHint') : undefined"
            required
          />
          <div
            v-if="section === 'schedule'"
            class="app-inline-actions"
          >
            <AppIconButton
              icon="chevron-left"
              :label="t('education.previousWeek')"
              variant="soft"
              :disabled="loading"
              @click="shiftWeek(-1)"
            />
            <AppIconButton
              icon="chevron-right"
              :label="t('education.nextWeek')"
              variant="soft"
              :disabled="loading"
              @click="shiftWeek(1)"
            />
          </div>
        </AppFormPage>
      </AppPageSection>
      <HomeworkSummary
        v-if="section === 'diary' && !family"
        student
        compact
      />
      <AppContentState
        :loading="loading"
        v-bind="stateError(error)"
        retry
        @retry="refresh"
      />
      <template v-if="data && !loading && !error">
        <LearningOverview
          v-if="data.home"
          :home="data.home"
          :timezone="timezone"
          :section-link="sectionLink"
          :lesson-link="lessonLink"
        />
        <EducationLessonList
          v-if="data.lessons"
          :items="data.lessons"
          :timezone="timezone"
          :label="title"
          :to-lesson="lessonLink"
          :show-results="section === 'diary'"
        />
        <template v-if="data.homework">
          <p class="app-secondary-text">{{ t('education.parentHomeworkHint') }}</p>
          <ParentHomeworkList
            :items="data.homework"
            :timezone="timezone"
          />
        </template>
        <AppPagination
          v-if="data.nextOffset !== undefined"
          :label="title"
          :offset="offset"
          :limit="50"
          :next-offset="data.nextOffset"
          :loading="loading"
          @update:offset="offset = $event"
        />
      </template>
      <template v-if="section === 'progress' && (!family || data?.familyProgress)">
        <ActivityProgressPanel
          v-if="data?.progress"
          :progress="data.progress"
          show-achievements
        />
        <template v-if="data?.familyProgress">
          <LearningAnalytics
            :attendance="data.familyProgress.attendance"
            :timezone="timezone"
            hide-debts
          />
          <AppPageSection :title="t('education.programs')">
            <AppContentState
              v-if="!data.familyProgress.programs.length"
              :empty="t('education.noAssignedPrograms')"
            />
            <CurriculumProgressList :programs="data.familyProgress.programs" />
          </AppPageSection>
          <AppPageSection :title="t('education.homework')">
            <AppMetricGrid density="compact">
              <AppMetricCard
                :label="t('education.parentHomeworkTotal')"
                :value="formatNumber(data.familyProgress.homework.total, locale)"
              />
              <AppMetricCard
                :label="t('education.parentHomeworkSubmitted')"
                :value="formatNumber(data.familyProgress.homework.submitted, locale)"
              />
              <AppMetricCard
                :label="t('education.parentHomeworkReviewed')"
                :value="formatNumber(data.familyProgress.homework.reviewed, locale)"
              />
              <AppMetricCard
                :label="t('education.parentHomeworkReturned')"
                :value="formatNumber(data.familyProgress.homework.returned, locale)"
              />
            </AppMetricGrid>
          </AppPageSection>
        </template>
        <template v-else>
          <StudentCurriculumProgress />
          <HomeworkSummary
            student
            compact
          />
        </template>
        <AppPageSection
          :title="t(family ? 'education.parentActivityResults' : 'education.trainingHistory')"
        >
          <template
            v-if="
              catalog?.has('platform-typing') &&
              (history.length || attemptQuery.typingOnly || attemptQuery.offset)
            "
            #actions
          >
            <AppSwitch
              id="history-typing-only"
              :model-value="attemptQuery.typingOnly"
              :label="t('education.typingOnly')"
              @update:model-value="attemptQuery = { typingOnly: $event, offset: 0 }"
            />
          </template>
          <AppContentState
            v-if="!family"
            :loading="attempts.loading.value"
            v-bind="stateError(attempts.error.value)"
            retry
            @retry="attempts.refresh"
          />
          <p
            v-if="bestTyping"
            class="app-secondary-text"
          >
            {{ t('education.allTimeTypingBest') }}
            {{ formatNumber(bestTyping.wpm, locale) }} {{ actT('typingWpm') }} ·
            {{ formatPercent(bestTyping.accuracy, locale) }}
          </p>
          <ActivityResultList
            v-if="data?.familyProgress || attempts.data.value"
            :items="data?.familyProgress?.activities ?? history"
            :timezone="timezone"
            :empty="
              t(
                family
                  ? 'education.parentNoActivityResults'
                  : attemptQuery.typingOnly
                    ? 'education.noTypingResults'
                    : 'education.noTrainingResults',
              )
            "
            :can-resume="!family"
          />
          <AppPagination
            v-if="!family && attempts.data.value"
            :label="t('education.trainingHistory')"
            :offset="attemptQuery.offset"
            :limit="attempts.data.value.limit"
            :next-offset="attempts.data.value.nextOffset"
            :loading="attempts.loading.value"
            @update:offset="attemptQuery.offset = $event"
          />
        </AppPageSection>
      </template>
    </template>
  </AppPage>
</template>
