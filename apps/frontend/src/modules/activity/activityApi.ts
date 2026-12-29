import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';

interface ActivityPage<T> {
  items: T[];
  offset: number;
  limit: number;
  nextOffset: number | null;
}

function pageQuery(params?: { offset?: number; limit?: number }): URLSearchParams {
  const query = new URLSearchParams();
  if (params?.offset !== undefined) query.set('offset', String(params.offset));
  if (params?.limit !== undefined) query.set('limit', String(params.limit));
  return query;
}

export interface ActivityModule {
  code: string;
  available: boolean;
  enabled: boolean;
}

export interface ActivityModules {
  items: ActivityModule[];
  canManage: boolean;
}

export interface ActivityPluginDescriptor {
  code: string;
  version: number;
  title: string;
  category: string;
  capabilities: string[];
  configSchema: Record<string, unknown>;
  defaultConfig: Record<string, unknown>;
}

export interface CpsResult {
  mode: 'time' | 'clicks';
  target: number;
  clicks: number;
  elapsedMs: number;
  cps: number;
}

// PostgreSQL returns decimal strings for aggregate and history values.
export type ActivityScore = number | `${number}` | null;

export interface ActivityAnalytics {
  summary: {
    totalAttempts: number;
    completedAttempts: number;
    passedAttempts: number;
    averagePercentage: ActivityScore;
    bestPercentage: ActivityScore;
    currencyBalance?: number;
    typingResultCount?: number;
    typingBestWpm?: number | null;
    typingBestAccuracy?: number | null;
    typingAverageWpm?: number | null;
    typingBestConsistency?: number | null;
    cpsRecords?: CpsResult[];
  };
  recentAttempts: Array<Record<string, unknown>>;
}

export interface ActivityAssignment {
  dueAt?: string | null;
  versionNumber?: number;
  canRevoke?: boolean;
  myBestPercentage?: ActivityScore;
  id: string;
  activityId: string;
  targetType: string;
  targetId: string | null;
  createdAt: string;
}

export interface ActivityItem {
  id: string;
  authorPersonId?: string | null;
  pluginCode: string;
  pluginTitle: string;
  category: string;
  title: string;
  description: string;
  status: 'DRAFT' | 'PUBLISHED' | 'CLOSED' | 'ARCHIVED';
  visibility: string;
  tags: string[];
  activeVersionId: string | null;
  versionNumber: number;
  instructions?: string;
  config?: Record<string, unknown>;
  content?: Record<string, unknown>;
  timeLimitSeconds: number | null;
  passingScorePercent: number;
  maxAttempts: number;
  gradingPolicy?: string;
  revealAnswersPolicy?: 'never' | 'immediate' | 'after_grading' | 'deadline';
  updatedAt: string;
  canStartOpenPractice?: boolean;
  myAttemptsCount?: number;
  myBestPercentage?: ActivityScore;
  questionsCount?: number;
  attemptsCount?: number;
  avgScore?: ActivityScore;
}

export interface QuizChoice {
  team: number | null;
  optionId: string | null;
}

export interface QuizProgress {
  started: boolean;
  teams: string[];
  scores: number[];
  played: Array<QuizChoice & { questionId: string; correct: boolean; points: number }>;
}

export interface TypingClock {
  state: 'waiting' | 'running' | 'paused' | 'stopped';
  elapsedMs: number;
}

export interface ActivityAttempt {
  typingClock?: TypingClock;
  id: string;
  activityId: string;
  versionId: string;
  assignmentId: string | null;
  participantPersonId: string;
  state:
    | 'CREATED'
    | 'IN_PROGRESS'
    | 'SUBMITTED'
    | 'PENDING_REVIEW'
    | 'EVALUATED'
    | 'COMPLETED'
    | 'EXPIRED'
    | 'CANCELLED'
    | 'INVALIDATED';
  revision: number;
  seed: number;
  pluginCode: string;
  activityTitle: string;
  config: Record<string, unknown>;
  exercise: Record<string, unknown>;
  answers: Record<string, unknown>;
  quiz?: QuizProgress;
  telemetry: Record<string, unknown>;
  evaluation: {
    rawScore?: number;
    maxScore?: number;
    percentage?: number;
    passed?: boolean;
    requiresManualReview?: boolean;
    breakdown?: Array<Record<string, unknown>>;
    metrics?: Record<string, unknown>;
    telemetryVerified?: boolean;
    feedback?: string;
  };
  rawScore: ActivityScore;
  maxScore: ActivityScore;
  percentage: ActivityScore;
  passed: boolean | null;
  startedAt: string | null;
  expiresAt: string | null;
  serverNow?: string;
  remainingSeconds?: number | null;
  submittedAt: string | null;
  evaluatedAt: string | null;
  resultsPublishedAt?: string | null;
  resultsPublished?: boolean;
  revealAnswersPolicy?: string;
  canRevealAnswers?: boolean;
  canReview?: boolean;
  passingScorePercent?: number;
  reviewNotes: string | null;
  resultHistory?: Array<{
    id: string;
    fromState: string | null;
    toState: string;
    actorPersonId: string | null;
    reason: string;
    metadata: Record<string, unknown>;
    createdAt: string;
  }>;
}

