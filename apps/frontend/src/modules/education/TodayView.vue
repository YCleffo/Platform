<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { computed, ref, watch } from 'vue';
import { AppIcon, Calendar, ChevronRight, Clock } from '@/shared/ui/icons';
import { formatCalendarDate, formatZonedTime, monthKey } from '@/shared/formatting/calendar';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { useEducationWorkspace } from './workspace';
import { educationApi, type Lesson } from './api';
import { useEducationI18n } from './i18n';
import { useEducationResource } from './resources';
import { lessonDisplayStatus } from './status';
import EducationState from './EducationState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppCalendarGrid from '@/shared/ui/fields/AppCalendarGrid.vue';

interface DashboardGroupItem {
  id: string;
  name: string;
  studentCount: number;
}

interface DashboardPendingReview {
  submissionId: string;
  assignmentId: string;
  assignmentTitle: string;
  state: string;
  updatedAt: string;
}

interface DashboardManualGrading {
  attemptId: string;
  activityId: string;
  activityTitle: string;
  pluginCode: string;
  studentName: string;
  submittedAt: string | null;
}

interface DashboardNotificationItem {
  id: string;
  title: string;
  body?: string | null;
  resourcePath?: string | null;
  createdAt: string;
  readAt?: string | null;
}

interface DashboardUpcomingLesson {
  id: string;
  title: string;
  startsAt: string;
  endsAt: string;
  groupId?: string;
  groupName: string;
}

const workspace = useEducationWorkspace();
const { t, locale, students } = useEducationI18n();
const selected = ref(workspace.header!.date);
watch(
  () => workspace.header?.date,
  (date, before) => {
    if (date && selected.value === before) selected.value = date;
  },
);
const resource = useEducationResource(
  async (org, signal) => {
    const [timeline, next, attention] = await Promise.all([
      educationApi.timeline(org, selected.value, signal),
      educationApi.next(org, signal),
      educationApi.attention(org, signal),
    ]);
    return { timeline, next, attention };
  },
  [selected, () => workspace.header?.now.slice(0, 16)],
);
const { data, loading, error, refresh } = resource;
const { data: dashboard } = useEducationResource((org, signal) =>
  workspaceApi.getDashboard(org, signal),
);

const educationWidgetData = computed(() => {
  const widget = dashboard.value?.widgets.find((w) => w.id === 'education.overview') as
    | {
        data?: {
          upcomingLessons?: DashboardUpcomingLesson[];
          currentGroups?: DashboardGroupItem[];
          pendingReviews?: DashboardPendingReview[];
          pendingManualGrading?: DashboardManualGrading[];
        };
      }
    | undefined;
  return widget?.data ?? {};
});

const currentGroups = computed(() => educationWidgetData.value.currentGroups ?? []);
const pendingReviews = computed(() => educationWidgetData.value.pendingReviews ?? []);
const pendingManualGrading = computed(() => educationWidgetData.value.pendingManualGrading ?? []);
const upcomingLessons = computed(() => educationWidgetData.value.upcomingLessons ?? []);
const recentNotifications = computed<DashboardNotificationItem[]>(() => {
  const widget = dashboard.value?.widgets.find((w) => w.id === 'notifications.unread') as
    { data?: { items?: DashboardNotificationItem[] } } | undefined;
  return widget?.data?.items ?? [];
});
const hasSecondary = computed(
  () =>
    pendingReviews.value.length ||
    pendingManualGrading.value.length ||
    recentNotifications.value.length,
);

