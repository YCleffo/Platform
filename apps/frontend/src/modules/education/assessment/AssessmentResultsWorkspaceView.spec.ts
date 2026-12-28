import { createActivityWorkspacePinia } from '@/test/activityWorkspace';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { coreAdminSession } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import {
  activityApi,
  type ActivityAttempt,
  type ActivityItem,
  type ActivityAttemptSummary,
} from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import AssessmentResultsWorkspaceView from './AssessmentResultsWorkspaceView.vue';

vi.mock('../workspace', () => ({ useEducationWorkspace: () => ({ organizationId: 'org' }) }));

const attempt = {
  id: 'second',
  activityId: 'activity',
  activityTitle: 'Selected result',
  pluginCode: 'platform-assessment',
  canReview: true,
  evaluation: {},
  passed: true,
  percentage: 100,
  state: 'EVALUATED',
  resultsPublished: true,
  submittedAt: '2026-12-03T09:00:00Z',
} as ActivityAttempt;

beforeEach(() => {
  coreAdminSession.set({
    accessToken: 'qa-access',
    refreshToken: 'qa-refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'qa-session',
  });
  createActivityWorkspacePinia();
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  vi.spyOn(activityApi, 'listModules').mockResolvedValue({
    items: [{ code: 'platform-assessment', enabled: true, available: true }],
    canManage: false,
  });
  vi.spyOn(activityApi, 'getActivity').mockResolvedValue({
    id: 'activity',
    pluginCode: 'platform-assessment',
    title: 'Test',
  } as ActivityItem);
  vi.spyOn(activityApi, 'listActivityAttempts').mockResolvedValue({
    offset: 0,
    limit: 50,
    nextOffset: null,
    items: [
      {
        id: 'first',
        participantName: '',
        state: 'PENDING_REVIEW',
        passed: null,
        percentage: null,
      },
      {
        id: 'second',
        participantName: 'Second',
        state: 'EVALUATED',
        passed: true,
        percentage: 100,
      },
    ] as ActivityAttemptSummary[],
  });
});

afterEach(() => {
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

function resultsRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: AssessmentResultsWorkspaceView },
      {
        path: '/assessments/:id/attempts/:attemptId',
        name: 'education-assessment-attempt-result',
        component: AssessmentResultsWorkspaceView,
      },
      { path: '/assessments', name: 'education-assessments', component: { template: '<div />' } },
    ],
  });
}

async function render() {
  const router = resultsRouter();
  await router.push('/');
  const wrapper = mount(AssessmentResultsWorkspaceView, {
    props: { assessmentId: 'activity', attemptId: 'first' },
    global: {
      plugins: [i18n, router],
      directives: { tooltip: () => {} },
    },
  });
  await flushPromises();
  return wrapper;
}

it('pages reviewable attempts and restarts server-side filtering without reloading the selected result', async () => {
  const attemptRequest = vi
    .spyOn(activityApi, 'getAttempt')
    .mockResolvedValue({ ...attempt, id: 'first' });
  const list = vi
    .mocked(activityApi.listActivityAttempts)
    .mockImplementation(async (_, __, params) => ({
      items: [
        {
          id: 'first',
          activityId: 'activity',
          versionId: 'version',
          versionNumber: 1,
          assignmentId: null,
          participantPersonId: 'learner',
          participantName: 'First',
          state: 'PENDING_REVIEW',
          rawScore: null,
          maxScore: null,
          percentage: null,
          passed: null,
          startedAt: null,
          submittedAt: null,
          evaluatedAt: null,
          resultsPublishedAt: null,
          reviewNotes: null,
          requiresManualReview: true,
        },
      ],
      offset: params?.offset ?? 0,
      limit: 50,
      nextOffset: params?.offset ? null : 50,
    }));
  const wrapper = await render();
  try {
    wrapper.getComponent(AppPagination).vm.$emit('update:offset', 50);
    await flushPromises();
    expect(list.mock.lastCall?.[2]).toMatchObject({ offset: 50, limit: 50 });
    wrapper.getComponent(AppTabs).vm.$emit('update:modelValue', 'PENDING_REVIEW');
    await flushPromises();
    expect(list.mock.lastCall?.[2]).toMatchObject({
      state: 'PENDING_REVIEW',
      offset: 0,
      limit: 50,
    });
    expect(list).toHaveBeenCalledTimes(3);
    expect(activityApi.getActivity).toHaveBeenCalledTimes(1);
    expect(attemptRequest).toHaveBeenCalledTimes(1);
  } finally {
    wrapper.unmount();
  }
});

