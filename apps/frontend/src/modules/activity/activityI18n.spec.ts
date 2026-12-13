import { afterEach, describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import {
  actT,
  activityCategoryLabel,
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
