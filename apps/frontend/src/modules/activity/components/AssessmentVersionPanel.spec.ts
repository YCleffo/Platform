import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import { NetworkError } from '@/shared/api/errors';
import { formatDate } from '@/shared/formatting/date';
import { activityApi } from '../activityApi';
import { actT } from '../activityI18n';
import AssessmentVersionPanel from './AssessmentVersionPanel.vue';

beforeEach(() => {
  coreAdminSession.set({
    accessToken: 'qa',
    refreshToken: 'qa',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'qa',
  });
});

afterEach(() => {
  vi.restoreAllMocks();
  coreAdminSession.clear();
});

it('distinguishes request failure from no versions, retries and cancels stale version requests', async () => {
  const date = '2026-12-03T09:00:00Z';
  const list = vi
    .spyOn(activityApi, 'listVersions')
    .mockRejectedValueOnce(new NetworkError('INTERNAL'))
    .mockResolvedValueOnce([])
    .mockResolvedValueOnce([
      {
        id: 'v3',
        versionNumber: 3,
        title: 'Quiz',
        instructions: '',
        timeLimitSeconds: null,
        passingScorePercent: 60,
        maxAttempts: 1,
        revealAnswersPolicy: 'never',
        gradingPolicy: 'highest',
        questionsCount: 10,
        attemptsCount: 4,
        createdAt: date,
      },
    ])
    .mockReturnValueOnce(new Promise(() => {}));
  const wrapper = mount(AssessmentVersionPanel, {
    props: { activityId: 'first', organizationId: 'org' },
    global: { plugins: [i18n], directives: { tooltip: () => {} } },
  });
  try {
    await flushPromises();
    expect(wrapper.text()).toContain(i18n.global.t('errors.network'));
    expect(wrapper.text()).not.toContain('INTERNAL');
    expect(wrapper.text()).not.toContain(actT('noVersions'));
    await wrapper
      .findAll('button')
      .find((button) => button.text() === i18n.global.t('common.retry'))!
      .trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain(actT('noVersions'));
    await wrapper.setProps({ activityId: 'second' });
    await flushPromises();
    expect(wrapper.get('li').text()).toContain(formatDate(date, i18n.global.locale.value));
    expect(wrapper.get('li').text()).toContain(actT('versionQuestions'));
    await wrapper.setProps({ organizationId: 'other' });
    expect(list).toHaveBeenLastCalledWith('other', 'second', expect.any(AbortSignal));
    expect(wrapper.find('li').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
  expect(list.mock.lastCall?.[2]?.aborted).toBe(true);
});
