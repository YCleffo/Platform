import { interfaceRoutes } from '@/modules/settings/interfaceRoutes';
import type { RouteRecordRaw } from 'vue-router';
import PublicLayout from '@/app/layouts/PublicLayout.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { safeEducationRedirect } from './contexts';
import { studentRunnerContext, studentSession } from './student/session';
import { useEducationWorkspace } from './workspace';
import { useParentWorkspace } from './parent/workspace';

function teacherChat() {
  const { organizationId, header } = useEducationWorkspace();
  return {
    surface: 'teacher',
    context: { organizationId, personId: header?.personId, timezone: header?.timezone },
  };
}
function studentChat() {
  return { surface: 'student', context: studentSession };
}

const portalSection = () => import('./portal/PortalSectionView.vue');
const invitationActivation = () => import('./InvitationActivationView.vue');
const studentActivity = () => import('./student/StudentActivityView.vue');
const create = () => import('./CreateView.vue');
export const educationRoutes: RouteRecordRaw[] = [
  {
    path: '/education/contexts',
    name: 'education-contexts',
    component: () => import('./EducationContextView.vue'),
    meta: { requiresEducationAuth: true, workspaceShell: true },
  },
  {
    path: '/parent/activate',
    component: PublicLayout,
    meta: { restoreCoreSession: true },
    children: [
      {
        path: '',
        name: 'education-parent-activate',
        component: invitationActivation,
        props: { audience: 'parent' },
      },
    ],
  },
  {
    path: '/education/student-activate',
    component: PublicLayout,
    meta: { requiresEducationAuth: true },
    children: [
      {
        path: '',
        name: 'education-student-activate',
        component: invitationActivation,
        props: { audience: 'student' },
      },
    ],
  },
  {
    path: '/parent',
    component: () => import('./parent/ParentLayout.vue'),
    meta: {
      requiresEducationAuth: true,
      workspaceShell: true,
      interfaceScope: 'parent',
      notificationStudent: () => useParentWorkspace().child,
    },
    children: [
      interfaceRoutes('parent'),
      { path: '', redirect: '/parent/home' },
      ...['home', 'schedule', 'diary', 'homework', 'progress', 'messages', 'notifications'].map(
        (section) => ({
          path: section,
          name: `education-parent-${section}`,
          component: portalSection,
          meta: { parentSection: section, hideMobileBottomNavigation: section === 'messages' },
        }),
      ),
    ],
  },

  {
    path: '/education/login',
    component: PublicLayout,
    children: [
      {
        path: '',
        name: 'education-login',
        component: () => import('./EducationLoginView.vue'),
        beforeEnter: (to) => {
          if (!useAdminAuthStore().isAuthenticated) return;
          const target = typeof to.query.redirect === 'string' ? to.query.redirect : '';
          return safeEducationRedirect(target) ?? { name: 'education-contexts' };
        },
      },
    ],
  },
  {
    path: '/education',
    redirect: '/today',
    component: () => import('./EducationLayout.vue'),
    meta: { requiresEducationAuth: true, workspaceShell: true, interfaceScope: 'teacher' },
    children: [
      interfaceRoutes('teacher'),
      {
        path: '/homework',
        name: 'education-homework',
        component: () => import('./homework/HomeworkListView.vue'),
        meta: { educationTab: 'homework' },
      },
      {
        path: '/homework/new',
        name: 'education-homework-create',
        component: () => import('./homework/HomeworkCreateView.vue'),
        meta: { educationTab: 'homework' },
      },
      {
        path: '/homework/submissions/:id',
        name: 'education-homework-review',
        component: () => import('./homework/HomeworkReviewView.vue'),
        meta: { educationTab: 'homework' },
      },
      {
        path: '/homework/:id',
        name: 'education-homework-detail',
        component: () => import('./homework/HomeworkDetailView.vue'),
        meta: { educationTab: 'homework' },
      },
      {
        path: '/programs',
        name: 'education-programs',
        component: () => import('./ProgramsView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/programs/:id',
        name: 'education-program',
        component: () => import('./ProgramView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/programs/:id/modules/:moduleId',
        name: 'education-curriculum-module',
        component: () => import('./ProgramView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/today',
        name: 'education-today',
        component: () => import('./TodayView.vue'),
        meta: { educationTab: 'today' },
      },
      {
        path: '/calendar',
        name: 'education-calendar',
        component: () => import('./CalendarView.vue'),
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/calendar/new',
        name: 'education-create-event',
        component: create,
        props: { kind: 'event' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/people',
        name: 'education-people',
        component: () => import('./PeopleView.vue'),
        meta: { educationTab: 'people' },
      },
      {
        path: '/messages',
        name: 'education-messages',
        component: () => import('@/modules/chat/UniversalChatPage.vue'),
        props: teacherChat,
        meta: { educationTab: 'messages', hideMobileBottomNavigation: true },
      },
      {
        path: '/messages/new',
        name: 'education-create-message',
        component: () => import('@/modules/chat/UniversalChatPage.vue'),
        props: () => ({ ...teacherChat(), startNew: true }),
        meta: { educationTab: 'messages', hideMobileBottomNavigation: true },
      },
      {
        path: '/messages/:id',
        name: 'education-thread',
        component: () => import('@/modules/chat/UniversalChatPage.vue'),
        props: teacherChat,
        meta: { educationTab: 'messages', hideMobileBottomNavigation: true },
      },
      {
        path: '/more',
        name: 'education-more',
        component: () => import('./MoreView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/education/profile',
        name: 'education-profile',
        component: () => import('./EducationProfileView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/lessons/new',
        name: 'education-create-lesson',
        component: create,
        props: { kind: 'lesson' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/current',
        name: 'education-current-lesson',
        component: () => import('./LessonView.vue'),
        props: { mode: 'current' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/:id',
        name: 'education-lesson',
        component: () => import('./LessonView.vue'),
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/:id/edit',
        name: 'education-edit-lesson',
        component: () => import('./LessonEditView.vue'),
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/:id/participants',
        name: 'education-participants',
        component: () => import('./LessonView.vue'),
        props: { mode: 'participants' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/:id/results',
        name: 'education-lesson-results',
        component: () => import('./LessonView.vue'),
        props: { mode: 'results' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/lessons/:id/materials',
        name: 'education-lesson-materials',
        component: () => import('./LessonView.vue'),
        props: { mode: 'materials' },
        meta: { educationTab: 'calendar' },
      },
      {
        path: '/groups/new',
        name: 'education-create-group',
        component: create,
        props: { kind: 'group' },
        meta: { educationTab: 'people' },
      },
      {
        path: '/groups/:id',
        name: 'education-group',
        component: () => import('./GroupView.vue'),
        meta: { educationTab: 'people' },
        children: [
          {
            path: 'attendance',
            name: 'education-group-attendance',
            component: () => import('./AttendanceView.vue'),
          },
          {
            path: 'journal',
            name: 'education-group-journal',
            component: () => import('./JournalView.vue'),
          },
          {
            path: 'activities',
            name: 'education-group-activities',
            component: () => import('./GroupActivitiesView.vue'),
          },
        ],
      },
      {
        path: '/student',
        component: () => import('./student/StudentLayout.vue'),
        meta: { educationTab: 'none', interfaceScope: 'student' },
        children: [
          interfaceRoutes('student'),
          { path: '', redirect: { name: 'education-student-home' } },
          {
            path: 'homework',
            name: 'education-student-homework',
            component: () => import('./homework/HomeworkListView.vue'),
            props: { student: true },
            meta: { educationTab: 'none' },
          },
          {
            path: 'homework/:id',
            name: 'education-student-homework-detail',
            component: () => import('./homework/StudentHomeworkView.vue'),
            meta: { educationTab: 'none', studentNavigation: 'education-student-homework' },
          },
          {
            path: 'messages',
            name: 'education-student-messages',
            component: () => import('@/modules/chat/UniversalChatPage.vue'),
            props: studentChat,
            meta: {
              educationTab: 'none',
              studentNavigation: 'education-student-messages',
              hideMobileBottomNavigation: true,
            },
          },
          {
            path: 'messages/:id',
            name: 'education-student-thread',
            component: () => import('@/modules/chat/UniversalChatPage.vue'),
            props: studentChat,
            meta: {
              educationTab: 'none',
              studentNavigation: 'education-student-messages',
              hideMobileBottomNavigation: true,
            },
          },
          {
            path: 'notifications',
            name: 'education-student-notifications',
            component: () => import('./NotificationsView.vue'),
            props: { student: true },
            meta: { educationTab: 'none' },
          },
          {
            path: 'home',
            name: 'education-student-home',
            component: portalSection,
            meta: { educationTab: 'none', studentSection: 'home' },
          },
          {
            path: 'diary',
            name: 'education-student-diary',
            component: portalSection,
            meta: { educationTab: 'none', studentSection: 'diary' },
          },
          {
            path: 'schedule',
            name: 'education-student-schedule',
            component: portalSection,
            meta: { educationTab: 'none', studentSection: 'schedule' },
          },
          {
            path: 'diary/:id',
            name: 'education-student-lesson',
            component: () => import('./student/StudentLessonView.vue'),
            meta: { educationTab: 'none', studentNavigation: 'education-student-diary' },
          },
          {
            path: 'activities',
            name: 'education-student-activities',
            component: () => import('./student/StudentActivitiesView.vue'),
            meta: { educationTab: 'none' },
          },
          {
            path: 'assessments/:id',
            name: 'education-student-assessment-runner',
            component: () => import('@/modules/activity/ActivityRunnerView.vue'),
            props: (route) => ({
              ...studentRunnerContext.value,
              headingLevel: 1,
              activityId: typeof route.params.id === 'string' ? route.params.id : undefined,
              attemptId:
                typeof route.query.attemptId === 'string' ? route.query.attemptId : undefined,
              assignmentId:
                typeof route.query.assignmentId === 'string' ? route.query.assignmentId : undefined,
            }),
            meta: {
              educationTab: 'none',
              studentNavigation: 'education-student-activities',
              hideMobileBottomNavigation: true,
            },
          },
          {
            path: 'typing/:code',
            name: 'education-student-typing',
            component: studentActivity,
            props: { plugin: 'platform-typing' },
            meta: {
              educationTab: 'none',
              studentNavigation: 'education-student-activities',
              hideMobileBottomNavigation: true,
            },
          },
          {
            path: 'logic/:code',
            name: 'education-student-logic',
            component: studentActivity,
            props: { plugin: 'platform-logic' },
            meta: {
              educationTab: 'none',
              studentNavigation: 'education-student-activities',
              hideMobileBottomNavigation: true,
            },
          },
          {
            path: 'achievements',
            name: 'education-student-achievements',
            component: () => import('./student/StudentAchievementsView.vue'),
            meta: { educationTab: 'none' },
          },
          {
            path: 'progress',
            name: 'education-student-progress',
            component: portalSection,
            meta: { educationTab: 'none', studentSection: 'progress' },
          },
          {
            path: 'documents',
            name: 'education-student-documents',
            component: () => import('./student/StudentDocumentsView.vue'),
            meta: { educationTab: 'none' },
          },
        ],
      },
      {
        path: '/devices',
        name: 'education-devices',
        component: () => import('./devices/DevicesView.vue'),
        meta: { educationTab: 'people' },
      },
      {
        path: '/students/new',
        name: 'education-enroll-student',
        component: create,
        props: { kind: 'student' },
        meta: { educationTab: 'people' },
      },
      {
        path: '/students/:id',
        name: 'education-student',
        component: () => import('./StudentView.vue'),
        meta: { educationTab: 'people' },
      },
      {
        path: '/materials',
        name: 'education-materials',
        component: () => import('./MaterialsView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/materials/upload',
        name: 'education-upload-material',
        component: create,
        props: { kind: 'material' },
        meta: { educationTab: 'more' },
      },
      {
        path: '/assessments',
        name: 'education-assessments',
        component: () => import('./assessment/AssessmentListView.vue'),
        meta: { educationTab: 'more' },
      },
      {
        path: '/assessments/new',
        name: 'education-assessment-create',
        component: () => import('./assessment/AssessmentEditorView.vue'),
        meta: { educationTab: 'more', hideMobileBottomNavigation: true },
      },
      {
        path: '/assessments/:id/edit',
        name: 'education-assessment-edit',
        component: () => import('./assessment/AssessmentEditorView.vue'),
        props: (route) => ({
          assessmentId: typeof route.params.id === 'string' ? route.params.id : undefined,
        }),
        meta: { educationTab: 'more', hideMobileBottomNavigation: true },
      },
      {
        path: '/assessments/:id/results',
        name: 'education-assessment-results',
        component: () => import('./assessment/AssessmentResultsWorkspaceView.vue'),
        props: (route) => ({
          assessmentId: typeof route.params.id === 'string' ? route.params.id : undefined,
        }),
        meta: { educationTab: 'more' },
      },
      {
        path: '/assessments/:id/results/:attemptId',
        name: 'education-assessment-attempt-result',
        component: () => import('./assessment/AssessmentResultsWorkspaceView.vue'),
        props: (route) => ({
          assessmentId: typeof route.params.id === 'string' ? route.params.id : undefined,
          attemptId:
            typeof route.params.attemptId === 'string' ? route.params.attemptId : undefined,
        }),
        meta: { educationTab: 'more' },
      },
      {
        path: '/notifications',
        name: 'education-notifications',
        component: () => import('./NotificationsView.vue'),
        meta: { educationTab: 'messages' },
      },
      {
        path: '/attention',
        name: 'education-attention',
        component: () => import('./NotificationsView.vue'),
        props: { attention: true },
        meta: { educationTab: 'today' },
      },
    ],
  },
];
