import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import type { ActivityAttempt } from '../activityApi';
import TypingArenaPlugin from './TypingArenaPlugin.vue';

const global = { plugins: [i18n] };

describe('TypingArenaPlugin', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-11-27T10:00:00Z'));
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('updates the assigned exercise and free practice labels when the language changes', async () => {
    const original = i18n.global.locale.value;
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        assigned: true,
        exercise: { promptText: '123', mode: 'numbers', submode: 'time', timeLimitSeconds: 30 },
      },
    });
    try {
      for (const [locale, title, zen, focus] of [
        ['ru', 'Цифры и знаки', 'Дзен', 'Фокус'],
        ['en', 'Numbers and punctuation', 'Zen', 'Focus'],
      ] as const) {
        i18n.global.locale.value = locale;
        await wrapper.setProps({ assigned: true });
        expect(wrapper.get('.uact-arena__assigned-banner').text()).toContain(title);
        await wrapper.setProps({ assigned: false });
        const toolbar = wrapper.get('.uact-arena__toolbar');
        expect(toolbar.text()).toContain(zen);
        expect(toolbar.findAll('button').some((button) => button.text() === focus)).toBe(true);
      }
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = original;
    }
  });

  it('highlights errors per character, handles backspace, and auto-submits in words mode', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        exercise: {
          promptText: 'abc def',
          submode: 'words',
          mode: 'words',
          language: 'en',
          timeLimitSeconds: 0,
          wordCount: 2,
        },
      },
    });

    const input = wrapper.get('textarea');
    await input.setValue('ax');
    expect(wrapper.findAll('.uact-char--err')).toHaveLength(1);
    expect(wrapper.findAll('.uact-char--ok')).toHaveLength(1);

    // Backspace clears error
    await input.setValue('a');
    expect(wrapper.findAll('.uact-char--err')).toHaveLength(0);

    // Complete prompt auto-submits
    await input.setValue('abc def');
    expect(wrapper.emitted('submit')).toHaveLength(1);
    const [submission, telemetry] = wrapper.emitted('submit')![0] as [
      Record<string, unknown>,
      Record<string, unknown>,
    ];
    expect(submission.typedText).toBe('abc def');
    expect(telemetry.telemetryVerified).toBe(false);
    expect(telemetry.corrections).toBe(1);
  });

  it('ignores intermediate IME composition and commits final text once', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        exercise: {
          promptText: 'привет',
          submode: 'words',
          mode: 'words',
          language: 'ru',
          timeLimitSeconds: 0,
        },
      },
    });

    const input = wrapper.get('textarea');
    await input.trigger('compositionstart');
    input.element.value = 'прX';
    input.element.dispatchEvent(new InputEvent('input', { bubbles: true, isComposing: true }));
    await flushPromises();
    expect(wrapper.findAll('.uact-char--err')).toHaveLength(0);

    input.element.value = 'привет';
    await input.trigger('compositionend');
    await flushPromises();
    expect(wrapper.emitted('submit')).toHaveLength(1);
  });

  it('finishes time-mode session automatically when countdown reaches 0', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        exercise: {
          promptText: 'one two three four five',
          submode: 'time',
          mode: 'words',
          language: 'en',
          timeLimitSeconds: 15,
        },
      },
    });

    const input = wrapper.get('textarea');
    await input.setValue('one');
    await vi.advanceTimersByTimeAsync(15100);
    await flushPromises();

    expect(wrapper.emitted('submit')).toHaveLength(1);
  });

  it('lets Tab and Shift+Tab move focus without restarting the current exercise', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: { exercise: { promptText: 'abc def', submode: 'words', mode: 'words' } },
    });
    const input = wrapper.get('textarea');
    await input.setValue('ab');
    for (const shiftKey of [false, true]) {
      const event = new KeyboardEvent('keydown', {
        key: 'Tab',
        shiftKey,
        bubbles: true,
        cancelable: true,
      });
      input.element.dispatchEvent(event);
      expect(event.defaultPrevented).toBe(false);
    }
    expect(wrapper.emitted('restart')).toBeUndefined();
    expect(input.element.value).toBe('ab');
  });

  it('tracks the next key without injecting input and retains the draft across records navigation', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        exercise: { promptText: 'a0B', submode: 'words', mode: 'words', language: 'en' },
        config: { mode: 'words', submode: 'words', timeLimitSeconds: 60 },
        history: [
          {
            id: 'recent',
            metrics: { wpm: 10, accuracy: 80, mode: 'words' },
            completedAt: '2026-11-27T00:00:00Z',
          },
        ],
        summary: {
          totalAttempts: 42,
          completedAttempts: 42,
          passedAttempts: 42,
          averagePercentage: 80,
          bestPercentage: 100,
          typingResultCount: 42,
          typingBestWpm: 93,
          typingBestAccuracy: 100,
          typingAverageWpm: 40,
          currencyBalance: 25,
        },
      },
    });
    try {
      const input = wrapper.get('textarea');
      expect(wrapper.get('[data-key-code="KeyA"]').classes()).toContain(
        'typing-keyboard__key--next',
      );
      await input.trigger('keydown', { code: 'KeyA', key: 'a' });
      expect(wrapper.get('[data-key-code="KeyA"]').classes()).toContain(
        'typing-keyboard__key--pressed',
      );
      expect(input.element.value).toBe('');
      await input.setValue('a');
      expect(wrapper.get('[data-key-code="Digit0"]').classes()).toContain(
        'typing-keyboard__key--next',
      );
      const tabs = wrapper.findAll('[role="tab"]');
      await tabs[1]!.trigger('click');
      expect(wrapper.get('.uact-arena__history .app-metric-grid').text()).toContain('93');
      expect(wrapper.get('.uact-arena__history .app-metric-grid').text()).toContain('42');
      expect(wrapper.get('.uact-arena__history .app-metric-grid').text()).toContain('25');
      await wrapper.setProps({ historyLoading: true });
      expect(wrapper.find('[data-typing-stat="best"]').exists()).toBe(false);
      await wrapper.setProps({
        historyLoading: false,
        summary: { ...wrapper.props('summary')!, typingResultCount: 43, typingBestWpm: 120 },
      });
      expect(wrapper.get('[data-typing-stat="best"] strong').text()).toBe('120');
      expect(wrapper.get('[data-typing-stat="total"] strong').text()).toBe('43');
      await tabs[0]!.trigger('click');
      expect(wrapper.get('textarea').element.value).toBe('a');
      expect(wrapper.emitted('restart')).toBeUndefined();
      expect(wrapper.emitted('submit')).toBeUndefined();
      const keyboardToggle = wrapper.get(
        'button[aria-label="' + i18n.global.t('activity.typingHideKeyboard') + '"]',
      );
      await keyboardToggle.trigger('click');
      expect(wrapper.find('.typing-keyboard').exists()).toBe(false);
      expect(wrapper.get('textarea').element.value).toBe('a');
      await wrapper
        .get('button[aria-label="' + i18n.global.t('activity.typingShowKeyboard') + '"]')
        .trigger('click');
    } finally {
      wrapper.unmount();
    }
  });

  it('requests a server exercise for Python and a server-owned repeat', async () => {
    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: { exercise: { promptText: 'abc', submode: 'words', mode: 'words', language: 'ru' } },
    });
    try {
      await wrapper
        .findAll('[role="tab"]')
        .find((tab) => tab.text().includes('Python'))!
        .trigger('click');
      const config = wrapper.emitted('restart')?.[0]?.[0];
      expect(config).toMatchObject({ mode: 'python', submode: 'words', language: 'en' });
      const restart = wrapper
        .findAll('button')
        .find((button) => button.text() === i18n.global.t('activity.typingRestart'))!;
      await restart.trigger('click');
      expect(wrapper.emitted('repeat')).toHaveLength(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('locks mode controls when assigned and renders results screen with SVG chart', async () => {
    const evaluatedAttempt: ActivityAttempt = {
      id: 'att-1',
      activityId: 'act-1',
      versionId: 'ver-1',
      assignmentId: 'asgn-1',
      participantPersonId: 'per-1',
      state: 'EVALUATED',
      revision: 2,
      seed: 1,
      pluginCode: 'platform-typing',
      activityTitle: 'Typing Arena',
      config: { language: 'en', submode: 'time' },
      exercise: {
        promptText: 'hello world',
        submode: 'time',
        language: 'en',
        timeLimitSeconds: 15,
      },
      answers: { typedText: 'hello world' },
      telemetry: {},
      evaluation: {
        rawScore: 55,
        maxScore: 55,
        percentage: 100,
        passed: true,
        telemetryVerified: false,
        metrics: {
          wpm: 55,
          rawWpm: 58,
          cpm: 275,
          accuracy: 100,
          consistency: 94,
          errorCount: 0,
          elapsedSeconds: 15,
          wpmSamples: [
            { second: 1, wpm: 50, rawWpm: 52, errors: 0 },
            { second: 2, wpm: 55, rawWpm: 58, errors: 0 },
          ],
        },
      },
      rawScore: 55,
      maxScore: 55,
      percentage: 100,
      passed: true,
      startedAt: null,
      expiresAt: null,
      submittedAt: null,
      evaluatedAt: null,
      reviewNotes: null,
    };

    const wrapper = mount(TypingArenaPlugin, {
      global,
      props: {
        exercise: evaluatedAttempt.exercise,
        attempt: evaluatedAttempt,
        readonly: true,
        assigned: true,
      },
    });

    expect(wrapper.find('.uact-arena__toolbar').exists()).toBe(false);
    expect(wrapper.find('.uact-arena__results').exists()).toBe(true);
    expect(wrapper.find('svg.app-time-series__svg').exists()).toBe(true);
    expect(wrapper.text()).toContain('55');
    expect(wrapper.text()).toContain('275');

    await wrapper.setProps({
      attempt: {
        ...evaluatedAttempt,
        evaluation: { metrics: { accuracy: 100, speedMeasured: false, estimatedWpm: 16 } },
      },
    });
    expect(wrapper.text()).toContain(i18n.global.t('activity.typingSpeedUnconfirmed'));
    expect(wrapper.text()).toContain('16');
    expect(wrapper.find('svg.app-time-series__svg').exists()).toBe(false);
    await wrapper.setProps({
      attempt: {
        ...evaluatedAttempt,
        evaluation: { metrics: { accuracy: 100, speedMeasured: false } },
      },
    });
    expect(wrapper.text()).toContain(i18n.global.t('activity.typingSpeedUnconfirmed'));
    expect(wrapper.text()).not.toContain('55');
    await wrapper.setProps({
      attempt: {
        ...evaluatedAttempt,
        evaluation: {
          metrics: {
            speedMeasured: false,
            estimatedWpm: null,
            accuracy: 100,
            totalTypedChars: 300,
            elapsedSeconds: 1.5,
            incentiveCurrency: 0,
          },
        },
      },
    });
    expect(wrapper.text()).toContain(i18n.global.t('activity.typingNoSpeed'));
    expect(wrapper.text()).toContain(i18n.global.t('activity.typingEstimateNote'));
    expect(wrapper.text()).toMatch(/темп|pace/i);
    expect(wrapper.text()).not.toContain('2400');
    expect(wrapper.find('svg.app-time-series__svg').exists()).toBe(false);
  });
});
