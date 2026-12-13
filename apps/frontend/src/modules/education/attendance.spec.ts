import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import type { Lesson, Participant } from './educationTypes';
import { educationApi } from './api';
import { useAttendanceMarking } from './attendance';
import { summarizeJournal } from './journal';

const { work, can } = vi.hoisted(() => ({
  work: { organizationId: 'school', revision: 1, header: {}, estimatedNow: vi.fn() },
  can: vi.fn(),
}));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => work }));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => ({ can }) }));
vi.mock('./api', () => ({ educationApi: { attendance: vi.fn(), participants: vi.fn() } }));

const startsAt = '2026-03-08T07:00:00Z';
const lesson: Lesson = {
  id: 'L',
  groupId: 'G',
  groupName: 'Group',
  title: 'Lesson',
  startsAt,
  endsAt: '2026-03-08T08:00:00Z',
  location: '',
  status: 'scheduled',
  studentCount: 2,
};
const person: Participant = { id: 'one', personId: 'person', name: 'One', status: 'pending' };
const other: Participant = { ...person, id: 'two', name: 'Two' };
const update = vi.fn();
const context = ref('group:week1');
let mounted: VueWrapper | undefined;
function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((ok, fail) => {
    resolve = ok;
    reject = fail;
  });
  return { promise, resolve, reject };
}
function mark() {
  let api!: ReturnType<typeof useAttendanceMarking>;
  mounted = mount(
    defineComponent({
      setup() {
        api = useAttendanceMarking(
          () => context.value,
          () => [lesson],
          update,
        );
        return () => h('div');
      },
    }),
  );
  return api;
}
beforeEach(() => {
  vi.useFakeTimers();
  vi.clearAllMocks();
  context.value = 'group:week1';
  can.mockReturnValue(true);
  work.estimatedNow.mockReturnValue(Date.parse(startsAt));
  vi.mocked(educationApi.attendance).mockResolvedValue({ updated: true });
});
afterEach(() => {
  mounted?.unmount();
  vi.useRealTimers();
});

describe('attendance marking', () => {
  it('unlocks at the lesson boundary and checks permission using the server clock', async () => {
    vi.setSystemTime(Date.parse(startsAt) - 1000);
    work.estimatedNow.mockImplementation(Date.now);
    const api = mark();
    expect(api.reason(lesson)).toBe('not-started');
    await vi.advanceTimersByTimeAsync(1000);
    expect(api.reason(lesson)).toBeNull();
    can.mockReturnValue(false);
    expect(api.reason(lesson)).toBe('read-only');
    await api.save(lesson, person, 'present');
    expect(educationApi.attendance).not.toHaveBeenCalled();
    expect(api.reason({ ...lesson, status: 'cancelled' })).toBe('cancelled');
  });

  it('resamples the clock when a background tab becomes visible', async () => {
    vi.setSystemTime(Date.parse(startsAt) - 1000);
    work.estimatedNow.mockImplementation(Date.now);
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    try {
      const api = mark();
      await vi.advanceTimersByTimeAsync(2000);
      expect(api.reason(lesson)).toBe('not-started');
      hidden.mockReturnValue(false);
      document.dispatchEvent(new Event('visibilitychange'));
      expect(api.reason(lesson)).toBeNull();
    } finally {
      hidden.mockRestore();
    }
  });

  it('keeps writes for different cells independent and never queues two writes for one cell', async () => {
    const a = deferred<{ updated: true }>();
    vi.mocked(educationApi.attendance).mockReturnValueOnce(a.promise);
    const api = mark();
    const saving = api.save(lesson, person, 'present');
    expect(api.cell(lesson.id, person.id)?.pending).toBe('present');
    await api.save(lesson, person, 'absent');
    await api.save(lesson, other, 'absent');
    expect(educationApi.attendance).toHaveBeenCalledTimes(2);
    expect(update).toHaveBeenCalledWith(
      lesson.id,
      other.id,
      expect.objectContaining({ status: 'absent' }),
    );
    a.resolve({ updated: true });
    await saving;
    expect(update).toHaveBeenCalledWith(
      lesson.id,
      person.id,
      expect.objectContaining({ status: 'present' }),
    );
  });

  it.each([403, 409, 422])(
    'clears optimistic state after HTTP %i without mutating another cell',
    async (status) => {
      const error = new ApiError(status, 'rejected', 'Rejected');
      vi.mocked(educationApi.attendance).mockRejectedValueOnce(error);
      const api = mark();
      await api.save(lesson, person, 'present');
      expect(api.cell(lesson.id, person.id)).toEqual({ busy: false, error, uncertain: false });
      expect(update).not.toHaveBeenCalled();
    },
  );

  it('reads back an unknown write before retry and rejects side effects from an old week', async () => {
    vi.mocked(educationApi.attendance).mockRejectedValueOnce(new Error('Timed out'));
    vi.mocked(educationApi.participants).mockRejectedValueOnce(new Error('Offline'));
    const api = mark();
    await api.save(lesson, person, 'present');
    expect(api.cell(lesson.id, person.id)?.uncertain).toBe(true);
    await api.save(lesson, person, 'absent');
    expect(educationApi.attendance).toHaveBeenCalledTimes(1);
    vi.mocked(educationApi.participants).mockResolvedValueOnce({
      items: [{ ...person, status: 'present' }],
    });
    await api.reconcile(lesson, person);
    expect(educationApi.participants).toHaveBeenLastCalledWith(
      'school',
      lesson.id,
      undefined,
      true,
    );
    expect(update).toHaveBeenCalledWith(lesson.id, person.id, { ...person, status: 'present' });

    update.mockClear();
    const old = deferred<{ updated: true }>();
    vi.mocked(educationApi.attendance).mockReturnValueOnce(old.promise);
    const saving = api.save(lesson, other, 'absent');
    context.value = 'group:week2';
    old.reject(new Error('Late failure'));
    await saving;
    await flushPromises();
    expect(api.cell(lesson.id, other.id)).toBeUndefined();
    expect(update).not.toHaveBeenCalled();
  });
});

it('counts actual marks, not lesson results, and does not infer an absence from pending', () => {
  const result = { name: 'One', studentId: 'one', comment: null };
  expect(
    summarizeJournal([
      { ...result, status: 'mastered', attendance: 'pending' },
      { ...result, status: 'pending', attendance: 'present' },
      { ...result, status: 'needs_support', attendance: 'absent' },
    ]),
  ).toEqual({ present: 1, absences: 1, mastered: 1, needsSupport: 1, recorded: 2, percent: 50 });
  expect(summarizeJournal([{ ...result, status: 'mastered' }]).percent).toBeNull();
});
