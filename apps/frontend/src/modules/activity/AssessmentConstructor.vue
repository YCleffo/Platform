<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { useEducationI18n } from '@/modules/education/i18n';
import { assessmentApi } from '@/modules/education/assessment/assessmentApi';
import QuestionBankDrawer from '@/modules/education/assessment/QuestionBankDrawer.vue';
import AssessmentRunnerPlugin from '@/modules/activity/plugins/AssessmentRunnerPlugin.vue';
import { assessmentMedia } from './assessmentMedia';
import { activityApi, type ActivityItem } from './activityApi';
import type {
  AssessmentItem,
  AssessmentQuestion,
  AssessmentVersion,
  QuestionType,
} from '@/modules/education/activityTypes';

const props = withDefaults(
  defineProps<{
    mode?: 'education' | 'activity';
    assessmentId?: string;
    organizationId?: string;
    showBackButton?: boolean;
  }>(),
  {
    mode: 'education',
    assessmentId: undefined,
    organizationId: '',
    showBackButton: true,
  },
);

const emit = defineEmits<{
  saved: [item: AssessmentItem | ActivityItem];
  published: [item: (AssessmentItem & AssessmentVersion) | ActivityItem];
  duplicated: [id: string];
  cancel: [];
}>();

const { t } = useEducationI18n();

const currentId = ref<string | undefined>(props.assessmentId);
const title = ref('');
const description = ref('');
const instructions = ref('');
const status = ref<'DRAFT' | 'PUBLISHED' | 'CLOSED' | 'ARCHIVED'>('DRAFT');
const versionNumber = ref<number>(1);
const openPractice = ref(false);
const passingScorePercent = ref(60);
const timeLimitMinutes = ref<number | null>(30);
const maxAttempts = ref(1);
const shuffleQuestions = ref(false);
const shuffleOptions = ref(false);
const revealAnswersPolicy = ref<'never' | 'immediate' | 'after_grading' | 'deadline'>(
  'after_grading',
);
const gradingPolicy = ref<'highest' | 'latest' | 'average'>('highest');
const questions = ref<AssessmentQuestion[]>([]);
const mediaOptions = computed(() => [
  { value: '', label: t('media.noMedia') },
  { value: 'audio', label: t('media.audio') },
  { value: 'video', label: t('media.video') },
]);
const gradingOptions = computed(() => [
  { value: 'highest', label: t('education.gradingHighest') },
  { value: 'latest', label: t('education.gradingLatest') },
  { value: 'average', label: t('education.gradingAverage') },
]);
const revealOptions = computed(() => [
  { value: 'after_grading', label: t('education.revealAfterGrading') },
  { value: 'immediate', label: t('education.revealImmediate') },
  { value: 'deadline', label: t('education.revealDeadline') },
  { value: 'never', label: t('education.revealNever') },
]);

const loading = ref(false);
const saving = ref(false);
const publishing = ref(false);
const previewMode = ref(false);
const editingNewVersion = ref(false);
const showBankDrawer = ref(false);
const showVersions = ref(false);
const versions = ref<
  Array<{
    id: string;
    versionNumber: number;
    questionsCount?: number;
    attemptsCount?: number;
    createdAt: string;
  }>
>([]);
const toastMessage = ref<string | null>(null);
const errorMessage = ref<string | null>(null);
const initialSnapshot = ref('');

let uidCounter = 0;
function nextId(prefix: string): string {
  uidCounter += 1;
  return `${prefix}_${Date.now()}_${uidCounter}_${Math.random().toString(36).slice(2, 6)}`;
}

const QUESTION_TYPES: QuestionType[] = [
  'single_choice',
  'multi_choice',
  'true_false',
  'short_text',
  'long_text',
  'numeric',
  'matching',
  'ordering',
];

const isPublishedLocked = computed(() => status.value === 'PUBLISHED' && !editingNewVersion.value);

const isReadOnly = computed(
  () => isPublishedLocked.value || status.value === 'CLOSED' || status.value === 'ARCHIVED',
);

const totalPoints = computed(() =>
  questions.value.reduce((acc, q) => acc + Math.max(1, Number(q.points) || 1), 0),
);

function buildSnapshot(): string {
  return JSON.stringify({
    title: title.value,
    description: description.value,
    instructions: instructions.value,
    openPractice: openPractice.value,
    passingScorePercent: passingScorePercent.value,
    timeLimitMinutes: timeLimitMinutes.value,
    maxAttempts: maxAttempts.value,
    shuffleQuestions: shuffleQuestions.value,
    shuffleOptions: shuffleOptions.value,
    revealAnswersPolicy: revealAnswersPolicy.value,
    gradingPolicy: gradingPolicy.value,
    questions: questions.value,
  });
}

const isDirty = computed(() => {
  if (loading.value) return false;
  if (!initialSnapshot.value) return false;
  return buildSnapshot() !== initialSnapshot.value;
});

function markClean(): void {
  initialSnapshot.value = buildSnapshot();
}

function showToast(msg: string): void {
  toastMessage.value = msg;
  setTimeout(() => {
    if (toastMessage.value === msg) {
      toastMessage.value = null;
    }
  }, 3500);
}

function mapServerError(err: unknown): string {
  const raw = err instanceof Error ? err.message : String(err ?? '');
  if (raw.includes('published_version_immutable')) return t('education.errorPublishedImmutable');
  if (raw.includes('access_denied') || raw.includes('forbidden'))
    return t('education.errorAccessDenied');
  if (raw.includes('title_required')) return t('education.validationTitleRequired');
  if (raw.includes('empty_assessment_questions')) return t('education.validationQuestionsRequired');
  if (raw.includes('insufficient_matching_pairs') || raw.includes('invalid_matching_pair')) {
    return t('education.validationPairsRequired', { num: '?' });
  }
  if (raw.includes('insufficient_ordering_items') || raw.includes('invalid_ordering_item')) {
    return t('education.validationOrderingRequired', { num: '?' });
  }
  return t('education.errorSaveFailed');
}