export interface ActivityAttemptSummary {
  id: string;
  activityId: string;
  versionId: string;
  versionNumber: number;
  assignmentId: string | null;
  participantPersonId: string;
  participantName: string;
  state: ActivityAttempt['state'];
  rawScore: number | null;
  maxScore: number | null;
  percentage: number | null;
  passed: boolean | null;
  startedAt: string | null;
  submittedAt: string | null;
  evaluatedAt: string | null;
  resultsPublishedAt: string | null;
  reviewNotes: string | null;
  requiresManualReview: boolean;
}

export interface ActivityFinishedResult {
  attemptId: string;
  state: ActivityAttempt['state'];
  score: number;
  maxScore: number;
  percentage: number;
  passed: boolean;
  breakdown?: Array<Record<string, unknown>>;
  feedback?: string;
}

export interface UniversalQuestionBankItem {
  id: string;
  category: string;
  tags: string[];
  difficulty: number;
  questionType: string;
  content: Record<string, unknown>;
  answerKey: unknown;
  explanation: string;
  defaultPoints: number;
  archivedAt: string | null;
  updatedAt: string;
}

export interface QuestionImportResult {
  importedCount: number;
  skippedCount: number;
  items: Omit<UniversalQuestionBankItem, 'updatedAt' | 'archivedAt'>[];
}