it('keeps status badges consistent and discards the previous selection even when transport ignores abort', async () => {
  let resolveFirst!: (value: ActivityAttempt) => void;
  const pending = new Promise<ActivityAttempt>((resolve) => {
    resolveFirst = resolve;
  });
  const get = vi
    .spyOn(activityApi, 'getAttempt')
    .mockReturnValueOnce(pending)
    .mockResolvedValue(attempt);
  const wrapper = await render();
  try {
    expect(wrapper.get('.edu-attempt-item strong').text()).toBe(
      i18n.global.t('common.nameMissing'),
    );
    expect(wrapper.get('.edu-attempt-list').text()).toContain('Second');
    expect(wrapper.get('.edu-attempt-list .app-badge--warning').text()).toBe(
      actT('manualReviewBadge'),
    );
    expect(wrapper.get('.edu-attempt-list .app-badge--success').text()).toContain('100');
    const entries = wrapper.findAll('.edu-attempt-list button');
    expect(entries).toHaveLength(2);
    await entries[1]!.trigger('click');
    await flushPromises();
    expect(wrapper.vm.$route.params).toEqual({ id: 'activity', attemptId: 'second' });
    await wrapper.setProps({ attemptId: 'second' });
    await flushPromises();
    expect(entries[0]!.attributes('aria-current')).toBeUndefined();
    expect(entries[1]!.attributes('aria-current')).toBe('true');
    expect(get.mock.calls[0]?.[2]?.aborted).toBe(true);
    expect(get).toHaveBeenCalledTimes(2);
    resolveFirst({ ...attempt, id: 'first', activityTitle: 'Old assessment' });
    await flushPromises();
    expect(wrapper.get('.uact-result-panel h2').text()).toBe('Selected result');
    expect(
      wrapper.get('.uact-result-panel .app-page-header__status .app-badge--success').text(),
    ).toBe(actT('passedBadge'));
  } finally {
    wrapper.unmount();
  }
});

it('shows translated reasons and transitions in result history', async () => {
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue({
    ...attempt,
    id: 'first',
    resultHistory: [
      {
        id: 'grade-1',
        actorPersonId: null,
        createdAt: '2026-12-03T09:00:00Z',
        reason: 'regrade',
        fromState: 'PENDING_REVIEW',
        toState: 'EVALUATED',
        metadata: { previousScore: 2, newScore: 5 },
      },
    ],
  });
  const wrapper = await render();
  try {
    const history = wrapper.get('.uact-result-panel__history').text();
    expect(history).toContain(actT('regraded'));
    expect(history).toContain(`${actT('manualReviewBadge')} → ${actT('evaluatedTab')}`);
    expect(history).toContain('2 → 5');
  } finally {
    wrapper.unmount();
  }
});

it('reviews a retained submission directly without re-opening the trashed definition', async () => {
  vi.mocked(activityApi.getActivity).mockRejectedValue(
    new ApiError(404, 'activity_not_found', 'Gone'),
  );
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue({
    ...attempt,
    id: 'first',
    state: 'PENDING_REVIEW',
  });
  const wrapper = await render();
  try {
    expect(wrapper.get('h1').text()).toContain('Selected result');
    expect(wrapper.find('.uact-result-panel').exists()).toBe(true);
    expect(wrapper.find('.edu-results-workspace__sidebar').exists()).toBe(false);
    expect(activityApi.listActivityAttempts).not.toHaveBeenCalled();
  } finally {
    wrapper.unmount();
  }
});

