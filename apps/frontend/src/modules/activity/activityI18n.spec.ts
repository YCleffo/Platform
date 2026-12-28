import { afterEach, describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import {
  actT,
  activityCategoryLabel,
  activityCount,
  activityStatusLabel,
  attemptReasonLabel,
  attemptStateLabel,
  questionTypeLabel,
  typingSubmodeLabel,
} from './activityI18n';

const initial = i18n.global.locale.value;
afterEach(() => {
  i18n.global.locale.value = initial;
});

describe('activity labels', () => {
  it('uses the account locale for plural endings and decimal points', () => {
    i18n.global.locale.value = 'ru';
    expect(activityCount('points', 1)).toBe('1 балл');
    expect(activityCount('points', 0.25)).toBe('0,25 балла');
    expect(activityCount('questions', 2)).toBe('2 вопроса');
    expect(activityCount('questions', 11)).toBe('11 вопросов');
    expect(activityCount('questions', 21)).toBe('21 вопрос');
    i18n.global.locale.value = 'en';
    expect(activityCount('points', 1)).toBe('1 point');
    expect(activityCount('points', 0.25)).toBe('0.25 points');
    expect(activityCount('questions', 2)).toBe('2 questions');
  });
  it.each(['ru', 'en'] as const)('keeps codes identifiable and labels readable in %s', (locale) => {
    i18n.global.locale.value = locale;
    expect(activityStatusLabel('PUBLISHED')).toBe(actT('statusPUBLISHED'));
    expect(activityCategoryLabel('typing')).toBe(actT('category_typing'));
    expect(questionTypeLabel('true_false')).toBe(actT('questionType_true_false'));
    expect(typingSubmodeLabel('custom')).toBe(actT('typingSubmodeCustom'));
    expect(attemptStateLabel('IN_PROGRESS')).toBe(actT('inProgressState'));
    expect(attemptReasonLabel('attempt_started')).toBe(actT('attemptStarted'));
    for (const label of [
      activityStatusLabel,
      activityCategoryLabel,
      questionTypeLabel,
      typingSubmodeLabel,
      attemptStateLabel,
      attemptReasonLabel,
    ]) {
      expect(label('extension-1')).toContain('(extension-1)');
      expect(label('server says something')).not.toContain('server says something');
    }
  });
});
