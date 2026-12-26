import type { Ref } from 'vue';
import type {
  AssessmentQuestion,
  AssessmentOption,
  QuestionType,
} from '@/modules/activity/assessmentTypes';

let uidCounter = 0;

export function nextId(prefix: string): string {
  uidCounter += 1;
  return `${prefix}_${Date.now()}_${uidCounter}_${Math.random().toString(36).slice(2, 6)}`;
}

export interface AssessmentQuestionActions {
  addQuestion(type: QuestionType): void;
  setQuestionMedia(question: AssessmentQuestion, kind: string): void;
  updateQuestionMediaUrl(question: AssessmentQuestion, url: string | number): void;
  updateQuestionPoints(question: AssessmentQuestion, value: string | number): void;
  updateQuestionTopic(question: AssessmentQuestion, value: string | number): void;
  setFinal(question: AssessmentQuestion, final: boolean): void;
  updateQuestionPrompt(question: AssessmentQuestion, value: string | number): void;
  updateQuestionExplanation(question: AssessmentQuestion, value: string | number): void;
  duplicateQuestion(index: number): void;
  removeQuestion(index: number): void;
  moveQuestion(index: number, direction: -1 | 1): void;
  addOption(question: AssessmentQuestion): void;
  removeOption(question: AssessmentQuestion, optIndex: number): void;
  toggleMultiOption(question: AssessmentQuestion, optId: string): void;
  syncMatchingAnswerKey(question: AssessmentQuestion): void;
  addPair(question: AssessmentQuestion): void;
  removePair(question: AssessmentQuestion, idx: number): void;
  syncOrderingAnswerKey(question: AssessmentQuestion): void;
  addOrderingItem(question: AssessmentQuestion): void;
  removeOrderingItem(question: AssessmentQuestion, idx: number): void;
  moveOrderingItem(question: AssessmentQuestion, idx: number, dir: -1 | 1): void;
}

export function syncMatchingAnswerKey(question: AssessmentQuestion): void {
  const map: Record<string, string> = {};
  for (const pair of question.pairs ?? []) {
    const left = pair.left.trim();
    if (left !== '') {
      map[left] = pair.right.trim();
    }
  }
  question.answerKey = map;
}

export function syncOrderingAnswerKey(question: AssessmentQuestion): void {
  question.answerKey = [...(question.items ?? [])];
}

export function cloneAssessmentQuestion(
  source: Omit<AssessmentQuestion, 'id'>,
): AssessmentQuestion {
  const optionIds = new Map<string, string>();
  const options: AssessmentOption[] | undefined = source.options?.map((option) => {
    const id = nextId('opt');
    optionIds.set(option.id, id);
    return { id, label: option.label };
  });

  let answerKey = source.answerKey;
  if (source.type === 'single_choice' && typeof answerKey === 'string') {
    answerKey = optionIds.get(answerKey) ?? options?.[0]?.id;
  } else if (source.type === 'multi_choice' && Array.isArray(answerKey)) {
    answerKey = answerKey.map((key) => optionIds.get(String(key)) ?? String(key));
  } else if (source.type === 'matching' && answerKey && typeof answerKey === 'object') {
    answerKey = { ...(answerKey as Record<string, string>) };
  } else if (source.type === 'ordering' && Array.isArray(answerKey)) {
    answerKey = [...answerKey];
  }

  return {
    ...source,
    id: nextId('q'),
    options,
    answerKey,
    media: source.media ? { ...source.media } : undefined,
    pairs: source.pairs?.map((pair) => ({ ...pair })),
    items: source.items ? [...source.items] : undefined,
  };
}