it('does not grant review of a retained submission to a read-only participant', async () => {
  vi.mocked(activityApi.getActivity).mockRejectedValue(
    new ApiError(404, 'activity_not_found', 'Gone'),
  );
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue({
    ...attempt,
    id: 'first',
    canReview: false,
  });
  const wrapper = await render();
  try {
    expect(activityApi.getAttempt).toHaveBeenCalledTimes(1);
    expect(wrapper.find('.uact-result-panel').exists()).toBe(false);
    expect(activityApi.listActivityAttempts).not.toHaveBeenCalled();
  } finally {
    wrapper.unmount();
  }
});

it('does not render a result from an unrelated activity', async () => {
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue({
    ...attempt,
    id: 'first',
    activityId: 'other',
  });
  const wrapper = await render();
  try {
    expect(wrapper.find('.uact-result-panel').exists()).toBe(false);
    expect(wrapper.get('.app-error').text()).toContain(actT('loadError'));
  } finally {
    wrapper.unmount();
  }
});

const gradedAttempt: ActivityAttempt = {
  ...attempt,
  id: 'first',
  revision: 3,
  resultsPublished: false,
  evaluation: {
    breakdown: [{ questionId: 'q', pointsEarned: 1, maxPoints: 1, comment: 'Original' }],
  },
};

it('rejects empty and invalid scores, preserves zero and clears deleted comments explicitly', async () => {
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue(gradedAttempt);
  const review = vi.spyOn(activityApi, 'reviewAttempt').mockResolvedValue({
    ...gradedAttempt,
    revision: 4,
    resultsPublished: true,
    evaluation: { breakdown: [{ questionId: 'q', pointsEarned: 0, maxPoints: 1, comment: null }] },
  });
  const wrapper = await render();
  try {
    const score = wrapper.get('#attempt-score-q');
    const publish = wrapper.get('.uact-result-panel__actions button');
    for (const invalid of ['', '2', '-1', '0.001']) {
      await score.setValue(invalid);
      await publish.trigger('click');
      await flushPromises();
      expect(score.attributes('aria-invalid')).toBe('true');
      expect(review).not.toHaveBeenCalled();
    }
    await score.setValue('0');
    await wrapper.get('#attempt-comment-q').setValue('');
    await publish.trigger('click');
    await flushPromises();
    expect(review).toHaveBeenCalledExactlyOnceWith(
      'org',
      'first',
      expect.objectContaining({
        revision: 3,
        publish: true,
        questionReviews: [{ questionId: 'q', pointsEarned: 0, comment: '' }],
      }),
    );
    expect(wrapper.text()).toContain(actT('saveReviewSuccess'));
    expect(wrapper.text()).not.toContain(actT('saveDraftReview'));
    await wrapper.get('#attempt-review-notes').setValue('Next');
    expect(wrapper.text()).not.toContain(actT('saveReviewSuccess'));
  } finally {
    wrapper.unmount();
  }
});

it('only changes the selected attempt once a valid review draft has been saved', async () => {
  vi.spyOn(activityApi, 'getAttempt')
    .mockResolvedValueOnce(gradedAttempt)
    .mockResolvedValue(attempt);
  const review = vi
    .spyOn(activityApi, 'reviewAttempt')
    .mockResolvedValue({ ...gradedAttempt, revision: 4 });
  const router = resultsRouter();
  const firstPath = '/assessments/activity/attempts/first';
  const nextPath = '/assessments/activity/attempts/second';
  await router.push(firstPath);
  const wrapper = mount(RouterView, {
    global: { plugins: [i18n, router], directives: { tooltip: () => {} } },
    attachTo: document.body,
  });
  const draft = () =>
    Array.from(
      document.querySelectorAll<HTMLButtonElement>('[role="dialog"]:not([inert]) button'),
    ).find((button) => button.textContent?.trim() === actT('saveDraftAndLeave'));
  try {
    await flushPromises();
    await wrapper.get('#attempt-score-q').setValue('');
    await wrapper.get('#attempt-comment-q').setValue('For this answer');
    await wrapper.get('#attempt-review-notes').setValue('For this attempt');
    const invalid = router.push(nextPath);
    await flushPromises();
    expect(draft()).toBeDefined();
    draft()!.click();
    await invalid;
    expect(router.currentRoute.value.path).toBe(firstPath);
    expect(review).not.toHaveBeenCalled();
    await wrapper.get('#attempt-score-q').setValue('0.5');
    const valid = router.push(nextPath);
    await flushPromises();
    draft()!.click();
    await valid;
    await flushPromises();
    expect(review).toHaveBeenCalledExactlyOnceWith(
      'org',
      'first',
      expect.objectContaining({
        revision: 3,
        publish: false,
        reviewNotes: 'For this attempt',
        questionReviews: [{ questionId: 'q', pointsEarned: 0.5, comment: 'For this answer' }],
      }),
    );
    expect(router.currentRoute.value.path).toBe(nextPath);
    const notes = wrapper.get<HTMLTextAreaElement>('#attempt-review-notes');
    expect(notes.element.value).toBe('');
    await notes.setValue('Already published');
    const back = router.push(firstPath);
    await flushPromises();
    expect(draft()).toBeUndefined();
    const stay = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[role="dialog"]:not([inert]) button'),
    ).find((button) => button.textContent?.trim() === i18n.global.t('common.keepEditing'));
    stay!.click();
    await back;
    expect(router.currentRoute.value.path).toBe(nextPath);
    expect(notes.element.value).toBe('Already published');
  } finally {
    wrapper.unmount();
  }
});