function normalizeLoadedQuestion(raw: Record<string, unknown>): AssessmentQuestion {
  const type = String(raw.type ?? raw.questionType ?? 'single_choice') as QuestionType;
  const content = (
    typeof raw.content === 'object' && raw.content !== null ? raw.content : {}
  ) as Record<string, unknown>;
  const prompt = String(raw.prompt ?? content.prompt ?? '');
  const points = Number(raw.points ?? raw.defaultPoints ?? 1) || 1;
  const explanation = typeof raw.explanation === 'string' ? raw.explanation : '';
  const tolerance =
    typeof raw.tolerance === 'number'
      ? raw.tolerance
      : typeof content.tolerance === 'number'
        ? content.tolerance
        : undefined;

  const rawOptions = Array.isArray(raw.options)
    ? raw.options
    : Array.isArray(content.options)
      ? content.options
      : undefined;
  const options = rawOptions?.map((opt) => {
    if (typeof opt === 'string') {
      return { id: opt, label: opt };
    }
    const o = opt as Record<string, unknown>;
    return {
      id: String(o.id ?? o.value ?? nextId('opt')),
      label: String(o.label ?? o.value ?? o.id ?? ''),
    };
  });

  const rawPairs = Array.isArray(raw.pairs)
    ? raw.pairs
    : Array.isArray(content.pairs)
      ? content.pairs
      : undefined;
  const pairs = rawPairs?.map((p) => {
    const pair = p as Record<string, unknown>;
    return { left: String(pair.left ?? ''), right: String(pair.right ?? '') };
  });

  const rawItems = Array.isArray(raw.items)
    ? raw.items
    : Array.isArray(content.items)
      ? content.items
      : undefined;
  const items = rawItems?.map((it) => String(it));

  return {
    id: String(raw.id ?? nextId('q')),
    type,
    prompt,
    media: assessmentMedia(content.media ?? raw.media),
    points,
    options,
    pairs,
    items,
    tolerance,
    answerKey: raw.answerKey ?? raw.answer_key,
    explanation,
  };
}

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