const quick = [
  { key: 'currentLesson', path: '/lessons/current', icon: 'chevron-right' },
  { key: 'createLesson', path: '/lessons/new', icon: 'plus' },
  { key: 'createGroup', path: '/groups/new', icon: 'people' },
  { key: 'addStudent', path: '/students/new', icon: 'user-plus' },
  { key: 'uploadMaterials', path: '/materials/upload', icon: 'upload' },
  { key: 'writeMessage', path: '/messages/new', icon: 'message' },
];
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function status(lesson: Lesson): string {
  return lessonDisplayStatus(lesson, workspace.header!.now);
}
const nextStartLabel = computed(() => {
  const lesson = data.value?.next;
  if (!lesson) return '';
  const minutes = Math.ceil(
    (Date.parse(lesson.startsAt) - Date.parse(workspace.header!.now)) / 60_000,
  );
  if (!Number.isFinite(minutes)) return time(lesson.startsAt);
  if (minutes <= 0) return t('education.now');
  const relative = new Intl.RelativeTimeFormat(locale.value, { style: 'short' });
  if (minutes >= 1440) return relative.format(Math.ceil(minutes / 1440), 'day');
  if (minutes % 60 === 0) return relative.format(minutes / 60, 'hour');
  return relative.format(minutes, 'minute');
});
const dateLine = computed(() =>
  formatCalendarDate(selected.value, locale.value, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }),
);
</script>
<template>
  <AppPage
    class="edu-today"
    compact
    width="full"
  >
    <template #header>
      <AppPageHeader
        class="edu-greeting"
        inline-actions
        :title="`${t(`education.${workspace.header!.greeting}`)}${workspace.header!.displayName ? `, ${workspace.header!.displayName}` : ''}!`"
      >
        <template #meta>
          <time
            class="edu-date app-caption"
            :datetime="selected"
          >
            {{ dateLine }}
          </time>
        </template>
      </AppPageHeader>
    </template>
    <div class="edu-week">
      <AppCalendarGrid
        :month="monthKey(selected)"
        :week-of="selected"
        :selected="selected"
        :today="workspace.header!.date"
        :locale="locale"
        :label="t('education.week')"
        @select="selected = $event"
      />
      <AppIconButton
        :to="{ name: 'education-calendar', query: { date: selected } }"
        :label="t('education.calendar')"
        variant="secondary"
        size="s"
      >
        <Calendar
          :size="18"
          aria-hidden="true"
        />
      </AppIconButton>
    </div>
    <EducationState
      v-if="(loading && !data) || error"
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <p
        v-if="loading"
        class="app-secondary-text"
        role="status"
      >
        {{ t('education.refreshing') }}
      </p>
      <div
        class="edu-today-columns"
        :class="{ 'edu-today-columns--single': !hasSecondary }"
      >
        <div class="edu-today-primary">
          <AppCard
            v-if="data.next"
            as="article"
            padding="tight"
            class="edu-next"
          >
            <div class="edu-next__top">
              <AppBadge
                variant="primary"
                size="s"
              >
                {{ t('education.nextLesson') }}
              </AppBadge>
              <span class="edu-next__when">
                <Clock
                  :size="13"
                  aria-hidden="true"
                />
                {{ nextStartLabel }}
              </span>
            </div>
            <div class="edu-next__body">
              <span
                class="edu-monogram"
                aria-hidden="true"
              >
                {{ data.next.title.slice(0, 2) }}
              </span>
              <div>
                <p class="app-caption">
                  {{ time(data.next.startsAt) }} – {{ time(data.next.endsAt) }}
                </p>
                <h2>{{ data.next.title }}</h2>
                <p class="edu-next__meta">
                  {{ data.next.groupName }} · {{ students(data.next.studentCount) }}
                  <template v-if="data.next.location">· {{ data.next.location }}</template>
                </p>
              </div>
            </div>
            <div class="edu-next__actions">
              <AppButton
                :to="`/lessons/${data.next.id}`"
                class="edu-next__open"
                variant="primary"
                size="s"
              >
                {{ t('education.openLesson') }}
              </AppButton>
              <AppButton
                :to="`/lessons/${data.next.id}/participants`"
                variant="secondary"
                size="s"
              >
                {{ t('education.participants') }}
              </AppButton>
              <AppButton
                :to="`/lessons/${data.next.id}/materials`"
                variant="ghost"
                size="s"
              >
                {{ t('education.materials') }}
              </AppButton>
            </div>
          </AppCard>
          <AppPageSection
            :title="t('education.filterEvents')"
            padding="compact"
          >
            <template #actions>
              <RouterLink
                :to="`/calendar?date=${selected}`"
                class="app-compact-link"
              >
                {{ t('education.allEvents') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </template>
            <EducationState
              v-if="!data.timeline.items.length"
              :empty="t('education.emptyDay')"
              compact
            />
            <ol
              v-else
              class="edu-timeline"
            >
              <li
                v-for="item in data.timeline.items"
                :key="item.id"
                class="edu-timeline__item"
                :class="`edu-timeline__item--${item.kind === 'lesson' ? status(item) : item.kind}`"
              >
                <time :datetime="item.startsAt">{{ time(item.startsAt) }}</time>
                <span
                  class="edu-timeline__point"
                  aria-hidden="true"
                ></span>
                <RouterLink
                  :to="
                    item.kind === 'lesson'
                      ? `/lessons/${item.id}`
                      : `/calendar?date=${selected}#event-${item.id}`
                  "
                  class="edu-timeline__card"
                >
                  <div class="edu-timeline__text">
                    <strong>{{ item.title }}</strong>
                    <p>
                      {{
                        item.kind === 'lesson'
                          ? `${item.groupName} · ${students(item.studentCount)}`
                          : item.location || t(`education.${item.kind}`)
                      }}
                    </p>
                  </div>
                  <EducationStatusBadge
                    v-if="item.kind === 'lesson'"
                    class="edu-timeline__status"
                    :status="status(item)"
                  >
                    {{ t(`education.${status(item)}`) }}
                  </EducationStatusBadge>
                  <ChevronRight
                    v-else
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </ol>
          </AppPageSection>
          <AppPageSection
            :title="t('education.quickActions')"
            padding="compact"
          >
            <AppToolbar
              class="edu-quick"
              :label="t('education.quickActions')"
              align="start"
            >
              <template #start>
                <AppButton
                  v-for="item in quick"
                  :key="item.path"
                  :to="item.path"
                  class="edu-quick__action"
                  :data-action="item.key"
                  :leading-icon="item.icon"
                  :variant="!data.next && item.key === 'createLesson' ? 'primary' : 'secondary'"
                  size="s"
                >
                  {{ t(`education.${item.key}`) }}
                </AppButton>
              </template>
            </AppToolbar>
          </AppPageSection>
          <section
            v-if="data.attention.items.length"
            class="edu-attention"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.attention') }}</h2>
              <RouterLink
                to="/attention"
                class="app-compact-link"
              >
                {{ t('common.all') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <RouterLink
              v-for="item in data.attention.items"
              :key="item.id"
              :to="`/lessons/${item.id}/participants`"
              class="edu-attention__item"
            >
              <AppIcon
                name="alert-triangle"
                :size="18"
                class="edu-attention__icon"
              />
              {{ t('education.absent', { count: item.absentCount }) }}
              <ChevronRight
                :size="17"
                aria-hidden="true"
              />
            </RouterLink>
          </section>
          <section
            v-if="upcomingLessons.length"
            class="edu-timeline-section"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.upcomingLessons') }}</h2>
              <RouterLink
                to="/calendar"
                class="app-compact-link"
              >
                {{ t('education.calendar') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <AppItemList>
              <li
                v-for="lesson in upcomingLessons"
                :key="lesson.id"
              >
                <RouterLink
                  :to="`/lessons/${lesson.id}`"
                  class="app-item-list__row"
                >
                  <div class="app-item-list__main">
                    <strong>{{ lesson.title }}</strong>
                    <p class="app-secondary-text">
                      {{ lesson.groupName }} · {{ time(lesson.startsAt) }} –
                      {{ time(lesson.endsAt) }}
                    </p>
                  </div>
                  <ChevronRight
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </AppItemList>
          </section>
          <section
            v-if="currentGroups.length"
            class="edu-timeline-section"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.currentGroups') }}</h2>
              <RouterLink
                to="/people?tab=groups"
                class="app-compact-link"
              >
                {{ t('education.groups') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <AppItemList>
              <li
                v-for="group in currentGroups"
                :key="group.id"
              >
                <RouterLink
                  :to="`/groups/${group.id}`"
                  class="app-item-list__row"
                >
                  <div class="app-item-list__main">
                    <strong>{{ group.name }}</strong>
                    <p class="app-secondary-text">{{ students(group.studentCount) }}</p>
                  </div>
                  <ChevronRight
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </AppItemList>
          </section>
        </div>
        <div
          v-if="hasSecondary"
          class="edu-today-secondary"
        >
          <section
            v-if="pendingReviews.length"
            class="edu-timeline-section"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.pendingHomeworkReviews') }}</h2>
              <RouterLink
                to="/homework"
                class="app-compact-link"
              >
                {{ t('education.homework') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <AppItemList>
              <li
                v-for="item in pendingReviews"
                :key="item.submissionId"
              >
                <RouterLink
                  :to="`/homework/submissions/${item.submissionId}`"
                  class="app-item-list__row"
                >
                  <div class="app-item-list__main">
                    <strong>{{ item.assignmentTitle }}</strong>
                    <p class="app-secondary-text">{{ t(`education.homework${item.state}`) }}</p>
                  </div>
                  <ChevronRight
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </AppItemList>
          </section>
          <section
            v-if="pendingManualGrading.length"
            class="edu-timeline-section"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.pendingManualGrading') }}</h2>
              <RouterLink
                to="/assessments"
                class="app-compact-link"
              >
                {{ t('education.assessments') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <AppItemList>
              <li
                v-for="item in pendingManualGrading"
                :key="item.attemptId"
              >
                <RouterLink
                  :to="`/assessments/${item.activityId}/results/${item.attemptId}`"
                  class="app-item-list__row"
                >
                  <div class="app-item-list__main">
                    <strong>{{ item.activityTitle }}</strong>
                    <p
                      v-if="item.studentName"
                      class="app-secondary-text"
                    >
                      {{ item.studentName }}
                    </p>
                  </div>
                  <ChevronRight
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </AppItemList>
          </section>
          <section
            v-if="recentNotifications.length"
            class="edu-timeline-section"
          >
            <div class="app-section-heading">
              <h2>{{ t('education.recentNotifications') }}</h2>
              <RouterLink
                to="/notifications"
                class="app-compact-link"
              >
                {{ t('common.all') }}
                <ChevronRight
                  :size="14"
                  aria-hidden="true"
                />
              </RouterLink>
            </div>
            <AppItemList>
              <li
                v-for="item in recentNotifications"
                :key="item.id"
              >
                <RouterLink
                  :to="item.resourcePath || '/notifications'"
                  class="app-item-list__row"
                >
                  <div class="app-item-list__main">
                    <strong>{{ item.title }}</strong>
                    <p
                      v-if="item.body"
                      class="app-secondary-text"
                    >
                      {{ item.body }}
                    </p>
                  </div>
                  <EducationStatusBadge
                    v-if="!item.readAt"
                    status="now"
                  >
                    {{ t('education.unread') }}
                  </EducationStatusBadge>
                  <ChevronRight
                    v-else
                    :size="18"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </AppItemList>
          </section>
        </div>
      </div>
    </template>
  </AppPage>
</template>

<style scoped>
.edu-date::first-letter {
  text-transform: uppercase;
}
.edu-week {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--gap-m);
  max-width: 620px;
}
.edu-next__top,
.edu-next__when {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}
.edu-next__top {
  justify-content: space-between;
  gap: var(--space-8);
}
.edu-next__when {
  color: var(--accent-text);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
.edu-next__body {
  display: flex;
  align-items: center;
  gap: var(--space-10);
  color: inherit;
  text-decoration: none;
  margin: var(--space-8) 0;
  min-height: 53px;
}
.edu-next__body > div {
  flex: 1;
  min-width: 0;
}
.edu-next__body h2 {
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  letter-spacing: var(--type-h3-tracking);
  overflow-wrap: anywhere;
}
.edu-monogram {
  display: grid;
  place-items: center;
  flex: 0 0 52px;
  min-height: 52px;
  padding: var(--space-6);
  color: var(--accent-text);
  background: var(--accent-soft);
  border-radius: var(--radius-control-l);
  font-size: var(--type-h1-size);
  font-weight: var(--type-h1-weight);
  line-height: var(--type-h1-line);
  text-transform: capitalize;
}
.edu-next__meta {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.edu-next__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}
.edu-next__actions > * {
  flex: 1 0 auto;
}
@media (max-width: 359px) {
  .edu-next__actions > .edu-next__open {
    flex-basis: 100%;
  }
}
.edu-timeline-section {
  margin-top: var(--space-12);
}
.edu-timeline {
  display: grid;
  gap: var(--space-6);
  padding: 0;
  margin: 0;
  list-style: none;
}
.edu-timeline__item {
  display: grid;
  grid-template-columns: 52px 10px minmax(0, 1fr);
  align-items: center;
  column-gap: var(--space-10);
  position: relative;
  --edu-point: var(--accent);
  --edu-row: var(--accent-soft);
}
.edu-timeline__item:not(:last-child)::before {
  content: '';
  position: absolute;
  width: 1px;
  background: var(--border-strong);
  left: 66px;
  top: 50%;
  bottom: -24px;
}
.edu-timeline__item time {
  align-self: start;
  padding-top: var(--space-10);
  text-align: center;
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
.edu-timeline__point {
  height: 7px;
  width: 7px;
  border-radius: var(--radius-circle);
  background: var(--edu-point);
  z-index: 1;
  justify-self: center;
}
.edu-timeline__card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-6);
  min-height: 40px;
  min-width: 0;
  padding: var(--space-6) var(--space-10);
  background: var(--edu-row);
  border-radius: var(--radius-control-l);
  color: var(--text-1);
  text-decoration: none;
}
.edu-timeline__text {
  flex: 1 1 8ch;
  min-width: 0;
}
.edu-timeline__status {
  flex: 0 0 auto;
  max-width: 100%;
}
.edu-timeline__card strong {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-line);
}
.edu-timeline__card p {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  color: var(--text-2);
}
.edu-timeline__item--completed {
  --edu-point: var(--success);
  --edu-row: var(--success-soft);
}
.edu-timeline__item--meeting,
.edu-timeline__item--other,
.edu-timeline__item--cancelled {
  --edu-point: var(--text-3);
  --edu-row: var(--surface-2);
}
.edu-timeline__item--birthday {
  --edu-point: var(--info);
  --edu-row: var(--info-soft);
}
.edu-timeline__item--now {
  --edu-point: var(--info);
  --edu-row: var(--info-soft);
}
.edu-attention {
  margin-top: var(--space-12);
}
.edu-attention__item {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  margin-top: var(--space-4);
  min-height: 44px;
  padding: var(--space-4) var(--space-8);
  color: var(--text-1);
  background: var(--danger-soft);
  border: 1px solid var(--danger-soft);
  border-radius: var(--radius-card-s);
  text-decoration: none;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
.edu-attention__item > .edu-attention__icon {
  margin-left: 0;
  color: var(--danger-text);
  flex-shrink: 0;
}
.edu-attention__item > svg {
  margin-left: auto;
  color: var(--text-2);
  flex-shrink: 0;
}
.edu-today-columns,
.edu-today-primary,
.edu-today-secondary {
  display: grid;
  gap: var(--gap-blocks);
  min-inline-size: 0;
}
@media (min-width: 900px) {
  .edu-today-columns:not(.edu-today-columns--single) {
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
    align-items: start;
  }
}
@media (min-width: 1280px) {
  .edu-today-columns:not(.edu-today-columns--single) {
    grid-template-columns: minmax(0, 1.7fr) minmax(300px, 1fr);
  }
}
</style>