it('does not publish an older saved result or recalculate over an edited review', async () => {
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue(gradedAttempt);
  const publish = vi
    .spyOn(activityApi, 'publishAttemptResults')
    .mockResolvedValue({ ...gradedAttempt, resultsPublished: true });
  const review = vi
    .spyOn(activityApi, 'reviewAttempt')
    .mockRejectedValue(new ApiError(409, 'revision_conflict', 'conflict'));
  const wrapper = await render();
  try {
    const find = (label: string) =>
      wrapper.findAll('button').find((button) => button.text() === label)!;
    await wrapper.get('#attempt-score-q').setValue('0.5');
    await wrapper.get('#attempt-review-notes').setValue('Local text');
    expect(find(actT('publishResultsBtn')).attributes('disabled')).toBeDefined();
    expect(find(actT('regradeBtn')).attributes('disabled')).toBeDefined();
    await find(actT('saveAndPublish')).trigger('click');
    await flushPromises();
    expect(review).toHaveBeenCalledWith(
      'org',
      'first',
      expect.objectContaining({
        questionReviews: [{ questionId: 'q', pointsEarned: 0.5, comment: 'Original' }],
      }),
    );
    expect(publish).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain(actT('reviewConflict'));
    expect(wrapper.get<HTMLTextAreaElement>('#attempt-review-notes').element.value).toBe(
      'Local text',
    );
    const close = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(close);
    expect(close.defaultPrevented).toBe(true);
  } finally {
    wrapper.unmount();
  }
});

it('keeps in-progress attempts read-only even for reviewers', async () => {
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValue({ ...gradedAttempt, state: 'IN_PROGRESS' });
  const wrapper = await render();
  try {
    expect(wrapper.text()).toContain(actT('reviewUnavailable'));
    expect(wrapper.find('.uact-result-panel__actions').exists()).toBe(false);
    expect(wrapper.find('#attempt-score-q').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('submits a review once and ignores its late completion after the reviewer opens the next attempt', async () => {
  const first = { ...attempt, id: 'first' };
  vi.spyOn(activityApi, 'getAttempt').mockResolvedValueOnce(first).mockResolvedValue(attempt);
  let complete!: (result: ActivityAttempt) => void;
  const review = vi.spyOn(activityApi, 'reviewAttempt').mockReturnValue(
    new Promise((resolve) => {
      complete = resolve;
    }),
  );
  const wrapper = await render();
  try {
    const publish = wrapper.get('.uact-result-panel__actions button');
    await Promise.all([publish.trigger('click'), publish.trigger('click')]);
    expect(review).toHaveBeenCalledExactlyOnceWith(
      'org',
      'first',
      expect.objectContaining({ publish: true }),
    );
    await wrapper.setProps({ attemptId: 'second' });
    await flushPromises();
    complete({ ...first, activityTitle: 'Stale review' });
    await flushPromises();
    expect(wrapper.get('.uact-result-panel h2').text()).toBe('Selected result');
    expect(wrapper.find('.uact-success').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});