function duplicateQuestion(index: number): void {
  if (isReadOnly.value) return;
  const src = questions.value[index];
  if (!src) return;
  const idMap = new Map<string, string>();
  const clonedOptions = src.options?.map((opt) => {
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

function syncMatchingAnswerKey(question: AssessmentQuestion): void {
  const map: Record<string, string> = {};
  for (const pair of question.pairs ?? []) {
    const left = pair.left.trim();
    if (left !== '') {
      map[left] = pair.right.trim();
    }
  }
  question.answerKey = map;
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

function syncOrderingAnswerKey(question: AssessmentQuestion): void {
  question.answerKey = [...(question.items ?? [])];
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

function onImportFromBank(q: AssessmentQuestion): void {
  if (isReadOnly.value) return;
  questions.value.push(q);
  showBankDrawer.value = false;
  showToast(t('education.importedFromBankNotice'));
}

async function saveToBank(question: AssessmentQuestion): Promise<void> {
  errorMessage.value = null;
  const content: Record<string, unknown> = {
    prompt: question.prompt,
    media: assessmentMedia(question.media),
    options: question.options,
    pairs: question.pairs,
    items: question.items,
    tolerance: question.tolerance,
  };
  const payload = {
    questionType: question.type,
    content,
    answerKey: question.answerKey ?? (question.type === 'long_text' ? '' : null),
    explanation: question.explanation ?? '',
    defaultPoints: Math.max(1, Number(question.points) || 1),
    difficulty: 1,
    category: 'general',
  };

  try {
    if (props.mode === 'activity' && props.organizationId) {
      await activityApi.createQuestionBankItem(props.organizationId, payload);
    } else {
      await assessmentApi.createQuestionBankItem(payload);
    }
    showToast(t('education.savedToBankNotice'));
  } catch (err) {
    errorMessage.value = mapServerError(err);
  }
}

function validateBeforeSave(forPublish: boolean): string | null {
  if (!title.value.trim()) {
    return t('education.validationTitleRequired');
  }
  if (questions.value.some((q) => q.media?.url.trim() && !assessmentMedia(q.media))) {
    return t('media.invalidLink');
  }
  if (!forPublish) {
    return null;
  }
  if (questions.value.length === 0) {
    return t('education.validationQuestionsRequired');
  }
  for (let i = 0; i < questions.value.length; i += 1) {
    const q = questions.value[i]!;
    const num = i + 1;
    if (!q.prompt.trim()) {
      return t('education.validationPromptRequired', { num });
    }
    if (q.type === 'single_choice' || q.type === 'multi_choice') {
      const opts = q.options ?? [];
      if (opts.length < 2 || opts.some((o) => !o.label.trim())) {
        return t('education.validationOptionsRequired', { num });
      }
      if (q.type === 'single_choice') {
        if (!q.answerKey || !opts.some((o) => o.id === q.answerKey)) {
          return t('education.validationAnswerRequired', { num });
        }
      } else {
        if (!Array.isArray(q.answerKey) || q.answerKey.length === 0) {
          return t('education.validationAnswerRequired', { num });
        }
      }
    } else if (q.type === 'true_false') {
      if (typeof q.answerKey !== 'boolean') {
        return t('education.validationAnswerRequired', { num });
      }
    } else if (q.type === 'short_text') {
      if (typeof q.answerKey !== 'string' || !q.answerKey.trim()) {
        return t('education.validationAnswerRequired', { num });
      }
    } else if (q.type === 'numeric') {
      if (q.answerKey === '' || q.answerKey === null || Number.isNaN(Number(q.answerKey))) {
        return t('education.validationAnswerRequired', { num });
      }
    } else if (q.type === 'matching') {
      const pairs = q.pairs ?? [];
      const leftSet = new Set(pairs.map((p) => p.left.trim()).filter(Boolean));
      if (
        pairs.length < 2 ||
        pairs.some((p) => !p.left.trim() || !p.right.trim()) ||
        leftSet.size !== pairs.length
      ) {
        return t('education.validationPairsRequired', { num });
      }
      syncMatchingAnswerKey(q);
    } else if (q.type === 'ordering') {
      const items = q.items ?? [];
      if (items.length < 2 || items.some((it) => !it.trim())) {
        return t('education.validationOrderingRequired', { num });
      }
      syncOrderingAnswerKey(q);
    }
  }
  return null;
}

function serializeQuestions(): Array<Record<string, unknown>> {
  return questions.value.map((q) => {
    if (q.type === 'matching') syncMatchingAnswerKey(q);
    if (q.type === 'ordering') syncOrderingAnswerKey(q);
    const media = assessmentMedia(q.media);
    return {
      id: q.id,
      type: q.type,
      questionType: q.type,
      prompt: q.prompt.trim(),
      points: Math.max(1, Math.min(100, Number(q.points) || 1)),
      options: q.options,
      pairs: q.pairs,
      items: q.items,
      tolerance: q.tolerance,
      content: {
        prompt: q.prompt.trim(),
        ...(media ? { media } : {}),
        ...(q.options ? { options: q.options } : {}),
        ...(q.pairs ? { pairs: q.pairs } : {}),
        ...(q.items ? { items: q.items } : {}),
        ...(q.tolerance !== undefined ? { tolerance: q.tolerance } : {}),
      },
      answerKey: q.answerKey,
      explanation: q.explanation ?? '',
    };
  });
}

function buildPayload(publish: boolean): Record<string, unknown> {
  const timeLimitSeconds =
    timeLimitMinutes.value !== null && timeLimitMinutes.value > 0
      ? Math.max(30, Math.min(14400, Math.round(timeLimitMinutes.value * 60)))
      : null;

  const serializedQuestions = serializeQuestions();

  if (props.mode === 'activity') {
    return {
      pluginCode: 'platform-assessment',
      title: title.value.trim(),
      description: description.value.trim(),
      instructions: instructions.value.trim(),
      visibility: openPractice.value ? 'public_catalog' : 'organization',
      timeLimitSeconds,
      passingScorePercent: Math.max(0, Math.min(100, Number(passingScorePercent.value) || 0)),
      maxAttempts: Math.max(0, Math.min(20, Number(maxAttempts.value) || 0)),
      gradingPolicy: gradingPolicy.value,
      config: {
        shuffleQuestions: shuffleQuestions.value,
        shuffleOptions: shuffleOptions.value,
        revealAnswersPolicy: revealAnswersPolicy.value,
        openPractice: openPractice.value,
        examOnly: !openPractice.value,
      },
      content: { questions: serializedQuestions },
      publish,
    };
  }

  return {
    title: title.value.trim(),
    description: description.value.trim(),
    instructions: instructions.value.trim(),
    openPractice: openPractice.value,
    passingScorePercent: Math.max(0, Math.min(100, Number(passingScorePercent.value) || 0)),
    timeLimitSeconds,
    maxAttempts: Math.max(1, Math.min(20, Number(maxAttempts.value) || 1)),
    shuffleQuestions: shuffleQuestions.value,
    shuffleOptions: shuffleOptions.value,
    revealAnswersPolicy: revealAnswersPolicy.value,
    gradingPolicy: gradingPolicy.value,
    questions: serializedQuestions,
  };
}

async function loadAssessment(): Promise<void> {
  if (!currentId.value) {
    markClean();
    return;
  }
  loading.value = true;
  errorMessage.value = null;
  try {
    if (props.mode === 'activity' && props.organizationId) {
      const act = await activityApi.getActivity(props.organizationId, currentId.value);
      const cfg = (act.config ?? {}) as Record<string, unknown>;
      title.value = act.title;
      description.value = act.description ?? '';
      instructions.value = act.instructions ?? '';
      status.value = act.status;
      versionNumber.value = act.versionNumber ?? 1;
      openPractice.value = Boolean(cfg.openPractice ?? act.visibility === 'public_catalog');
      passingScorePercent.value = act.passingScorePercent ?? 60;
      timeLimitMinutes.value = act.timeLimitSeconds ? Math.round(act.timeLimitSeconds / 60) : null;
      maxAttempts.value = act.maxAttempts ?? 1;
      shuffleQuestions.value = Boolean(cfg.shuffleQuestions);
      shuffleOptions.value = Boolean(cfg.shuffleOptions);
      revealAnswersPolicy.value = (act.revealAnswersPolicy ??
        cfg.revealAnswersPolicy ??
        'after_grading') as typeof revealAnswersPolicy.value;
      gradingPolicy.value = (act.gradingPolicy ?? 'highest') as typeof gradingPolicy.value;
      const rawQs = Array.isArray(act.content?.questions) ? act.content.questions : [];
      questions.value = rawQs.map((q) => normalizeLoadedQuestion(q as Record<string, unknown>));
    } else {
      const data = await assessmentApi.getAssessment(currentId.value);
      title.value = data.title;
      description.value = data.description ?? '';
      status.value = data.status;
      versionNumber.value = data.versionNumber ?? 1;
      openPractice.value = Boolean((data as unknown as Record<string, unknown>).openPractice);
      instructions.value = data.instructions || '';
      passingScorePercent.value = data.passingScorePercent ?? 60;
      timeLimitMinutes.value = data.timeLimitSeconds
        ? Math.round(data.timeLimitSeconds / 60)
        : null;
      maxAttempts.value = data.maxAttempts ?? 1;
      shuffleQuestions.value = Boolean(data.shuffleQuestions);
      shuffleOptions.value = Boolean(data.shuffleOptions);
      revealAnswersPolicy.value = data.revealAnswersPolicy || 'after_grading';
      gradingPolicy.value = data.gradingPolicy || 'highest';
      questions.value = Array.isArray(data.questions)
        ? data.questions.map((q) =>
            normalizeLoadedQuestion(q as unknown as Record<string, unknown>),
          )
        : [];
    }
    editingNewVersion.value = false;
    markClean();
  } catch (err) {
    errorMessage.value = mapServerError(err);
  } finally {
    loading.value = false;
  }
}

async function saveDraft(): Promise<void> {
  if (saving.value || publishing.value || isReadOnly.value || status.value === 'PUBLISHED') return;
  const validationError = validateBeforeSave(false);
  if (validationError) {
    errorMessage.value = validationError;
    return;
  }
  errorMessage.value = null;
  saving.value = true;
  try {
    const payload = buildPayload(false);
    if (props.mode === 'activity' && props.organizationId) {
      const saved = currentId.value
        ? await activityApi.updateActivity(props.organizationId, currentId.value, payload)
        : await activityApi.createActivity(props.organizationId, payload);
      currentId.value = saved.id;
      status.value = saved.status;
      versionNumber.value = saved.versionNumber ?? versionNumber.value;
      markClean();
      showToast(t('education.draftNotice'));
      emit('saved', saved);
    } else {
      const saved = currentId.value
        ? await assessmentApi.updateAssessment(currentId.value, payload)
        : await assessmentApi.createAssessment(payload);
      currentId.value = saved.id;
      status.value = saved.status;
      versionNumber.value = saved.versionNumber ?? versionNumber.value;
      markClean();
      showToast(t('education.draftNotice'));
      emit('saved', saved);
    }
  } catch (err) {
    errorMessage.value = mapServerError(err);
  } finally {
    saving.value = false;
  }
}

async function publishTest(): Promise<void> {
  if (saving.value || publishing.value || isPublishedLocked.value) return;
  const validationError = validateBeforeSave(true);
  if (validationError) {
    errorMessage.value = validationError;
    return;
  }
  errorMessage.value = null;
  publishing.value = true;
  try {
    const payload = buildPayload(true);
    if (props.mode === 'activity' && props.organizationId) {
      const published = currentId.value
        ? await activityApi.updateActivity(props.organizationId, currentId.value, payload)
        : await activityApi.createActivity(props.organizationId, payload);
      currentId.value = published.id;
      status.value = 'PUBLISHED';
      versionNumber.value = published.versionNumber ?? versionNumber.value;
      editingNewVersion.value = false;
      markClean();
      showToast(t('education.publishedNotice'));
      emit('published', published);
    } else {
      let id = currentId.value;
      if (!id) {
        const created = await assessmentApi.createAssessment({ ...payload, status: 'DRAFT' });
        id = created.id;
        currentId.value = id;
      }
      const published = await assessmentApi.publishAssessment(id, payload);
      status.value = 'PUBLISHED';
      versionNumber.value = published.versionNumber ?? versionNumber.value;
      editingNewVersion.value = false;
      markClean();
      showToast(t('education.publishedNotice'));
      emit('published', published);
    }
  } catch (err) {
    errorMessage.value = mapServerError(err);
  } finally {
    publishing.value = false;
  }
}

async function duplicateAsDraft(): Promise<void> {
  if (saving.value || publishing.value) return;
  errorMessage.value = null;
  saving.value = true;
  try {
    if (props.mode === 'activity' && props.organizationId && currentId.value) {
      const copy = await activityApi.duplicateActivity(props.organizationId, currentId.value);
      currentId.value = copy.id;
      status.value = 'DRAFT';
      editingNewVersion.value = false;
      await loadAssessment();
      emit('duplicated', copy.id);
    } else {
      const payload = buildPayload(false);
      payload.title = `${title.value.trim()} (Copy)`;
      const copy = await assessmentApi.createAssessment(payload);
      currentId.value = copy.id;
      status.value = 'DRAFT';
      editingNewVersion.value = false;
      await loadAssessment();
      emit('duplicated', copy.id);
    }
    showToast(t('education.draftNotice'));
  } catch (err) {
    errorMessage.value = mapServerError(err);
  } finally {
    saving.value = false;
  }
}

async function toggleVersionHistory(): Promise<void> {
  if (showVersions.value) {
    showVersions.value = false;
    return;
  }
  if (!currentId.value) return;
  showVersions.value = true;
  try {
    if (props.mode === 'activity' && props.organizationId) {
      versions.value = await activityApi.listVersions(props.organizationId, currentId.value);
    } else {
      versions.value = await assessmentApi.listVersions(currentId.value);
    }
  } catch {
    versions.value = [];
  }
}

const previewExercise = computed(() => ({
  timeLimitSeconds: timeLimitMinutes.value ? timeLimitMinutes.value * 60 : null,
  questions: questions.value.map((q) => ({
    id: q.id,
    questionType: q.type,
    points: q.points,
    content: {
      prompt: q.prompt || t('education.quizPromptPlaceholder'),
      media: assessmentMedia(q.media),
      options: q.options?.map((o) => ({ value: o.id, label: o.label || o.id })),
      pairs: q.pairs,
      items: q.items,
    },
  })),
}));

function handleCancel(): void {
  if (isDirty.value && !window.confirm(t('education.unsavedChangesConfirm'))) {
    return;
  }
  emit('cancel');
}

function handleBeforeUnload(e: BeforeUnloadEvent): void {
  if (isDirty.value) {
    e.preventDefault();
    e.returnValue = '';
  }
}

watch(
  () => props.assessmentId,
  (newId) => {
    if (newId !== currentId.value) {
      currentId.value = newId;
      void loadAssessment();
    }
  },
);

onBeforeRouteLeave(() => {
  if (isDirty.value) {
    return window.confirm(t('education.unsavedChangesConfirm'));
  }
  return true;
});

onMounted(() => {
  window.addEventListener('beforeunload', handleBeforeUnload);
  void loadAssessment();
});

onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', handleBeforeUnload);
});
</script>

<template>
  <div class="edu-assessment-editor">
    <!-- Top Sticky Bar -->
    <header class="edu-editor-bar">
      <div class="edu-editor-bar__left">
        <AppButton
          v-if="showBackButton"
          type="button"
          @click="handleCancel"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="arrow-left"
            :size="16"
          />
          {{ t('education.backToList') }}
        </AppButton>
        <div class="edu-editor-bar__title-wrap">
          <h1 class="edu-editor-bar__title">
            {{ currentId ? t('education.editAssessment') : t('education.createAssessment') }}
          </h1>
          <div class="edu-editor-bar__badges">
            <AppBadge
              :variant="status === 'PUBLISHED' ? 'success' : 'neutral'"
              size="s"
            >
              {{ t(`education.status${status}`) }} · v{{ versionNumber }}
            </AppBadge>
            <AppBadge
              v-if="isDirty"
              variant="neutral"
              size="s"
            >
              {{ t('education.unsavedChangesBadge') }}
            </AppBadge>
          </div>
        </div>
      </div>

      <div class="edu-editor-bar__actions">
        <AppButton
          type="button"
          @click="previewMode = !previewMode"
          variant="secondary"
          size="s"
        >
          {{ previewMode ? t('education.exitPreview') : t('education.assessmentPreview') }}
        </AppButton>
        <AppButton
          v-if="currentId"
          type="button"
          @click="toggleVersionHistory"
          variant="secondary"
          size="s"
        >
          {{ t('education.versionHistory') }}
        </AppButton>
        <AppButton
          v-if="!isReadOnly && status !== 'PUBLISHED'"
          type="button"
          :disabled="saving || publishing || loading"
          @click="saveDraft"
          variant="secondary"
        >
          {{ saving ? t('education.savingLabel') : t('education.saveDraft') }}
        </AppButton>
        <AppButton
          v-if="!isPublishedLocked"
          type="button"
          :disabled="saving || publishing || loading"
          @click="publishTest"
          variant="primary"
        >
          {{
            publishing
              ? t('education.publishingLabel')
              : editingNewVersion
                ? t('education.publishNewVersion')
                : t('education.publishAssessment')
          }}
        </AppButton>
      </div>
    </header>

    <!-- Notices & Errors -->
    <div
      v-if="toastMessage"
      class="edu-notice edu-notice--success"
      role="status"
    >
      {{ toastMessage }}
    </div>
    <div
      v-if="errorMessage"
      class="edu-notice edu-notice--error"
      role="alert"
    >
      {{ errorMessage }}
    </div>

    <!-- Published Immutability Banner -->
    <div
      v-if="status === 'PUBLISHED'"
      class="edu-immutable-banner"
    >
      <div class="edu-immutable-banner__text">
        <strong>
          {{
            editingNewVersion
              ? t('education.editNewVersion')
              : t('education.publishedImmutableTitle')
          }}
        </strong>
        <p>
          {{
            editingNewVersion
              ? t('education.newVersionDraftNotice')
              : t('education.publishedImmutableDesc')
          }}
        </p>
      </div>
      <div class="edu-immutable-banner__actions">
        <AppButton
          type="button"
          :disabled="saving || publishing"
          @click="duplicateAsDraft"
          variant="secondary"
          size="s"
        >
          {{ t('education.duplicateAsDraft') }}
        </AppButton>
        <AppButton
          v-if="!editingNewVersion"
          type="button"
          @click="editingNewVersion = true"
          variant="primary"
          size="s"
        >
          {{ t('education.editNewVersion') }}
        </AppButton>
      </div>
    </div>

    <!-- Version History Panel -->
    <AppCard
      v-if="showVersions"
      class="edu-versions-panel edu-assessment-stack"
      as="section"
    >
      <header class="edu-versions-panel__head">
        <h2>{{ t('education.versionHistory') }}</h2>
        <AppButton
          :label="t('common.close')"
          type="button"
          @click="showVersions = false"
          variant="secondary"
          size="s"
          tooltip
        >
          <AppIcon
            name="close"
            :size="18"
          />
        </AppButton>
      </header>
      <ul class="edu-versions-list">
        <li
          v-for="ver in versions"
          :key="ver.id"
          class="edu-versions-list__item"
        >
          <span>
            <strong>v{{ ver.versionNumber }}</strong>
            · {{ ver.questionsCount ?? 0 }} {{ t('education.questionsCount') }}
          </span>
          <span>
            {{ ver.attemptsCount ?? 0 }} {{ t('education.completedAttempts') }} ·
            {{ ver.createdAt.slice(0, 10) }}
          </span>
        </li>
      </ul>
    </AppCard>

    <div
      v-if="loading"
      class="edu-loading-state"
    >
      {{ t('education.loadingLabel') }}
    </div>

    <!-- Preview Mode -->
    <section
      v-else-if="previewMode"
      class="edu-preview-shell"
    >
      <div class="edu-notice edu-notice--info">
        {{ t('education.previewBanner') }}
      </div>
      <AppCard class="edu-assessment-stack">
        <h2>{{ title || t('education.createAssessment') }}</h2>
        <p v-if="description">{{ description }}</p>
        <p
          v-if="instructions"
          class="edu-preview-instructions"
        >
          {{ instructions }}
        </p>
        <AssessmentRunnerPlugin
          :exercise="previewExercise"
          :readonly="false"
        />
      </AppCard>
    </section>

    <!-- Main Editor Grid -->
    <div
      v-else
      class="edu-editor-layout"
    >
      <!-- Left Column: Metadata & Questions -->
      <div class="edu-editor-main">
        <AppCard
          class="edu-meta-card edu-assessment-stack"
          as="section"
        >
          <AppInput
            id="asm-title"
            v-model="title"
            :label="t('education.quizTitlePlaceholder')"
            required
            :disabled="isReadOnly"
            :placeholder="t('education.quizTitlePlaceholder')"
          />

          <AppInput
            id="asm-desc"
            v-model="description"
            :label="t('education.description')"
            multiline
            :rows="2"
            :disabled="isReadOnly"
          />

          <AppInput
            id="asm-inst"
            v-model="instructions"
            :label="t('education.homeworkInstructions')"
            multiline
            :rows="2"
            :disabled="isReadOnly"
          />
        </AppCard>

        <!-- Questions Header -->
        <div class="edu-questions-toolbar">
          <div class="edu-questions-toolbar__summary">
            <strong>{{ questions.length }}</strong>
            {{ t('education.questionsCount') }} ·
            <strong>{{ totalPoints }}</strong>
            {{ t('education.score') }}
          </div>
          <AppButton
            v-if="!isReadOnly"
            type="button"
            @click="showBankDrawer = true"
            variant="secondary"
            size="s"
          >
            + {{ t('education.importFromBank') }}
          </AppButton>
        </div>

        <!-- Empty State -->
        <AppCard
          v-if="questions.length === 0"
          class="edu-empty-questions edu-assessment-stack"
        >
          <p>{{ t('education.noQuestionsYet') }}</p>
        </AppCard>

        <!-- Question Cards -->
        <AppCard
          v-for="(q, idx) in questions"
          :key="q.id"
          class="edu-question-card edu-assessment-stack"
          as="article"
        >
          <header class="edu-question-card__head">
            <div class="edu-question-card__meta">
              <span class="edu-question-num">#{{ idx + 1 }}</span>
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ t(`education.questionType_${q.type}`) }}
              </AppBadge>
            </div>

            <div class="edu-question-card__controls">
              <AppInput
                :id="`asm-points-${q.id}`"
                v-model.number="q.points"
                class="edu-points-input"
                :label="t('education.questionPointsLabel')"
                type="number"
                size="s"
                min="1"
                max="100"
                :disabled="isReadOnly"
              />
              <AppButton
                :label="t('education.moveUp')"
                v-if="!isReadOnly"
                type="button"
                :disabled="idx === 0"
                @click="moveQuestion(idx, -1)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="arrow-up"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.moveDown')"
                v-if="!isReadOnly"
                type="button"
                :disabled="idx === questions.length - 1"
                @click="moveQuestion(idx, 1)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="arrow-down"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.duplicateQuestion')"
                v-if="!isReadOnly"
                type="button"
                @click="duplicateQuestion(idx)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="copy"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.saveToBank')"
                type="button"
                @click="saveToBank(q)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="star"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.deleteQuestion')"
                v-if="!isReadOnly"
                type="button"
                @click="removeQuestion(idx)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="trash"
                  :size="18"
                />
              </AppButton>
            </div>
          </header>

          <!-- Prompt -->
          <AppInput
            :id="`asm-prompt-${q.id}`"
            v-model="q.prompt"
            :label="t('education.questionPromptLabel')"
            multiline
            :rows="2"
            :disabled="isReadOnly"
            :placeholder="t('education.quizPromptPlaceholder')"
          />

          <AppDropdown
            :id="`asm-media-${q.id}`"
            :model-value="q.media?.kind ?? ''"
            :label="t('media.questionMedia')"
            :options="mediaOptions"
            show-label
            :disabled="isReadOnly"
            @update:model-value="setQuestionMedia(q, String($event))"
          />
          <AppInput
            v-if="q.media"
            :id="`asm-media-url-${q.id}`"
            v-model="q.media.url"
            :label="t('media.httpsUrl')"
            type="url"
            :disabled="isReadOnly"
          />

          <!-- Visual Editor: Single Choice & Multi Choice -->
          <div
            v-if="q.type === 'single_choice' || q.type === 'multi_choice'"
            class="edu-q-options"
          >
            <div
              v-for="(opt, oi) in q.options || []"
              :key="opt.id"
              class="edu-q-option-row"
            >
              <input
                v-if="q.type === 'single_choice'"
                :model-value="q.answerKey as string"
                type="radio"
                :name="`ans-${q.id}`"
                :value="opt.id"
                :disabled="isReadOnly"
                :aria-label="t('education.correctOption')"
              />
              <input
                v-else
                type="checkbox"
                :checked="Array.isArray(q.answerKey) && (q.answerKey as string[]).includes(opt.id)"
                :disabled="isReadOnly"
                :aria-label="t('education.correctOption')"
                @change="toggleMultiOption(q, opt.id)"
              />
              <AppInput
                :id="`asm-option-${q.id}-${opt.id}`"
                v-model="opt.label"
                :label="t('education.quizOptionPlaceholder')"
                hide-label
                :disabled="isReadOnly"
                :placeholder="`${t('education.quizOptionPlaceholder')} ${oi + 1}`"
              />
              <AppButton
                :label="t('education.removeOption')"
                v-if="!isReadOnly && (q.options?.length ?? 0) > 2"
                type="button"
                @click="removeOption(q, oi)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="close"
                  :size="18"
                />
              </AppButton>
            </div>
            <AppButton
              v-if="!isReadOnly"
              type="button"
              @click="addOption(q)"
              variant="secondary"
              size="s"
            >
              + {{ t('education.addOption') }}
            </AppButton>
          </div>

          <!-- Visual Editor: True / False -->
          <div
            v-else-if="q.type === 'true_false'"
            class="edu-q-tf"
          >
            <AppButton
              type="button"
              :variant="q.answerKey === true ? 'primary' : 'secondary'"
              :disabled="isReadOnly"
              @click="q.answerKey = true"
              size="s"
            >
              {{ t('education.trueLabel') }}
            </AppButton>
            <AppButton
              type="button"
              :variant="q.answerKey === false ? 'primary' : 'secondary'"
              :disabled="isReadOnly"
              @click="q.answerKey = false"
              size="s"
            >
              {{ t('education.falseLabel') }}
            </AppButton>
          </div>

          <!-- Visual Editor: Short Text -->
          <AppInput
            v-else-if="q.type === 'short_text'"
            :id="`asm-answer-${q.id}`"
            :model-value="q.answerKey as string"
            :label="t('education.correctOption')"
            @update:model-value="q.answerKey = String($event)"
            :disabled="isReadOnly"
          />

          <!-- Visual Editor: Long Text -->
          <div
            v-else-if="q.type === 'long_text'"
            class="edu-q-hint"
          >
            {{ t('education.longTextManualHint') }}
          </div>

          <!-- Visual Editor: Numeric with tolerance -->
          <div
            v-else-if="q.type === 'numeric'"
            class="edu-q-numeric"
          >
            <AppInput
              :id="`asm-numeric-answer-${q.id}`"
              :model-value="q.answerKey as number"
              @update:model-value="q.answerKey = Number($event)"
              :label="t('education.correctOption')"
              type="number"
              step="any"
              :disabled="isReadOnly"
            />
            <AppInput
              :id="`asm-numeric-tolerance-${q.id}`"
              v-model.number="q.tolerance"
              :label="`${t('education.toleranceLabel')} (±)`"
              type="number"
              min="0"
              step="any"
              :disabled="isReadOnly"
            />
          </div>

          <!-- Visual Editor: Matching -->
          <div
            v-else-if="q.type === 'matching'"
            class="edu-q-matching"
          >
            <div
              v-for="(pair, pi) in q.pairs || []"
              :key="pi"
              class="edu-q-pair-row"
            >
              <AppInput
                :id="`asm-pair-left-${q.id}-${pi}`"
                v-model="pair.left"
                :label="t('education.pairLeftPlaceholder')"
                hide-label
                :disabled="isReadOnly"
                :placeholder="t('education.pairLeftPlaceholder')"
                @update:model-value="syncMatchingAnswerKey(q)"
              />
              <AppIcon
                name="transfer-horizontal"
                :size="16"
              />
              <AppInput
                :id="`asm-pair-right-${q.id}-${pi}`"
                v-model="pair.right"
                :label="t('education.pairRightPlaceholder')"
                hide-label
                :disabled="isReadOnly"
                :placeholder="t('education.pairRightPlaceholder')"
                @update:model-value="syncMatchingAnswerKey(q)"
              />
              <AppButton
                :label="t('education.removePair')"
                v-if="!isReadOnly && (q.pairs?.length ?? 0) > 2"
                type="button"
                @click="removePair(q, pi)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="close"
                  :size="18"
                />
              </AppButton>
            </div>
            <AppButton
              v-if="!isReadOnly"
              type="button"
              @click="addPair(q)"
              variant="secondary"
              size="s"
            >
              + {{ t('education.addPair') }}
            </AppButton>
          </div>

          <!-- Visual Editor: Ordering -->
          <div
            v-else-if="q.type === 'ordering'"
            class="edu-q-ordering"
          >
            <p class="edu-q-hint">{{ t('education.orderingHint') }}</p>
            <div
              v-for="(item, oi) in q.items || []"
              :key="oi"
              class="edu-q-order-row"
            >
              <span class="edu-q-order-idx">{{ oi + 1 }}.</span>
              <AppInput
                :id="`asm-order-item-${q.id}-${oi}`"
                :model-value="item"
                :label="t('education.orderingItemPlaceholder')"
                hide-label
                :disabled="isReadOnly"
                :placeholder="t('education.orderingItemPlaceholder')"
                @update:model-value="
                  q.items![oi] = String($event);
                  syncOrderingAnswerKey(q);
                "
              />
              <AppButton
                :label="t('education.moveUp')"
                v-if="!isReadOnly"
                type="button"
                :disabled="oi === 0"
                @click="moveOrderingItem(q, oi, -1)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="arrow-up"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.moveDown')"
                v-if="!isReadOnly"
                type="button"
                :disabled="oi === (q.items?.length ?? 1) - 1"
                @click="moveOrderingItem(q, oi, 1)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="arrow-down"
                  :size="18"
                />
              </AppButton>
              <AppButton
                :label="t('education.removeOrderingItem')"
                v-if="!isReadOnly && (q.items?.length ?? 0) > 2"
                type="button"
                @click="removeOrderingItem(q, oi)"
                variant="secondary"
                size="xs"
                tooltip
              >
                <AppIcon
                  name="close"
                  :size="18"
                />
              </AppButton>
            </div>
            <AppButton
              v-if="!isReadOnly"
              type="button"
              @click="addOrderingItem(q)"
              variant="secondary"
              size="s"
            >
              + {{ t('education.addOrderingItem') }}
            </AppButton>
          </div>

          <!-- Explanation -->
          <AppInput
            :id="`asm-explanation-${q.id}`"
            v-model="q.explanation"
            :label="t('education.explanationLabel')"
            :disabled="isReadOnly"
          />
        </AppCard>

        <!-- Add Question Palette -->
        <AppCard
          v-if="!isReadOnly"
          class="edu-add-palette edu-assessment-stack"
          as="section"
        >
          <h2 class="edu-add-palette__title">{{ t('education.addQuestion') }}</h2>
          <div class="edu-add-palette__grid">
            <AppButton
              v-for="qt in QUESTION_TYPES"
              :key="qt"
              type="button"
              @click="addQuestion(qt)"
              variant="secondary"
              size="s"
            >
              + {{ t(`education.questionType_${qt}`) }}
            </AppButton>
          </div>
        </AppCard>
      </div>

      <!-- Right Column: Server-Supported Assessment Settings -->
      <aside class="edu-editor-sidebar">
        <AppCard
          class="edu-settings-card edu-assessment-stack"
          as="section"
        >
          <h2 class="edu-settings-card__title">{{ t('education.exerciseSettings') }}</h2>

          <AppInput
            id="asm-pass"
            v-model.number="passingScorePercent"
            :label="t('education.assessmentPassingScore')"
            type="number"
            min="0"
            max="100"
            :disabled="isReadOnly"
          />

          <AppInput
            id="asm-time"
            :model-value="timeLimitMinutes ?? ''"
            @update:model-value="timeLimitMinutes = $event === '' ? null : Number($event)"
            :label="`${t('education.assessmentTimeLimit')} (${t('education.minutes')})`"
            type="number"
            min="1"
            max="240"
            :disabled="isReadOnly"
            :placeholder="t('education.noTimeLimit')"
          />

          <AppInput
            id="asm-attempts"
            v-model.number="maxAttempts"
            :label="t('education.assessmentMaxAttempts')"
            type="number"
            :min="props.mode === 'activity' ? 0 : 1"
            max="20"
            :disabled="isReadOnly"
          />

          <AppDropdown
            id="asm-grading"
            v-model="gradingPolicy"
            :label="t('education.assessmentGradingPolicy')"
            :options="gradingOptions"
            show-label
            :disabled="isReadOnly"
          />

          <AppDropdown
            id="asm-reveal"
            v-model="revealAnswersPolicy"
            :label="t('education.assessmentRevealPolicy')"
            :options="revealOptions"
            show-label
            :disabled="isReadOnly"
          />

          <AppCheckbox
            id="asm-shuffle-questions"
            v-model="shuffleQuestions"
            :label="t('education.assessmentShuffleQuestions')"
            :disabled="isReadOnly"
          />
          <AppCheckbox
            id="asm-shuffle-options"
            v-model="shuffleOptions"
            :label="t('education.assessmentShuffleOptions')"
            :disabled="isReadOnly"
          />
          <AppCheckbox
            id="asm-open-practice"
            v-model="openPractice"
            :label="t('education.assessmentOpenPractice')"
            :disabled="isReadOnly"
          />
        </AppCard>
      </aside>
    </div>

    <QuestionBankDrawer
      :open="showBankDrawer"
      :mode="props.mode"
      :organization-id="props.organizationId"
      @close="showBankDrawer = false"
      @select="onImportFromBank"
    />
  </div>
</template>

<style scoped>
.edu-assessment-editor {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  color: var(--text-1);
}

.edu-editor-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12) var(--space-16);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-l);
}

