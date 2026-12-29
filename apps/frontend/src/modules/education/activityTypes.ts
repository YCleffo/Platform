import type { ActivityScore } from '@/modules/activity/activityApi';
import type { Page } from './educationTypes';

export type ActivityLanguage = 'ru' | 'en';

export interface ActivityScores {
  rawScore?: ActivityScore;
  maxScore?: ActivityScore;
}

export function hasValidActivityScores(
  item: Record<string, unknown>,
): item is Record<string, unknown> & ActivityScores {
  return [item.rawScore, item.maxScore].every(
    (score) =>
      score == null ||
      (typeof score === 'number' && Number.isFinite(score)) ||
      (typeof score === 'string' &&
        /^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?$/.test(score) &&
        Number.isFinite(Number(score))),
  );
}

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
  rounds?: number;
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
