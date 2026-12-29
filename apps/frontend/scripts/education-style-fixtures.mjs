import { createHash } from 'node:crypto';

// Synthetic records use the same public contracts as the Education pages.
export function educationStyleFixtures({
  uuid,
  now,
  organizationId,
  personId,
  studentId,
  studentPersonId,
  group,
  roster,
  lesson,
  activity,
  typingAttemptId,
}) {
  const programId = uuid(57);
  const completedLessonId = uuid(979);
  const moduleId = uuid(961);
  const homeworkId = uuid(962);
  const submissionId = uuid(963);
  const recipientId = uuid(964);
  const assessmentAttemptId = uuid(965);
  const logicAttemptId = uuid(966);
  const typingActivityId = uuid(942);
  const logicActivityId = uuid(967);
  const material = {
    id: uuid(968),
    name: 'Lesson notes.txt',
    mime: 'text/plain',
    sizeBytes: 120,
    createdAt: now,
  };
  const programSummary = {
    id: programId,
    name: 'Fixture program',
    description: 'Curriculum overview',
    version: 1,
    archivedAt: null,
  };
  const program = {
    ...programSummary,
    modules: [
      {
        id: moduleId,
        name: 'Fixture module',
        description: 'Module overview',
        version: 1,
        position: 1,
        archivedAt: null,
        lessons: [
          {
            id: uuid(969),
            title: 'Fixture curriculum lesson',
            description: 'Lesson description',
            version: 1,
            position: 1,
            archivedAt: null,
          },
        ],
      },
    ],
  };
  const child = {
    id: studentId,
    personId: studentPersonId,
    name: 'Style learner',
    organizationId,
    organizationName: 'Style fixture school',
    groups: [{ id: group.id, name: group.name }],
  };
  const diaryLesson = {
    ...lesson,
    status: 'completed',
    attendance: 'present',
    resultStatus: 'mastered',
    resultComment: 'Completed exercise independently',
    topic: 'Algorithms',
    summary: 'Practice with a real example',
  };
  const definition = (code, id, name, kind) => ({
    id,
    code,
    name,
    kind,
    contractVersion: 1,
    enabled: true,
    config: {},
    metrics: [],
    requiredPermission: 'education.activities.assign',
  });
  const definitions = [
    definition('platform-typing', typingActivityId, 'Typing Arena', 'typing'),
    definition('platform-logic', logicActivityId, 'Logic Lab', 'web-game'),
    definition('platform-assessment', uuid(944), 'Assessment Studio', 'test'),
  ];
  const bestTyping = {
    attemptId: typingAttemptId,
    durationSeconds: 15,
    language: 'en',
    keystrokes: 70,
    correctChars: 67,
    errors: 3,
    wpm: 93,
    accuracy: 95,
    createdAt: now,
  };
  const history = [
    {
      attemptId: typingAttemptId,
      createdAt: now,
      language: 'en',
      accuracy: 95,
      errors: 3,
      wpm: 93,
    },
    {
      attemptId: uuid(970),
      createdAt: '2026-11-03T00:00:00Z',
      language: 'ru',
      accuracy: 90,
      errors: 4,
      wpm: 50,
    },
  ];
  const achievement = {
    code: 'fixture-achievement',
    name: 'Keyboard milestone',
    description: 'Completed practice',
    ruleVersion: 1,
    unlockedAt: now,
    sourceType: null,
    sourceId: null,
    progress: { current: 1, target: 1 },
  };
  const progress = {
    typing: { attempts: 12, bestWpm: 93, averageAccuracy: 95, history },
    logic: {
      attempts: 2,
      bestScore: 4,
      history: [
        {
          attemptId: logicAttemptId,
          createdAt: now,
          language: 'en',
          accuracy: 80,
          errors: 1,
          score: 4,
        },
      ],
    },
    completedAssignments: 3,
    achievements: [achievement],
  };
  const attemptSummary = {
    id: typingAttemptId,
    activityId: typingActivityId,
    activityCode: 'platform-typing',
    activityName: 'Typing Arena',
    status: 'finished',
    source: 'practice',
    startedAt: now,
    finishedAt: now,
    wpm: 93,
    accuracy: 95,
  };
  const homework = {
    id: homeworkId,
    organizationId,
    title: 'Fixture homework',
    description: 'Homework description',
    instructions: 'Write a short answer',
    type: 'text',
    groupId: group.id,
    studentIds: [studentId],
    lessonId: lesson.id,
    dueAt: '2099-01-01T00:00:00Z',
    allowLate: true,
    activityCode: null,
    activityConfig: {},
    maxAttempts: 1,
    attemptPolicy: 'first',
    status: 'PUBLISHED',
    version: 1,
    createdAt: now,
    files: [material],
    assigned: 1,
    submitted: 1,
    pendingReview: 1,
    returned: 0,
  };
  const submission = {
    id: submissionId,
    recipientId,
    studentId,
    personId: studentPersonId,
    state: 'SUBMITTED',
    version: 1,
    text: 'Example answer',
    currentVersion: null,
    versions: [],
    reviews: [],
    files: [],
    selectedActivityAttemptId: null,
    activityResult: null,
  };
  const answer = {
    assignment: homework,
    now,
    recipient: {
      id: recipientId,
      name: child.name,
      studentId,
      activityAssignmentId: null,
      activityId: null,
    },
    submission,
  };
  const recipient = {
    recipientId,
    studentId,
    personId: studentPersonId,
    name: child.name,
    submissionId,
    state: 'SUBMITTED',
    version: 1,
    submittedAt: now,
    late: false,
    resultStatus: null,
  };
  const parentHomework = {
    ...homework,
    submissionState: 'SUBMITTED',
    submittedAt: now,
    review: null,
    materials: [material],
  };
  const attendance = { present: 18, absent: 2, pending: 0, total: 20 };
  const studentDashboard = {
    nextLesson: diaryLesson,
    groups: [group],
    recentResults: [diaryLesson],
    activities: definitions,
    pendingAttempts: [],
    bestTyping,
    upcomingLessons: [diaryLesson],
    assessments: [],
    homeworkOverview: null,
    recentActivityResults: [attemptSummary],
    recentAchievements: [{ id: uuid(971), name: achievement.name, unlockedAt: now }],
  };
  const fileText = 'Fixture document contents.';
  const sha256 = createHash('sha256').update(fileText).digest('hex');
  const file = {
    id: uuid(972),
    path: 'projects/week-one/code.txt',
    version: 2,
    sizeBytes: Buffer.byteLength(fileText),
    sha256,
    createdAt: now,
  };
  const classroom = { id: uuid(973), name: 'Fixture classroom', createdAt: now, archivedAt: null };
  const device = {
    id: uuid(974),
    name: 'Fixture computer',
    number: 'PC-42',
    classroomId: classroom.id,
    classroomName: classroom.name,
    status: 'RECOVERY_REQUIRED',
    enrollmentState: 'confirmed',
    lastSeenAt: now,
    createdAt: now,
  };
  const deviceDetail = {
    ...device,
    stateVersion: 7,
    availableActions: ['retry_recovery'],
    activeSession: { id: uuid(1094), status: 'FAILED', desiredStatus: 'CLOSED' },
    sessions: [],
    commands: [],
    progress: { stage: 'sync_out', completed: 2, total: 3 },
    lastError: null,
    recovery: { required: true, reason: 'FAILED', retryAllowed: true },
    online: true,
  };
  const question = {
    id: 'fixture-question',
    questionType: 'short_text',
    prompt: 'Enter the word Platform',
    points: 1,
    content: {},
    answerKey: 'Platform',
  };
  const assessment = { ...activity, content: { questions: [question] } };
  const assessmentAttempt = {
    id: assessmentAttemptId,
    activityId: activity.id,
    versionId: activity.activeVersionId,
    assignmentId: null,
    participantPersonId: studentPersonId,
    state: 'EVALUATED',
    revision: 1,
    seed: 1,
    pluginCode: 'platform-assessment',
    activityTitle: activity.title,
    config: {},
    exercise: { questions: [question] },
    answers: { 'fixture-question': 'Platform' },
    telemetry: {},
    evaluation: { rawScore: 1, maxScore: 1, percentage: 100, passed: true },
    rawScore: 1,
    maxScore: 1,
    percentage: 100,
    passed: true,
    startedAt: now,
    expiresAt: null,
    submittedAt: now,
    evaluatedAt: now,
    reviewNotes: null,
    canRevealAnswers: true,
    resultsPublished: true,
  };
  const logicAttempt = {
    ...assessmentAttempt,
    id: logicAttemptId,
    activityId: logicActivityId,
    pluginCode: 'platform-logic',
    activityTitle: 'Logic Lab',
    exercise: {
      rounds: [
        {
          id: 'logic-round',
          kind: 'sequence',
          prompt: '2, 4, 6, ?',
          options: ['8', '10'],
        },
      ],
      language: 'en',
    },
    answers: {},
    evaluation: {
      rawScore: 4,
      maxScore: 5,
      percentage: 80,
      passed: true,
      metrics: { correctAnswers: 4, totalRounds: 5, accuracy: 80, errorCount: 1 },
    },
    rawScore: 4,
    maxScore: 5,
    percentage: 80,
  };
  const childPrefix = `/api/education/parent/children/${studentId}`;
  let resultsAvailable = false;
  const page = (items, url) => ({
    items,
    offset: Number(url.searchParams.get('offset') ?? 0),
    limit: 50,
    nextOffset: null,
  });
  const progressSummary = { assigned: 1, completed: 0, pendingReview: 1, returned: 0, overdue: 0 };
  const read = (url, method, base) => {
    const path = url.pathname;
    if (path === '/api/education/context')
      return {
        organizations: [
          {
            id: organizationId,
            name: child.organizationName,
            teacher: true,
            student: true,
            parent: true,
          },
        ],
        personId,
        displayName: 'Style Teacher',
        locale: 'en',
        timezone: 'UTC',
      };
    if (path === '/api/education/parent/context')
      return {
        personId,
        displayName: 'Style Parent',
        locale: 'en',
        timezone: 'UTC',
        children: [child],
      };
    if (path === '/api/workspace/dashboard' && url.searchParams.get('view') === 'student')
      return {
        organizationId,
        roleContext: 'student',
        availableModules: ['education'],
        summary: {},
        widgets: [
          { id: 'education.student', data: studentDashboard },
          { id: 'notifications.unread', data: { unreadCount: 1 } },
        ],
        quickActions: [],
        recentActivity: [],
      };
    if (path === `${childPrefix}/home`)
      return {
        child,
        nextLesson: diaryLesson,
        results: [diaryLesson],
        homework: [parentHomework],
        attendance,
        unreadCount: 1,
      };
    if (path === `${childPrefix}/progress`)
      return {
        programs: [],
        attendance,
        homework: { total: 1, submitted: 1, reviewed: 0, returned: 0 },
        typing: [bestTyping],
        activities: [],
        achievements: [achievement],
        activityProgress: progress,
      };
    if (path === `${childPrefix}/homework`) return page([parentHomework], url);
    if (path === `${childPrefix}/schedule` || path === '/api/education/student/schedule')
      return {
        from: url.searchParams.get('from'),
        to: url.searchParams.get('to'),
        timezone: 'UTC',
        items: [
          {
            ...diaryLesson,
            startsAt: `${url.searchParams.get('from')}T10:00:00Z`,
            endsAt: `${url.searchParams.get('from')}T11:00:00Z`,
          },
        ],
      };
    if (path === `${childPrefix}/diary` || path === '/api/education/student/lessons')
      return page([diaryLesson], url);
    if (path === `/api/education/student/lessons/${lesson.id}`)
      return { ...diaryLesson, materials: [material] };
    if (path === '/api/education/student/home') return studentDashboard;
    if (path === '/api/education/student/activity-progress') return progress;
    if (path === `/api/education/students/${studentId}/guardians`)
      return { items: [], canManage: true, canConfirm: false };
    if (path === `/api/education/students/${studentId}/guardians/history`) return page([], url);
    if (path === '/api/education/student/curriculum-progress') return { programs: [] };
    if (path === '/api/education/student/achievements') return { items: [achievement] };
    if (path === '/api/education/student/attempts') return page([attemptSummary], url);
    if (path === '/api/education/student/typing')
      return { ...page([bestTyping], url), best: bestTyping };
    if (path === '/api/education/student/activities' || path === '/api/education/activities')
      return { items: definitions };
    if (path.startsWith('/api/education/student/activities/')) {
      const item = definitions.find(({ code }) => path.endsWith(`/${code}`));
      if (item) return { ...item, assignments: [] };
    }
    if (path === `/api/activity/plugins/platform-typing/bootstrap`)
      return {
        ...activity,
        id: typingActivityId,
        pluginCode: 'platform-typing',
        title: 'Typing Arena',
        category: 'typing',
      };
    if (path === `/api/activity/plugins/platform-logic/bootstrap`)
      return {
        ...activity,
        id: logicActivityId,
        pluginCode: 'platform-logic',
        title: 'Logic Lab',
        category: 'logic',
      };
    if (path === `/api/activity/attempts/${assessmentAttemptId}`) return assessmentAttempt;
    if (path === `/api/activity/attempts/${logicAttemptId}`) return logicAttempt;
    if (path === `/api/activity/items/${activity.id}/attempts` && method === 'GET')
      return {
        items: resultsAvailable
          ? [
              {
                id: assessmentAttemptId,
                participantPersonId: studentPersonId,
                participantName: child.name,
                state: 'EVALUATED',
                rawScore: 1,
                maxScore: 1,
                percentage: 100,
                passed: true,
                submittedAt: now,
                evaluatedAt: now,
              },
            ]
          : [],
      };
    if (path === `/api/activity/items/${activity.id}`) return assessment;
    if (path === `/api/education/programs/${programId}`) return program;
    if (path === '/api/education/lessons/current' || path === `/api/education/lessons/${lesson.id}`)
      return lesson;
    if (path === `/api/education/lessons/${lesson.id}/participants`)
      return { items: roster.map((item) => ({ ...item, status: 'present' })) };
    if (path === `/api/education/lessons/${completedLessonId}`)
      return { ...lesson, id: completedLessonId, status: 'completed', completedAt: now };
    if (
      path === `/api/education/lessons/${lesson.id}/results` ||
      path === `/api/education/lessons/${completedLessonId}/results`
    )
      return {
        report: null,
        items: roster.map((item) => ({
          ...item,
          status: 'mastered',
          comment: 'Worked independently',
        })),
      };
    if (path === '/api/education/files' || path === `/api/education/lessons/${lesson.id}/materials`)
      return page([material], url);
    if (path === '/api/education/student/homework' || path === '/api/education/homework')
      return { ...page([homework], url), now };
    if (
      path === '/api/education/student/homework/progress' ||
      path === '/api/education/homework/progress'
    )
      return progressSummary;
    if (
      path === `/api/education/student/homework/${homeworkId}` ||
      path === `/api/education/homework/submissions/${submissionId}`
    )
      return answer;
    if (path === `/api/education/homework/${homeworkId}`) return { assignment: homework, now };
    if (path === `/api/education/homework/${homeworkId}/submissions`)
      return { ...page([recipient], url), now };
    if (path === `/api/education/homework/${homeworkId}/history`) return { ...page([], url), now };
    if (path === '/api/device-management/classrooms') return page([classroom], url);
    if (path === '/api/device-management/devices') return page([device], url);
    if (path === `/api/device-management/devices/${device.id}`) return deviceDetail;
    if (path.startsWith(`/api/device-management/devices/${device.id}/`)) return page([], url);
    if (path === '/api/storage/space')
      return {
        id: uuid(975),
        studentId,
        maxFiles: 100,
        maxBytes: 100000,
        fileCount: 1,
        totalBytes: file.sizeBytes,
        createdAt: now,
      };
    if (path === '/api/storage/conflicts') return page([], url);
    if (path === '/api/storage/files' && method === 'GET') {
      const folder = url.searchParams.get('folder');
      return {
        ...page(folder === 'projects/week-one' ? [file] : [], url),
        folders: folder === '' ? ['projects'] : folder === 'projects' ? ['projects/week-one'] : [],
      };
    }
    if (path === '/api/storage/files/versions')
      return {
        items: [{ id: uuid(976), version: 2, sizeBytes: file.sizeBytes, sha256, createdAt: now }],
      };
    if (path === '/api/storage/tickets' && method === 'POST')
      return {
        id: uuid(977),
        spaceId: uuid(975),
        purpose: 'download',
        path: file.path,
        token: 'fixture',
        expiresAt: '2099-01-01T00:00:00Z',
      };
    if (path === '/api/storage/transfers' && method === 'POST')
      return {
        id: uuid(978),
        ticketId: uuid(977),
        direction: 'download',
        status: 'ready',
        mode: 'single',
        expectedSize: file.sizeBytes,
        expectedSha256: sha256,
        partSize: null,
        totalParts: null,
        request: {
          url: base + '/fixture/student-code.txt',
          method: 'GET',
          headers: {},
          expiresAt: '2099-01-01T00:00:00Z',
        },
        completedParts: [],
        result: null,
      };
    return undefined;
  };
  return {
    read,
    programSummary,
    completedLessonId,
    moduleId,
    homeworkId,
    submissionId,
    assessmentAttemptId,
    logicAttemptId,
    child,
    fileText,
    enableResults: () => {
      resultsAvailable = true;
    },
  };
}