.edu-editor-bar__left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
}

.edu-editor-bar__title {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  margin: 0;
}

.edu-editor-bar__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-4);
}

.edu-editor-bar__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.edu-editor-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: var(--space-16);
  align-items: start;
}

.edu-editor-main {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.edu-assessment-stack {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}

.edu-questions-toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-4) 0;
}

.edu-question-card__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-8);
}

.edu-question-card__meta,
.edu-question-card__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.edu-question-num {
  font-weight: var(--type-h3-weight);
}

.edu-points-input {
  width: 96px;
}

.edu-q-options,
.edu-q-matching,
.edu-q-ordering {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.edu-q-option-row,
.edu-q-pair-row,
.edu-q-order-row {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

.edu-q-tf {
  display: flex;
  gap: var(--space-8);
}

.edu-q-numeric {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-12);
}

.edu-q-hint {
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  margin: 0;
}

.edu-add-palette__title,
.edu-settings-card__title {
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin: 0;
}

.edu-add-palette__grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.edu-notice {
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
}

.edu-notice--success {
  background: var(--success-soft);
  border-color: var(--success);
}

.edu-notice--error {
  background: var(--danger-soft);
  border-color: var(--danger);
}

.edu-notice--info {
  background: color-mix(in srgb, var(--accent) 10%, var(--surface));
  border-color: var(--accent);
}

.edu-immutable-banner {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--accent);
  background: color-mix(in srgb, var(--accent) 8%, var(--surface));
}

.edu-immutable-banner__text p {
  margin: var(--space-4) 0 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}

.edu-immutable-banner__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.edu-versions-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.edu-versions-list__item {
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
  padding: var(--space-6) 0;
  border-bottom: 1px solid var(--border);
}

@media (max-width: 900px) {
  .edu-editor-layout {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 600px) {
  .edu-q-numeric {
    grid-template-columns: 1fr;
  }
  .edu-q-pair-row {
    flex-wrap: wrap;
  }
}
</style>
