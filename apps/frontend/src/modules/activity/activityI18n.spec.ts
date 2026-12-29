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
  typingPracticeModeLabel,
} from './activityI18n';

const initial = i18n.global.locale.value;
afterEach(() => {
  i18n.global.locale.value = initial;
});

describe('activity labels', () => {
  it.each([
    ['ru', 'Дзен', 'Предложения', 'Цифры и знаки', 'Точность', 'Время', 'Слова'],
    ['en', 'Zen', 'Sentences', 'Numbers and punctuation', 'Accuracy', 'Time', 'Words'],
  ] as const)(
    'distinguishes typing exercises from their timer in %s',
    (locale, zen, sentences, numbers, accuracy, time, words) => {
      i18n.global.locale.value = locale;
      expect(typingPracticeModeLabel('zen', 'time')).toBe(zen);
      expect(typingPracticeModeLabel('words', 'zen')).toBe(zen);
      expect(typingPracticeModeLabel('sentences', 'time')).toBe(sentences);
      expect(typingPracticeModeLabel('numbers', 'time')).toBe(numbers);
      expect(typingPracticeModeLabel('accuracy', 'time')).toBe(accuracy);
      expect(typingPracticeModeLabel('words', 'time')).toBe(time);
      expect(typingPracticeModeLabel('words', 'words')).toBe(words);
    },
  );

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
    expect(typingPracticeModeLabel('custom')).toBe(actT('typingSubmodeCustom'));
    expect(attemptStateLabel('IN_PROGRESS')).toBe(actT('inProgressState'));
    expect(attemptReasonLabel('attempt_started')).toBe(actT('attemptStarted'));
    for (const label of [
      activityStatusLabel,
      activityCategoryLabel,
      questionTypeLabel,
      typingPracticeModeLabel,
      attemptStateLabel,
      attemptReasonLabel,
    ]) {
      expect(label('extension-1')).toContain('(extension-1)');
      expect(label('server says something')).not.toContain('server says something');
    }
  });
});