export const activityApi = {
  async listModules(organizationId: string, signal?: AbortSignal): Promise<ActivityModules> {
    return coreAdminHttp.request('/activity/modules', {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async setModule(
    organizationId: string,
    code: string,
    enabled: boolean,
  ): Promise<ActivityModules> {
    return coreAdminHttp.request(`/activity/modules/${encodeURIComponent(code)}`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: { enabled },
    });
  },

  async listPlugins(
    organizationId: string,
    signal?: AbortSignal,
  ): Promise<{ items: ActivityPluginDescriptor[] }> {
    return coreAdminHttp.request('/activity/plugins', {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async listActivities(
    organizationId: string,
    params?: { status?: string; pluginCode?: string; q?: string; offset?: number; limit?: number },
    signal?: AbortSignal,
  ): Promise<ActivityPage<ActivityItem>> {
    const q = pageQuery(params);
    if (params?.status) q.set('status', params.status);
    if (params?.pluginCode) q.set('pluginCode', params.pluginCode);
    if (params?.q) q.set('q', params.q);
    const qs = q.toString();
    return coreAdminHttp.request(`/activity/items${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async getActivity(
    organizationId: string,
    id: string,
    signal?: AbortSignal,
  ): Promise<ActivityItem> {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(id)}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async createActivity(
    organizationId: string,
    payload: Record<string, unknown>,
  ): Promise<ActivityItem> {
    return coreAdminHttp.request('/activity/items', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async updateActivity(
    organizationId: string,
    id: string,
    payload: Record<string, unknown>,
  ): Promise<ActivityItem> {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(id)}`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async duplicateActivity(organizationId: string, id: string): Promise<ActivityItem> {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(id)}/duplicate`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: {},
    });
  },

  async listVersions(
    organizationId: string,
    activityId: string,
    signal?: AbortSignal,
  ): Promise<
    Array<{
      id: string;
      versionNumber: number;
      title: string;
      instructions: string;
      timeLimitSeconds: number | null;
      passingScorePercent: number;
      maxAttempts: number;
      revealAnswersPolicy: string;
      gradingPolicy: string;
      questionsCount: number;
      attemptsCount: number;
      createdAt: string;
    }>
  > {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(activityId)}/versions`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async startAttempt(
    organizationId: string,
    activityId: string,
    payload?: {
      config?: Record<string, unknown>;
      assignmentId?: string;
      idempotencyKey?: string;
      resumeActive?: boolean;
      resumeLatestOnLimit?: boolean;
      repeatAttemptId?: string;
    },
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(activityId)}/attempts`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload ?? {},
    });
  },

  async bootstrapPlugin(
    organizationId: string,
    pluginCode: string,
    signal?: AbortSignal,
  ): Promise<ActivityItem> {
    return coreAdminHttp.request(`/activity/plugins/${encodeURIComponent(pluginCode)}/bootstrap`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: {},
      signal,
    });
  },

  async getAttempt(
    organizationId: string,
    attemptId: string,
    signal?: AbortSignal,
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async saveDraft(
    organizationId: string,
    attemptId: string,
    payload: {
      answers?: Record<string, unknown>;
      typingAction?: 'pause' | 'resume';
      telemetry?: Record<string, unknown>;
      revision: number;
    },
  ): Promise<{
    saved: boolean;
    revision: number;
    quiz?: QuizProgress;
    serverNow?: string;
    remainingSeconds?: number | null;
    typingClock?: TypingClock;
    expiresAt?: string | null;
  }> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}/draft`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async submitAttempt(
    organizationId: string,
    attemptId: string,
    payload: {
      submission: Record<string, unknown>;
      telemetry?: Record<string, unknown>;
      revision: number;
      idempotencyKey?: string;
    },
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}/submit`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async listActivityAttempts(
    organizationId: string,
    activityId: string,
    params?: { state?: string; offset?: number; limit?: number },
    signal?: AbortSignal,
  ): Promise<ActivityPage<ActivityAttemptSummary>> {
    const q = pageQuery(params);
    if (params?.state) q.set('state', params.state);
    const qs = q.toString();
    return coreAdminHttp.request(
      `/activity/items/${encodeURIComponent(activityId)}/attempts${qs ? '?' + qs : ''}`,
      {
        method: 'GET',
        headers: organizationHeaders(organizationId),
        signal,
      },
    );
  },

  async reviewAttempt(
    organizationId: string,
    attemptId: string,
    payload: {
      revision?: number;
      rawScore?: number;
      questionReviews?: Array<{
        questionId: string;
        pointsEarned: number;
        comment?: string;
        correct?: boolean;
      }>;
      reviewNotes?: string;
      publish?: boolean;
    },
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}/review`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async regradeAttempt(
    organizationId: string,
    attemptId: string,
    payload?: { resetManual?: boolean; revision?: number },
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}/regrade`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload ?? {},
    });
  },

  async publishAttemptResults(
    organizationId: string,
    attemptId: string,
    publish = true,
    revision?: number,
  ): Promise<ActivityAttempt> {
    return coreAdminHttp.request(`/activity/attempts/${encodeURIComponent(attemptId)}/publish`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { publish, revision },
    });
  },

  async listQuestionBank(
    organizationId: string,
    params?: {
      offset?: number;
      limit?: number;
      archived?: boolean;
      category?: string;
      difficulty?: number;
      type?: string;
      q?: string;
    },
    signal?: AbortSignal,
  ): Promise<ActivityPage<UniversalQuestionBankItem>> {
    const q = pageQuery(params);
    if (params?.archived) q.set('archived', '1');
    if (params?.category) q.set('category', params.category);
    if (params?.difficulty) q.set('difficulty', String(params.difficulty));
    if (params?.type) q.set('type', params.type);
    if (params?.q) q.set('q', params.q);
    const qs = q.toString();
    return coreAdminHttp.request(`/activity/question-bank${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async createQuestionBankItem(
    organizationId: string,
    payload: Record<string, unknown>,
  ): Promise<UniversalQuestionBankItem> {
    return coreAdminHttp.request('/activity/question-bank', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async importQuestionBank(
    organizationId: string,
    items: Record<string, unknown>[],
    signal: AbortSignal,
  ): Promise<QuestionImportResult> {
    return coreAdminHttp.request('/activity/question-bank/import', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { items },
      signal,
    });
  },

  async archiveQuestionBankItem(
    organizationId: string,
    id: string,
    restore = false,
  ): Promise<{ id: string; archived: boolean }> {
    return coreAdminHttp.request(`/activity/question-bank/${encodeURIComponent(id)}/archive`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { restore },
    });
  },

  async analytics(
    organizationId: string,
    params?: { pluginCode?: string; personId?: string },
    signal?: AbortSignal,
  ): Promise<ActivityAnalytics> {
    const q = new URLSearchParams();
    if (params?.pluginCode) q.set('pluginCode', params.pluginCode);
    if (params?.personId) q.set('personId', params.personId);
    const qs = q.toString();
    return coreAdminHttp.request(`/activity/analytics${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async assignActivity(
    organizationId: string,
    activityId: string,
    payload: {
      targetType: string;
      targetId?: string;
      opensAt?: string;
      dueAt?: string;
      allowLate?: boolean;
    },
  ): Promise<Record<string, unknown>> {
    return coreAdminHttp.request(`/activity/items/${encodeURIComponent(activityId)}/assignments`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async revokeAssignment(
    organizationId: string,
    assignmentId: string,
  ): Promise<{ id: string; status: 'CANCELLED'; revokedAt: string }> {
    return coreAdminHttp.request(
      `/activity/assignments/${encodeURIComponent(assignmentId)}/revoke`,
      {
        method: 'POST',
        headers: organizationHeaders(organizationId),
      },
    );
  },
  async listAssignments(
    organizationId: string,
    params?: {
      targetId?: string;
      activityId?: string;
      offset?: number;
      limit?: number;
      runnableOnly?: boolean;
    },
    signal?: AbortSignal,
  ): Promise<ActivityPage<ActivityAssignment>> {
    const q = pageQuery(params);
    if (params?.runnableOnly) q.set('runnableOnly', '1');
    if (params?.targetId) q.set('targetId', params.targetId);
    if (params?.activityId) q.set('activityId', params.activityId);
    const qs = q.toString();
    return coreAdminHttp.request(`/activity/assignments${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },
};
