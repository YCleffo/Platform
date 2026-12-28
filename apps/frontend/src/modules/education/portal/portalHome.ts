import type { NotificationSummary } from '@/modules/notifications/notificationI18n';
import type { PortalLesson } from '../educationTypes';
import type { RouteLocationRaw } from 'vue-router';
import { workspaceApi } from '@/shared/api/workspaceApi';
import {
  parentApi,
  type ParentActivityResult,
  type ParentChild,
  type ParentHome,
  type ParentUpcomingAssessment,
} from '../parent/api';
import { studentPortalApi, type StudentDashboard } from '../student/api';

export interface PortalHome {
  nextLesson: PortalLesson | null;
  results: PortalLesson[];
  assessments: Array<{
    id: string;
    title: string;
    dueAt: string | null;
    type?: string;
    to?: RouteLocationRaw;
  }>;
  activities: ParentActivityResult[];
  unreadCount: number | null;
  notifications?: NotificationSummary[];
  family?: Pick<ParentHome, 'attendance' | 'homework'>;
  student?: StudentDashboard;
}

export async function loadStudentHome(org: string, signal: AbortSignal): Promise<PortalHome> {
  const student = await studentPortalApi.dashboard(org, signal);
  return {
    nextLesson: student.nextLesson,
    results: student.recentResults,
    assessments: student.assessments.map((item) => ({
      id: item.id,
      title: item.activityName,
      dueAt: item.dueAt,
      to: {
        name: 'education-student-assessment-runner',
        params: { id: item.activityId },
        query: { assignmentId: item.id },
      },
    })),
    activities: student.recentActivityResults,
    unreadCount: student.unreadNotifications,
    student,
  };
}

export async function loadFamilyHome(child: ParentChild, signal: AbortSignal): Promise<PortalHome> {
  const [home, dashboard] = await Promise.all([
    parentApi.home(child, signal),
    workspaceApi
      .getDashboard(child.organizationId, { studentId: child.id, signal })
      .catch(() => null),
  ]);
  const widgets = dashboard?.organizationId === child.organizationId ? dashboard.widgets : [];
  const overview = widgets.find((widget) => widget.id === 'education.overview')?.data as
    | { upcomingAssessments?: ParentUpcomingAssessment[]; activityResults?: ParentActivityResult[] }
    | undefined;
  const notifications = widgets.find((widget) => widget.id === 'notifications.unread')?.data as
    { items?: PortalHome['notifications'] } | undefined;
  return {
    nextLesson: home.nextLesson,
    results: home.results,
    assessments: (overview?.upcomingAssessments ?? home.upcomingAssessments ?? []).map((item) => ({
      id: item.id,
      title: item.title,
      dueAt: item.dueAt,
      type: item.pluginCode,
    })),
    activities: overview?.activityResults ?? home.activityResults ?? [],
    unreadCount: home.unreadCount,
    notifications: notifications?.items?.slice(0, 3),
    family: { attendance: home.attendance, homework: home.homework },
  };
}
