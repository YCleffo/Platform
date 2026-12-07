import type { Ref } from 'vue';
import type {
  AssessmentQuestion,
  AssessmentOption,
  QuestionType,
} from '@/modules/education/activityTypes';

let uidCounter = 0;

export function nextId(prefix: string): string {
  uidCounter += 1;
  return `${prefix}_${Date.now()}_${uidCounter}_${Math.random().toString(36).slice(2, 6)}`;
}

export const QUESTION_TYPES: QuestionType[] = [
  'single_choice',
  'multi_choice',
  'true_false',
  'short_text',
  'long_text',
  'numeric',
  'matching',
  'ordering',
];

export interface AssessmentQuestionActions {
  addQuestion(type: QuestionType): void;
  setQuestionMedia(question: AssessmentQuestion, kind: string): void;
  updateQuestionMediaUrl(question: AssessmentQuestion, url: string | number): void;
  updateQuestionPoints(question: AssessmentQuestion, value: string | number): void;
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

export function useAssessmentQuestions(
  questions: Ref<AssessmentQuestion[]>,
  isReadOnly: Ref<boolean>,
): AssessmentQuestionActions {
  function addQuestion(type: QuestionType): void {
    if (isReadOnly.value) return;
    const newQ: AssessmentQuestion = {
      id: nextId('q'),
      type,
      prompt: '',
      points: 1,
      explanation: '',
    };

    if (type === 'single_choice' || type === 'multi_choice') {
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

  function updateQuestionPrompt(question: AssessmentQuestion, value: string | number): void {
    question.prompt = String(value);
  }

  function updateQuestionExplanation(question: AssessmentQuestion, value: string | number): void {
    question.explanation = String(value);
  }

  function duplicateQuestion(index: number): void {
    if (isReadOnly.value) return;
    const src = questions.value[index];
    if (!src) return;
    const idMap = new Map<string, string>();
    const clonedOptions: AssessmentOption[] | undefined = src.options?.map((opt) => {
      const freshId = nextId('opt');
      idMap.set(opt.id, freshId);
      return { id: freshId, label: opt.label };
    });

    let clonedAnswerKey = src.answerKey;
    if (src.type === 'single_choice' && typeof src.answerKey === 'string') {
      clonedAnswerKey = idMap.get(src.answerKey) ?? clonedOptions?.[0]?.id;
    } else if (src.type === 'multi_choice' && Array.isArray(src.answerKey)) {
      clonedAnswerKey = src.answerKey.map((k) => idMap.get(String(k)) ?? String(k));
    } else if (src.type === 'matching' && src.answerKey && typeof src.answerKey === 'object') {
      clonedAnswerKey = { ...(src.answerKey as Record<string, string>) };
    } else if (src.type === 'ordering' && Array.isArray(src.answerKey)) {
      clonedAnswerKey = [...src.answerKey];
    }

    const clone: AssessmentQuestion = {
      ...src,
      media: src.media ? { ...src.media } : undefined,
      id: nextId('q'),
      options: clonedOptions,
      pairs: src.pairs?.map((p) => ({ ...p })),
      items: src.items ? [...src.items] : undefined,
      answerKey: clonedAnswerKey,
    };
    questions.value.splice(index + 1, 0, clone);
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
    if (isReadOnly.value) return;
    if (!question.options) question.options = [];
    question.options.push({ id: nextId('opt'), label: '' });
  }

  function removeOption(question: AssessmentQuestion, optIndex: number): void {
    if (isReadOnly.value) return;
    if (!question.options || question.options.length <= 2) return;
    const removed = question.options.splice(optIndex, 1)[0];
    if (!removed) return;
    if (question.type === 'single_choice' && question.answerKey === removed.id) {
      question.answerKey = question.options[0]?.id;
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
