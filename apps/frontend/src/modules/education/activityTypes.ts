import type { Page } from './educationTypes';
import type { AssessmentQuestion, AssessmentResult } from '@/modules/activity/assessmentTypes';

export type ActivityLanguage = 'ru' | 'en';
export const attemptStatusLabels = {
  running: 'education.attempt_running',
  finished: 'education.attempt_finished',
  expired: 'education.attempt_expired',
  failed: 'education.attempt_failed',
  revoked: 'education.attempt_revoked',
  pending_review: 'education.assessmentAttempt_PENDING_REVIEW',
} as const;
export type AttemptStatus = keyof typeof attemptStatusLabels;
export function isAttemptStatus(status: unknown): status is AttemptStatus {
  return typeof status === 'string' && Object.hasOwn(attemptStatusLabels, status);
}

export const homeworkActivities = [
  { code: 'platform-typing', label: 'education.platformTyping' },
  { code: 'platform-logic', label: 'education.platformLogic' },
  { code: 'platform-math-sprint', label: 'education.platformMathSprint' },
  { code: 'platform-assessment', label: 'education.platformAssessment' },
] as const;

export function activityLabelKey(code: string | null): string {
  return homeworkActivities.find((entry) => entry.code === code)?.label ?? 'education.activity';
}

export function homeworkActivityCode(assignment: { type: string; activityCode: string | null }) {
  if (assignment.type === 'typing') return 'platform-typing';
  return assignment.type === 'activity' ? assignment.activityCode : null;
}

export type TypingMode =
  | 'words'
  | 'sentences'
  | 'numbers'
  | 'code'
  | 'accuracy'
  | 'zen'
  | 'quote'
  | 'custom'
  | 'time'
  | 'keys'
  | 'python'
  | 'js';

export interface ActivityConfig {
  language?: ActivityLanguage;
  timeLimitSeconds?: number;
  rounds?: 5 | 10;
  mode?: TypingMode;
  difficulty?: 1 | 2 | 3;
  minAccuracy?: number;
  targetWpm?: number;
  maxAttempts?: number;
  assessmentId?: string;
  versionId?: string;
  passingScorePercent?: number;
  shuffleQuestions?: boolean;
  shuffleOptions?: boolean;
  revealAnswersPolicy?: 'never' | 'immediate' | 'after_grading' | 'deadline';
}

export interface LogicAnswer {
  roundId: string;
  optionId: string;
}

export interface LogicRound {
  id: string;
  kind: string;
  prompt: string;
  options: { id: string; label: string }[];
}

export interface ActivityExercise {
  attempt: {
    id: string;
    activityCode?: string;
    assignmentId?: string | null;
    status: string;
    config?: ActivityConfig;
    stateVersion?: number;
    state?: {
      typed?: string;
      answers?: LogicAnswer[] | Record<string, unknown>;
      currentRound?: number;
      currentQuestionIndex?: number;
      flaggedQuestions?: string[];
      elapsedSeconds?: number;
    };
    startedAt: string;
  };
  exercise: {
    text?: string;
    title?: string;
    durationSeconds?: 15 | 30 | 60;
    timeLimitSeconds?: number | null;
    passingScorePercent?: number;
    language?: ActivityLanguage;
    mode?: TypingMode;
    difficulty?: number;
    version?: number;
    rounds?: LogicRound[];
    questions?: AssessmentQuestion[];
  };
  result?: LogicResult | AssessmentResult | null;
}

export interface LogicResult {
  attemptId: string;
  correctAnswers: number;
  totalRounds: number;
  errors: number;
  score: number;
  accuracy: number;
  passed: boolean;
  rounds: {
    roundId: string;
    optionId: string | null;
    correctOptionId: string;
    correct: boolean;
    explanation: string;
  }[];
}

export interface Achievement {
  code: string;
  name: string;
  description: string;
  ruleVersion: number;
  unlockedAt: string | null;
  sourceType: string | null;
  sourceId: string | null;
  progress: { current: number; target: number };
}

export interface ActivityHistoryEntry {
  attemptId: string;
  createdAt: string;
  language: ActivityLanguage;
  difficulty?: number;
  wpm?: number;
  speedMeasured?: boolean;
  rawWpm?: number;
  accuracy: number;
  consistency?: number;
  errors: number;
  score?: number;
  correctAnswers?: number;
  totalRounds?: number;
  passed?: boolean;
  type?: string;
  title?: string;
}

export interface ActivityProgress {
  typing: {
    attempts: number;
    bestWpm: number | null;
    averageAccuracy: number | null;
    history: ActivityHistoryEntry[];
  };
  logic: {
    attempts: number;
    bestScore: number | null;
    history: ActivityHistoryEntry[];
  };
  assessments?: {
    attempts: number;
    passedCount: number;
    avgScore: number | null;
    history: ActivityHistoryEntry[];
  };
  achievements: Achievement[];
  completedAssignments: number;
  historyLimit?: number;
  historyTruncated?: boolean;
  logicHistoryIncomplete?: boolean;
}

export interface GroupActivityProgress extends Page<
  ActivityProgress & { studentId: string; name: string }
> {
  from: string;
  to: string;
}

export function defaultActivityConfig(code = 'platform-typing'): ActivityConfig {
  if (code === 'platform-math-sprint') {
    return { language: 'ru', timeLimitSeconds: 60, difficulty: 1 };
  }
  if (code === 'platform-assessment') {
    return {
      passingScorePercent: 60,
      timeLimitSeconds: 1800,
      shuffleQuestions: false,
      shuffleOptions: false,
      maxAttempts: 1,
      revealAnswersPolicy: 'after_grading',
    };
  }
  return code === 'platform-logic'
    ? { language: 'ru', difficulty: 1, rounds: 5 }
    : { language: 'ru', timeLimitSeconds: 30, mode: 'words', difficulty: 1 };
}
