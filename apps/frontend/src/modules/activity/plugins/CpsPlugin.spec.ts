import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import ActivityRunnerStage from '../ActivityRunnerStage.vue';
import type { ActivityAttempt } from '../activityApi';
import { actT } from '../activityI18n';

const attempt: ActivityAttempt = {
  id: 'attempt',
  activityId: 'practice',
  versionId: 'v1',
  assignmentId: null,
  participantPersonId: 'person',
  state: 'IN_PROGRESS',
  revision: 1,
  seed: 1,
  pluginCode: 'platform-cps',
  activityTitle: 'CPS',
  config: { mode: 'time', target: 5 },
  exercise: {
    mode: 'time',
    target: 5,
    timeTargets: [1, 5, 10, 15, 20, 30, 45, 60],
    clickTargets: [10, 25, 50, 100, 200],
  },
  answers: {},
  telemetry: {},
  evaluation: {},
  rawScore: null,
  maxScore: null,
  percentage: null,
  passed: null,
  startedAt: null,
  expiresAt: null,
  submittedAt: null,
  evaluatedAt: null,
  reviewNotes: null,
};

function practice(current: ActivityAttempt = attempt) {
  return mount(ActivityRunnerStage, {
    global: { plugins: [i18n] },
    props: {
      attempt: current,
      readonly: false,
      initialAnswers: {},
      saveState: 'idle',
      submitting: false,
      isOnline: true,
      practiceHistory: [],
    },
  });
}

describe('CPS runner', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('starts on the first click and submits once at the exact deadline', async () => {
    const wrapper = practice();
    try {
      await vi.advanceTimersByTimeAsync(6000);
      expect(wrapper.emitted('submit')).toBeUndefined();
      const target = wrapper.get('.cps-practice__target');
      await target.trigger('click');
      expect(wrapper.get('[data-dropdown-trigger]').attributes('disabled')).toBeDefined();
      expect(wrapper.get('[data-tab-value="history"]').attributes('disabled')).toBeDefined();
      await vi.advanceTimersByTimeAsync(4900);
      await target.trigger('click');
      await vi.advanceTimersByTimeAsync(100);
      await vi.advanceTimersByTimeAsync(1000);
      expect(wrapper.emitted('submit')).toEqual([
        [{ answers: { clicks: 2, elapsedMs: 5000 } }, {}],
      ]);
      expect(wrapper.emitted('update:submission')).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });

  it('applies a new goal by starting a new server attempt and keeps assigned settings locked', async () => {
    const wrapper = practice();
    try {
      wrapper.findAllComponents(AppDropdown)[0]!.vm.$emit('update:modelValue', 'clicks');
      await flushPromises();
      wrapper.findAllComponents(AppDropdown)[1]!.vm.$emit('update:modelValue', '50');
      await flushPromises();
      expect(wrapper.get('.cps-practice__target').attributes('disabled')).toBeDefined();
      const apply = wrapper.findAll('button').find((button) => button.text() === actT('cpsApply'));
      await apply!.trigger('click');
      expect(wrapper.emitted('restart')).toEqual([[{ mode: 'clicks', target: 50 }]]);
    } finally {
      wrapper.unmount();
    }
    const assigned = practice({ ...attempt, assignmentId: 'assigned' });
    try {
      expect(assigned.find('[data-dropdown-trigger]').exists()).toBe(false);
    } finally {
      assigned.unmount();
    }
  });

  it('measures through the last click and retries the same result after a connection loss', async () => {
    const wrapper = practice({
      ...attempt,
      exercise: { ...attempt.exercise, mode: 'clicks', target: 10 },
    });
    try {
      const hit = wrapper.get('.cps-practice__target');
      await hit.trigger('click');
      await wrapper.setProps({ isOnline: false });
      for (let i = 0; i < 9; i++) {
        await vi.advanceTimersByTimeAsync(175);
        await hit.trigger('click');
      }
      expect(wrapper.emitted('submit')).toBeUndefined();
      await wrapper.setProps({ isOnline: true });
      const retry = wrapper.findAll('button').find((button) => button.text() === actT('cpsRetry'));
      await retry!.trigger('click');
      expect(wrapper.emitted('submit')).toEqual([
        [{ answers: { clicks: 10, elapsedMs: 1575 } }, {}],
      ]);
    } finally {
      wrapper.unmount();
    }
  });

  it('displays the server result and a separate personal best for each mode', async () => {
    const wrapper = practice();
    try {
      const metrics = { mode: 'time' as const, target: 5, clicks: 42, elapsedMs: 5000, cps: 8.4 };
      await wrapper.setProps({
        attempt: { ...attempt, state: 'EVALUATED', evaluation: { metrics } },
        readonly: true,
        practiceHistory: [{ id: 'first', metrics, completedAt: '2026-12-10T10:00:00Z' }],
        practiceSummary: {
          totalAttempts: 33,
          completedAttempts: 32,
          passedAttempts: 16,
          averagePercentage: 80,
          bestPercentage: 100,
          cpsRecords: [
            { ...metrics, clicks: 60, cps: 12 },
            { mode: 'clicks', target: 25, clicks: 25, elapsedMs: 2500, cps: 10 },
          ],
        },
      });
      expect(wrapper.text()).toContain(actT('cpsResult'));
      expect(wrapper.find('.cps-practice__target').exists()).toBe(false);
      const repeat = wrapper
        .findAll('button')
        .find((button) => button.text() === actT('cpsRepeat'));
      await repeat!.trigger('click');
      expect(wrapper.emitted('repeat')).toHaveLength(1);
      await wrapper.get('[data-tab-value="history"]').trigger('click');
      await flushPromises();
      expect(wrapper.findAll('.app-metric-card__value').map((card) => card.text())).toEqual([
        '12',
        '10',
      ]);
      expect(wrapper.text()).toContain(actT('cpsHistory'));
    } finally {
      wrapper.unmount();
    }
  });

  it('cleans up an interrupted measurement without a delayed submission', async () => {
    const wrapper = practice();
    await wrapper.get('.cps-practice__target').trigger('click');
    wrapper.unmount();
    await vi.advanceTimersByTimeAsync(6000);
    expect(wrapper.emitted('submit')).toBeUndefined();
  });
});
