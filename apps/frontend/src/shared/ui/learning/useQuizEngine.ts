import { computed, reactive, ref, watch } from 'vue';
import type { QuizActivityData, QuizResult } from './types';

export interface QuizEngineOptions {
  quiz: () => QuizActivityData;
  disabled: () => boolean;
  initialAnswers: () => Record<string, string | string[]> | undefined;
  onChange: (answers: Record<string, string | string[]>) => void;
  onComplete: (result: QuizResult) => void;
}

export function useQuizEngine(options: QuizEngineOptions) {
  const answers = reactive<Record<string, string | string[]>>({});
  const isChecked = ref(false);
  const result = ref<QuizResult | null>(null);

  function initializeAnswers(): void {
    isChecked.value = false;
    result.value = null;
    options.quiz().questions.forEach((q) => {
      const initial = options.initialAnswers();
      if (initial && initial[q.id] !== undefined) {
        answers[q.id] = initial[q.id]!;
        return;
      }
      if (q.type === 'single_choice') {
        answers[q.id] = '';
      } else if (q.type === 'multi_choice') {
        answers[q.id] = [];
      } else if (q.type === 'ordering') {
        answers[q.id] = q.options.map((o) => o.id);
      }
    });
  }

  watch(options.quiz, initializeAnswers, { immediate: true });

  function emitChange(): void {
    options.onChange({ ...answers });
  }
  function blocked(): boolean {
    return isChecked.value || options.disabled();
  }

  function selectSingleChoice(questionId: string, optionId: string): void {
    if (blocked()) return;
    answers[questionId] = optionId;
    emitChange();
  }

  function toggleMultiChoice(questionId: string, optionId: string): void {
    if (blocked()) return;
    const current = Array.isArray(answers[questionId])
      ? [...(answers[questionId] as string[])]
      : [];
    const idx = current.indexOf(optionId);
    if (idx >= 0) {
      current.splice(idx, 1);
    } else {
      current.push(optionId);
    }
    answers[questionId] = current;
    emitChange();
  }

  function reorderItem(questionId: string, from: number, to: number): void {
    if (blocked() || from === to) return;
    const current = Array.isArray(answers[questionId])
      ? [...(answers[questionId] as string[])]
      : [];
    const item = current.splice(from, 1)[0];
    if (item) {
      current.splice(to, 0, item);
      answers[questionId] = current;
      emitChange();
    }
  }

  function moveItem(questionId: string, index: number, direction: 'up' | 'down'): void {
    if (blocked()) return;
    const current = Array.isArray(answers[questionId])
      ? [...(answers[questionId] as string[])]
      : [];
    const targetIndex = direction === 'up' ? index - 1 : index + 1;
    if (targetIndex < 0 || targetIndex >= current.length) return;
    const temp = current[index];
    const target = current[targetIndex];
    if (temp && target) {
      current[index] = target;
      current[targetIndex] = temp;
      answers[questionId] = current;
      emitChange();
    }
  }

  function checkAnswers(): void {
    let score = 0;
    const totalPoints = options.quiz().questions.length;
    const evaluations = options.quiz().questions.map((q) => {
      const userAns = answers[q.id];
      let correct = false;

      if (q.type === 'single_choice') {
        correct = userAns === q.correctAnswer;
      } else if (q.type === 'multi_choice') {
        const userArr = Array.isArray(userAns) ? userAns : [];
        const correctArr = Array.isArray(q.correctAnswer) ? q.correctAnswer : [q.correctAnswer];
        correct =
          userArr.length === correctArr.length &&
          userArr.every((id) => correctArr.includes(id)) &&
          correctArr.every((id) => userArr.includes(id));
      } else if (q.type === 'ordering') {
        const userArr = Array.isArray(userAns) ? userAns : [];
        const correctArr = Array.isArray(q.correctAnswer) ? q.correctAnswer : [];
        correct =
          userArr.length === correctArr.length &&
          userArr.every((id, idx) => id === correctArr[idx]);
      }

      if (correct) {
        score += 1;
      }

      return {
        questionId: q.id,
        correct,
        userAnswer: userAns ?? '',
        correctAnswer: q.correctAnswer,
        explanation: q.explanation,
      };
    });

    const percent = totalPoints > 0 ? Math.round((score / totalPoints) * 100) : 100;
    const passThreshold = options.quiz().passingScorePercent ?? 70;
    const passed = percent >= passThreshold;

    const res: QuizResult = {
      score,
      totalPoints,
      percent,
      passed,
      questionResults: evaluations,
    };

    result.value = res;
    isChecked.value = true;
    options.onComplete(res);
  }

  function resetQuiz(): void {
    initializeAnswers();
  }

  const canSubmit = computed(() => {
    return options.quiz().questions.every((q) => {
      const ans = answers[q.id];
      if (q.type === 'single_choice') return typeof ans === 'string' && ans.length > 0;
      if (q.type === 'multi_choice') return Array.isArray(ans) && ans.length > 0;
      if (q.type === 'ordering') return Array.isArray(ans) && ans.length === q.options.length;
      return false;
    });
  });

  return {
    answers,
    isChecked,
    result,
    canSubmit,
    initializeAnswers,
    selectSingleChoice,
    toggleMultiChoice,
    reorderItem,
    moveItem,
    checkAnswers,
    resetQuiz,
  };
}
