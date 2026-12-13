import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import type { ProgramProgress } from './educationTypes';
import { educationApi } from './api';
import StudentCurriculumProgress from './StudentCurriculumProgress.vue';
import { studentSession } from './student/session';
import { useEducationWorkspace } from './workspace';

const workspace = vi.hoisted(() => ({ organizationId: '', revision: 0 }));
vi.mock('./workspace', () => ({ useEducationWorkspace: vi.fn(() => workspace) }));
vi.mock('./api', () => ({
  educationApi: { myCurriculumProgress: vi.fn(), studentCurriculumProgress: vi.fn() },
}));

function progress(name: string): { programs: ProgramProgress[] } {
  return {
    programs: [
      {
        assignmentId: 'assignment',
        programId: 'program',
        name,
        totalLessons: 3,
        completedLessons: 1,
        percent: 33,
        modules: [],
      },
    ],
  };
}

let wrapper: VueWrapper | undefined;

beforeEach(() => {
  vi.clearAllMocks();
  workspace.organizationId = '';
  studentSession.organizationId = 'student-school';
  coreAdminSession.set({
    accessToken: 'curriculum-session',
    refreshToken: 'refresh',
    sessionId: 'curriculum',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  studentSession.organizationId = '';
  coreAdminSession.clear();
});

describe('curriculum progress organization', () => {
  it('loads personal progress from the student session with no teacher workspace', async () => {
    vi.mocked(educationApi.myCurriculumProgress).mockResolvedValue(progress('My program'));
    wrapper = mount(StudentCurriculumProgress, { global: { plugins: [i18n] } });
    await flushPromises();
    expect(educationApi.myCurriculumProgress).toHaveBeenCalledExactlyOnceWith(
      'student-school',
      expect.any(AbortSignal),
    );
    expect(useEducationWorkspace).not.toHaveBeenCalled();
    expect(educationApi.studentCurriculumProgress).not.toHaveBeenCalled();
    const bar = wrapper.get('[role="progressbar"][aria-label="My program"]');
    expect(bar.attributes('aria-valuenow')).toBe('1');
    expect(bar.attributes('aria-valuemax')).toBe('3');
  });

  it('loads a named student through the teacher workspace and teacher endpoint', async () => {
    workspace.organizationId = 'teacher-school';
    vi.mocked(educationApi.studentCurriculumProgress).mockResolvedValue(
      progress('Assigned program'),
    );
    wrapper = mount(StudentCurriculumProgress, {
      props: { studentId: 'managed-student' },
      global: { plugins: [i18n] },
    });
    await flushPromises();
    expect(educationApi.studentCurriculumProgress).toHaveBeenCalledExactlyOnceWith(
      'teacher-school',
      'managed-student',
      expect.any(AbortSignal),
    );
    expect(educationApi.myCurriculumProgress).not.toHaveBeenCalled();
    const bar = wrapper.get('[role="progressbar"][aria-label="Assigned program"]');
    expect(bar.attributes('aria-valuenow')).toBe('1');
    expect(bar.attributes('aria-valuemax')).toBe('3');
  });
});