export function useAssessmentQuestions(
  questions: Ref<AssessmentQuestion[]>,
  isReadOnly: Ref<boolean>,
  quiz = false,
): AssessmentQuestionActions {
  function quizPoints(topic: string, except?: AssessmentQuestion): number {
    const count = questions.value.filter(
      (q) => q !== except && !q.final && q.topic === topic,
    ).length;
    return Math.min(1000, (count + 1) * 100);
  }

  function addQuestion(type: QuestionType): void {
    if (isReadOnly.value || (quiz && (type !== 'single_choice' || questions.value.length >= 100)))
      return;
    const newQ: AssessmentQuestion = {
      id: nextId('q'),
      type,
      prompt: '',
      points: 1,
      explanation: '',
    };

    if (quiz) {
      newQ.topic = [...questions.value].reverse().find((q) => !q.final)?.topic ?? '';
      newQ.points = quizPoints(newQ.topic);
      newQ.options = Array.from({ length: 4 }, () => ({ id: nextId('opt'), label: '' }));
    } else if (type === 'single_choice' || type === 'multi_choice') {
      const opt1 = nextId('opt');
      const opt2 = nextId('opt');
      newQ.options = [
        { id: opt1, label: '' },
        { id: opt2, label: '' },
      ];
      newQ.answerKey = type === 'single_choice' ? opt1 : [opt1];
    } else if (type === 'true_false') {
      newQ.answerKey = true;
    } else if (type === 'numeric') {
      newQ.answerKey = 0;
      newQ.tolerance = 0;
    } else if (type === 'short_text') {
      newQ.answerKey = '';
    } else if (type === 'long_text') {
      newQ.answerKey = null;
    } else if (type === 'matching') {
      newQ.pairs = [
        { left: '', right: '' },
        { left: '', right: '' },
      ];
      newQ.answerKey = {};
    } else if (type === 'ordering') {
      newQ.items = ['', ''];
      newQ.answerKey = ['', ''];
    }

    questions.value.push(newQ);
  }

  function setQuestionMedia(question: AssessmentQuestion, kind: string): void {
    question.media =
      kind === 'audio' || kind === 'video' ? { kind, url: question.media?.url ?? '' } : undefined;
  }

  function updateQuestionMediaUrl(question: AssessmentQuestion, url: string | number): void {
    if (question.media) {
      question.media.url = String(url);
    }
  }

  function updateQuestionPoints(question: AssessmentQuestion, value: string | number): void {
    const parsed = Number(value);
    question.points = (value === '' || Number.isNaN(parsed) ? value : parsed) as number;
  }

  function setFinal(question: AssessmentQuestion, final: boolean): void {
    if (!quiz || isReadOnly.value) return;
    if (final && questions.value.some((q) => q !== question && q.final)) return;
    question.final = final;
    question.points = final ? 1000 : quizPoints(question.topic ?? '', question);
  }

  function updateQuestionTopic(question: AssessmentQuestion, value: string | number): void {
    if (!quiz || isReadOnly.value) return;
    question.topic = String(value);
  }

  function updateQuestionPrompt(question: AssessmentQuestion, value: string | number): void {
    question.prompt = String(value);
  }

  function updateQuestionExplanation(question: AssessmentQuestion, value: string | number): void {
    question.explanation = String(value);
  }

  function duplicateQuestion(index: number): void {
    if (isReadOnly.value || (quiz && questions.value.length >= 100)) return;
    const source = questions.value[index];
    if (!source) return;
    const copy = cloneAssessmentQuestion(source);
    if (quiz) copy.final = false;
    questions.value.splice(index + 1, 0, copy);
  }

  function removeQuestion(index: number): void {
    if (isReadOnly.value) return;
    questions.value.splice(index, 1);
  }

  function moveQuestion(index: number, direction: -1 | 1): void {
    if (isReadOnly.value) return;
    const target = index + direction;
    if (target < 0 || target >= questions.value.length) return;
    const currentQ = questions.value[index];
    const targetQ = questions.value[target];
    if (!currentQ || !targetQ) return;
    questions.value[index] = targetQ;
    questions.value[target] = currentQ;
  }

  function addOption(question: AssessmentQuestion): void {
    if (isReadOnly.value || (quiz && (question.options?.length ?? 0) >= 8)) return;
    if (!question.options) question.options = [];
    question.options.push({ id: nextId('opt'), label: '' });
  }

  function removeOption(question: AssessmentQuestion, optIndex: number): void {
    if (isReadOnly.value) return;
    if (!question.options || question.options.length <= 2) return;
    const removed = question.options.splice(optIndex, 1)[0];
    if (!removed) return;
    if (question.type === 'single_choice' && question.answerKey === removed.id) {
      question.answerKey = quiz ? undefined : question.options[0]?.id;
    } else if (question.type === 'multi_choice' && Array.isArray(question.answerKey)) {
      question.answerKey = question.answerKey.filter((id) => id !== removed.id);
    }
  }

  function toggleMultiOption(question: AssessmentQuestion, optId: string): void {
    if (isReadOnly.value) return;
    if (!Array.isArray(question.answerKey)) {
      question.answerKey = [optId];
      return;
    }
    const current = [...(question.answerKey as string[])];
    const idx = current.indexOf(optId);
    if (idx >= 0) {
      if (current.length > 1) {
        current.splice(idx, 1);
      }
    } else {
      current.push(optId);
    }
    question.answerKey = current;
  }

  function addPair(question: AssessmentQuestion): void {
    if (isReadOnly.value) return;
    if (!question.pairs) question.pairs = [];
    question.pairs.push({ left: '', right: '' });
    syncMatchingAnswerKey(question);
  }

  function removePair(question: AssessmentQuestion, idx: number): void {
    if (isReadOnly.value) return;
    if (!question.pairs || question.pairs.length <= 2) return;
    question.pairs.splice(idx, 1);
    syncMatchingAnswerKey(question);
  }

  function addOrderingItem(question: AssessmentQuestion): void {
    if (isReadOnly.value) return;
    if (!question.items) question.items = [];
    question.items.push('');
    syncOrderingAnswerKey(question);
  }

  function removeOrderingItem(question: AssessmentQuestion, idx: number): void {
    if (isReadOnly.value) return;
    if (!question.items || question.items.length <= 2) return;
    question.items.splice(idx, 1);
    syncOrderingAnswerKey(question);
  }

  function moveOrderingItem(question: AssessmentQuestion, idx: number, dir: -1 | 1): void {
    if (isReadOnly.value || !question.items) return;
    const target = idx + dir;
    if (target < 0 || target >= question.items.length) return;
    const cur = question.items[idx]!;
    question.items[idx] = question.items[target]!;
    question.items[target] = cur;
    syncOrderingAnswerKey(question);
  }

  return {
    addQuestion,
    setQuestionMedia,
    updateQuestionMediaUrl,
    updateQuestionPoints,
    updateQuestionTopic,
    setFinal,
    updateQuestionPrompt,
    updateQuestionExplanation,
    duplicateQuestion,
    removeQuestion,
    moveQuestion,
    addOption,
    removeOption,
    toggleMultiOption,
    syncMatchingAnswerKey,
    addPair,
    removePair,
    syncOrderingAnswerKey,
    addOrderingItem,
    removeOrderingItem,
    moveOrderingItem,
  };
}
