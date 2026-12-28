import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia } from 'pinia';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiResponseError } from '@/shared/api/errors';
import { activityApi } from './activityApi';
import { educationApi } from './api';
import { droppedNoteStart, scheduleItems } from './educationCalendar';
import { studentPortalApi } from './student/api';
import { useEducationWorkspace } from './workspace';

vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: { request: vi.fn(), binary: vi.fn() },
}));
const id = '01900000-0000-7000-8000-000000000001';
const header = {
  displayName: 'Teacher',
  avatarFileId: null,
  personId: id,
  date: '2026-11-06',
  now: '2026-11-06T12:00:00Z',
  greeting: 'afternoon',
  locale: 'ru-RU',
  timezone: 'Asia/Yekaterinburg',
  unreadCount: 0,
};

describe('Education response boundary', () => {
  beforeEach(() => vi.mocked(coreAdminHttp.request).mockReset());

  it('reconciles an uncertain teacher profile write without requesting a second header', async () => {
    const pinia = createPinia();
    const workspace = useEducationWorkspace(pinia);
    try {
      const request = vi.mocked(coreAdminHttp.request);
      request.mockResolvedValueOnce(header);
      workspace.organizationId = id;
      await vi.waitFor(() => expect(workspace.header?.personId).toBe(header.personId));
      expect(request).toHaveBeenCalledExactlyOnceWith(
        '/education/today/header?includeUnread=0',
        expect.any(Object),
      );
      request.mockClear().mockResolvedValueOnce({ ...header, displayName: 'Updated teacher' });
      await workspace.refreshHeader('reconcileProfile');
      expect(request).toHaveBeenCalledExactlyOnceWith(
        '/education/profile',
        expect.objectContaining({ headers: { 'X-Platform-Organization': id } }),
      );
      expect(workspace.header?.displayName).toBe('Updated teacher');
      expect(workspace.headerError).toBeNull();
    } finally {
      workspace.reset();
      disposePinia(pinia);
    }
  });

  it('accepts all enabled built-in definition kinds in the teacher and student catalogs', async () => {
    const items = [
      ['platform-typing', 'typing'],
      ['platform-logic', 'web-game'],
      ['platform-assessment', 'test'],
      ['platform-math-sprint', 'web-game'],
      ['platform-memory', 'web-game'],
    ].map(([code, kind], index) => ({
      id: id.slice(0, -1) + (index + 1),
      code,
      kind,
      name: code,
      contractVersion: 1,
      enabled: true,
      config: {},
      metrics: [],
      requiredPermission: 'education.activities.use',
    }));
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ items });
    await expect(activityApi.catalog(id)).resolves.toEqual({ items });
    await expect(studentPortalApi.activities(id)).resolves.toEqual({ items });
  });

  it('requests a single group assignment page and validates its recipient label', async () => {
    const assignment = {
      id,
      activityId: id,
      activityCode: 'platform-typing',
      activityName: 'Typing',
      studentId: id,
      studentPersonId: id,
      studentName: 'Ada',
      groupId: null,
      groupName: null,
      config: {},
      completion: null,
      opensAt: null,
      dueAt: null,
      createdAt: header.now,
    };
    const page = { items: [assignment], offset: 50, limit: 50, nextOffset: null };
    const request = vi.mocked(coreAdminHttp.request).mockResolvedValueOnce(page);
    await expect(educationApi.activityAssignments(id, 50, undefined, id)).resolves.toEqual(page);
    expect(request).toHaveBeenCalledExactlyOnceWith(
      `/education/activities/assignments?groupId=${id}&offset=50`,
      expect.objectContaining({ headers: { 'X-Platform-Organization': id } }),
    );
    request.mockResolvedValueOnce({
      ...page,
      offset: 0,
      items: [{ ...assignment, studentName: {} }],
    });
    await expect(educationApi.activityAssignments(id, 0, undefined, id)).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });

  it('sends the selected student to progress queries before paging and rejects a wrong cursor', async () => {
    const from = '2026-11-01';
    const to = '2026-11-06';
    const page = { items: [], from, to, limit: 50, offset: 0, nextOffset: null };
    const request = vi.mocked(coreAdminHttp.request).mockResolvedValueOnce(page);
    const load = () =>
      activityApi.groupProgress(id, id, from, to, 'platform-typing', undefined, 0, id);
    await expect(load()).resolves.toEqual(page);
    const url = new URL(request.mock.calls[0]![0], 'http://localhost');
    expect(url.pathname).toBe(`/education/groups/${id}/activity-progress`);
    expect(url.searchParams.get('studentId')).toBe(id);
    expect(url.searchParams.get('offset')).toBe('0');
    request.mockResolvedValueOnce({ ...page, nextOffset: 0 });
    await expect(load()).rejects.toBeInstanceOf(ApiResponseError);
  });

  it('sends attempt filters to the group endpoint and accepts revoked attempts', async () => {
    const page = {
      items: [
        {
          id,
          personId: id,
          studentId: id,
          name: 'Ada',
          status: 'revoked',
          source: 'browser',
          startedAt: header.now,
          finishedAt: null,
          revokedAt: header.now,
          passed: null,
        },
      ],
      limit: 50,
      offset: 50,
      nextOffset: null,
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(page);
    const signal = new AbortController().signal;
    const filters = { from: '2026-11-01', to: '2026-11-06', studentId: id };
    await expect(
      educationApi.groupActivityResults(id, id, 'platform-typing', 50, signal, filters),
    ).resolves.toEqual(page);
    const [url, config] = vi.mocked(coreAdminHttp.request).mock.calls[0]!;
    const request = new URL(url, 'http://localhost');
    expect(request.pathname).toBe(`/education/groups/${id}/activity-results`);
    expect(Object.fromEntries(request.searchParams)).toEqual({
      activity: 'platform-typing',
      offset: '50',
      ...filters,
    });
    expect(config).toEqual(
      expect.objectContaining({ headers: { 'X-Platform-Organization': id }, signal }),
    );
    await educationApi.groupActivityResults(id, id, 'platform-typing');
    const unfiltered = new URL(
      vi.mocked(coreAdminHttp.request).mock.lastCall![0],
      'http://localhost',
    );
    expect(Object.fromEntries(unfiltered.searchParams)).toEqual({
      activity: 'platform-typing',
      offset: '0',
    });
  });

  it.each([false, true])(
    'sends the student filter and continuation offset to the roster API (group: %s)',
    async (group) => {
      const page = {
        items: [{ id, personId: id, name: 'Маяк & дети', createdAt: header.now }],
        limit: 50,
        offset: 50,
        nextOffset: null,
      };
      vi.mocked(coreAdminHttp.request).mockResolvedValue(page);
      const signal = new AbortController().signal;
      const search = '  Маяк & дети  ';
      await expect(
        group
          ? educationApi.groupStudents(id, id, 50, signal, search)
          : educationApi.students(id, 50, signal, search),
      ).resolves.toEqual(page);
      const request = vi.mocked(coreAdminHttp.request).mock.calls[0]!;
      const url = new URL(request[0], 'http://localhost');
      expect(url.pathname).toBe(group ? `/education/groups/${id}/students` : '/education/students');
      expect(url.searchParams.get('q')).toBe('Маяк & дети');
      expect(url.searchParams.get('offset')).toBe('50');
      expect(request[1]).toEqual(
        expect.objectContaining({ headers: { 'X-Platform-Organization': id }, signal }),
      );
    },
  );

  it('creates and moves a private note in the account time zone and rejects malformed notes', async () => {
    const note = {
      kind: 'note' as const,
      title: 'Plan',
      noteText: 'Text',
      startsAt: '2026-11-06T09:00:00Z',
      endsAt: '2026-11-06T10:00:00Z',
    };
    const request = vi.mocked(coreAdminHttp.request);
    request.mockResolvedValueOnce({ ...note, id, location: '' });
    const saved = await educationApi.createEvent(id, note);
    const [item] = scheduleItems(
      {
        from: header.date,
        to: header.date,
        timezone: header.timezone,
        lessons: [],
        events: [saved],
      },
      { lesson: () => '', event: () => 'Note' },
    );
    expect(item).toMatchObject({ category: 'note', detail: 'Text', movable: true });
    const startsAt = droppedNoteStart(item!, header.timezone, '2026-11-07', 615);
    expect(startsAt).toBe('2026-11-07T05:15:00.000Z');
    expect(droppedNoteStart(item!, header.timezone, '2026-11-07')).toBe('2026-11-07T09:00:00.000Z');
    request.mockResolvedValueOnce({ ...saved, startsAt, endsAt: '2026-11-07T06:15:00.000Z' });
    await educationApi.moveNote(id, id, saved.startsAt, startsAt);
    expect(request).toHaveBeenLastCalledWith(`/education/events/${id}/time`, {
      method: 'PUT',
      headers: { 'X-Platform-Organization': id },
      body: { previousStartsAt: saved.startsAt, startsAt },
    });
    request.mockResolvedValueOnce({ ...saved, noteText: 123 });
    await expect(educationApi.createEvent(id, note)).rejects.toBeInstanceOf(ApiResponseError);
  });

  it('sends both civil dates for calendar activity progress and retains the default read', async () => {
    const progress = {
      typing: { attempts: 0, bestWpm: null, averageAccuracy: null, history: [] },
      logic: { attempts: 0, bestScore: null, history: [] },
      achievements: [],
      completedAssignments: 0,
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(progress);
    const signal = new AbortController().signal;
    await expect(
      activityApi.progress(id, signal, { from: '2026-03-01', to: '2026-03-31' }),
    ).resolves.toEqual(progress);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      '/education/student/activity-progress?from=2026-03-01&to=2026-03-31',
      expect.objectContaining({ headers: { 'X-Platform-Organization': id }, signal }),
    );
    await activityApi.progress(id, signal);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      '/education/student/activity-progress',
      expect.any(Object),
    );
  });

  it('accepts the paginated curriculum catalog and immutable group assignment snapshot', async () => {
    const program = { id, name: 'Program', description: '', version: 1, archivedAt: null };
    const page = { items: [program], limit: 50, offset: 0, nextOffset: null };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(page);
    await expect(educationApi.programs(id)).resolves.toEqual(page);
    const assigned = {
      items: [
        {
          ...program,
          programId: id,
          assignedAt: header.now,
          endedAt: null,
          modules: [
            {
              id,
              name: 'Module',
              version: 1,
              description: '',
              position: 0,
              archivedAt: null,
              lessons: [
                { id, title: 'Lesson', version: 1, description: '', position: 0, archivedAt: null },
              ],
            },
          ],
        },
      ],
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(assigned);
    await expect(educationApi.groupPrograms(id, id)).resolves.toEqual(assigned);
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ items: [program], nextOffset: null });
    await expect(educationApi.programs(id)).rejects.toBeInstanceOf(ApiResponseError);
  });
  it('accepts genuine empty data and carries the explicit organization scope', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValue(null);
    await expect(educationApi.next(id)).resolves.toBeNull();
    expect(coreAdminHttp.request).toHaveBeenCalledWith(
      '/education/lessons/next',
      expect.objectContaining({ headers: { 'X-Platform-Organization': id } }),
    );
  });
  it('rejects a different date or range instead of showing it as the selected day', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      date: '2026-11-05',
      timezone: 'UTC',
      items: [],
    });
    await expect(educationApi.timeline(id, '2026-11-06')).rejects.toBeInstanceOf(ApiResponseError);
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      from: '2026-11-01',
      to: '2026-11-07',
      timezone: 'UTC',
      lessons: [],
      events: [],
    });
    await expect(educationApi.schedule(id, '2026-11-02', '2026-11-08')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });
  it.each([
    { date: '2026-02-30' },
    { timezone: 'not/a-zone' },
    { locale: 'invalid locale' },
    { unreadCount: -1 },
  ])('rejects malformed header fields %j', async (patch) => {
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ ...header, ...patch });
    await expect(educationApi.header(id)).rejects.toBeInstanceOf(ApiResponseError);
  });
  it('rejects path injection before issuing a request', () => {
    expect(() => educationApi.lesson(id, '../../auth/sessions')).toThrow();
    expect(() => educationApi.updateGroup(id, '../../auth/sessions', 'Name')).toThrow();
    expect(() => educationApi.deleteFile(id, '../../auth/sessions')).toThrow();
    expect(() => educationApi.completeLesson(id, '../../auth/sessions')).toThrow();
    expect(coreAdminHttp.request).not.toHaveBeenCalled();
  });
  it('accepts lifecycle fields and rejects malformed archive timestamps', async () => {
    const group = { id, name: 'Group', studentCount: 1, archivedAt: null };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(group);
    await expect(educationApi.group(id, id)).resolves.toEqual(group);
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ ...group, archivedAt: 'not-an-instant' });
    await expect(educationApi.group(id, id)).rejects.toBeInstanceOf(ApiResponseError);
    const lesson = {
      id,
      groupId: id,
      groupName: 'Group',
      title: 'Lesson',
      startsAt: header.now,
      endsAt: header.now,
      location: '',
      status: 'completed',
      studentCount: 1,
      completedAt: header.now,
      cancelledAt: null,
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(lesson);
    await expect(educationApi.lesson(id, id)).resolves.toEqual(lesson);
  });
  it('uses real methods for lifecycle operations', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ updated: true });
    await educationApi.removeGroupStudent(id, id, id);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/groups/${id}/students/${id}`,
      expect.objectContaining({ method: 'DELETE' }),
    );
    await educationApi.transferStudent(id, id, id, id);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/groups/${id}/students/${id}/transfer`,
      expect.objectContaining({ method: 'POST', body: { groupId: id } }),
    );
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      id,
      ...{
        groupId: id,
        groupName: 'Group',
        title: 'Lesson',
        startsAt: header.now,
        endsAt: header.now,
        location: '',
        status: 'completed',
        studentCount: 1,
      },
    });
    await educationApi.completeLesson(id, id);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/lessons/${id}/complete`,
      expect.objectContaining({ method: 'POST' }),
    );
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ id, deleted: true });
    await educationApi.deleteFile(id, id);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/files/${id}`,
      expect.objectContaining({ method: 'DELETE' }),
    );
  });
  it('reads and saves lesson outcomes with real result statuses', async () => {
    const report = {
      id,
      lessonId: id,
      topic: 'Vectors',
      summary: 'Scalar product',
      teacherComment: null,
      updatedAt: header.now,
    };
    const entry = {
      id,
      personId: id,
      name: 'Student',
      status: 'mastered',
      comment: 'Fine',
      updatedAt: null,
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ report, items: [entry] });
    const results = await educationApi.lessonResults(id, id);
    expect(results.report).toEqual(report);
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/lessons/${id}/results`,
      expect.objectContaining({ headers: { 'X-Platform-Organization': id } }),
    );
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      report,
      items: [{ ...entry, status: 'five' }],
    });
    await expect(educationApi.lessonResults(id, id)).rejects.toBeInstanceOf(ApiResponseError);
    vi.mocked(coreAdminHttp.request).mockResolvedValue(report);
    await educationApi.saveLessonReport(id, id, {
      topic: 'Topic',
      summary: 'Summary',
      teacherComment: 'Next',
    });
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/lessons/${id}/report`,
      expect.objectContaining({
        method: 'PUT',
        body: { topic: 'Topic', summary: 'Summary', teacherComment: 'Next' },
      }),
    );
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      id,
      lessonId: id,
      studentId: id,
      status: 'developing',
      comment: null,
      updatedAt: header.now,
    });
    await educationApi.saveLessonResult(id, id, id, { status: 'developing', comment: null });
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/lessons/${id}/results/${id}`,
      expect.objectContaining({ method: 'PUT', body: { status: 'developing', comment: null } }),
    );
  });
  it('builds journal and student card queries and validates responses', async () => {
    const entry = {
      id,
      groupId: id,
      groupName: 'Group',
      title: 'Lesson',
      startsAt: header.now,
      endsAt: header.now,
      location: '',
      status: 'completed',
      studentCount: 1,
      report: null,
      results: [],
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      items: [entry],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    await educationApi.journal(id, id, {
      from: '2026-11-01',
      to: '2026-11-07',
      studentId: id,
      offset: 50,
    });
    expect(coreAdminHttp.request).toHaveBeenLastCalledWith(
      `/education/groups/${id}/journal?from=2026-11-01&to=2026-11-07&studentId=${id}&offset=50`,
      expect.objectContaining({ headers: { 'X-Platform-Organization': id } }),
    );
    const card = {
      id,
      personId: id,
      name: 'Student',
      createdAt: header.now,
      groups: [{ id, name: 'Group', archivedAt: null }],
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValue(card);
    await expect(educationApi.student(id, id)).resolves.toEqual(card);
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      items: [
        {
          lessonId: id,
          title: 'Lesson',
          startsAt: header.now,
          status: 'completed',
          attendance: 'present',
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
      from: '2026-11-01',
      to: '2026-11-07',
    });
    await expect(
      educationApi.studentAttendance(id, id, '2026-11-01', '2026-11-07'),
    ).resolves.toMatchObject({ from: '2026-11-01' });
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      from: '2026-11-01',
      to: '2026-11-07',
      attendance: { present: 2, absent: 1 },
      results: { mastered: 1, developing: 0, needs_support: 1 },
    });
    await expect(
      educationApi.studentProgress(id, id, '2026-11-01', '2026-11-07'),
    ).resolves.toMatchObject({ results: { mastered: 1 } });
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      from: '2026-11-02',
      to: '2026-11-07',
      attendance: { present: 0, absent: 0 },
      results: { mastered: 0, developing: 0, needs_support: 0 },
    });
    await expect(
      educationApi.studentProgress(id, id, '2026-11-01', '2026-11-07'),
    ).rejects.toBeInstanceOf(ApiResponseError);
    vi.mocked(coreAdminHttp.request).mockResolvedValue({
      items: [
        {
          id,
          lessonId: id,
          lessonTitle: 'Lesson',
          startsAt: header.now,
          status: 'mastered',
          comment: 'Nice',
          updatedAt: header.now,
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    await expect(educationApi.studentResults(id, id)).resolves.toMatchObject({
      items: [{ status: 'mastered' }],
    });
  });
});
