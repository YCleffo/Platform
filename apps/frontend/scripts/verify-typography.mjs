// Read-only style matrix. HTTP fixtures include populated, empty and safe error states.
// This checks rendered typography/layout; it does not prove backend business lifecycles.
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { educationStyleFixtures } from './education-style-fixtures.mjs';
import {
  blockDashboardHealthRequests,
  featureFlagsFixture,
  shellAction,
  launchBrowser,
  navigateClientSide,
  revealTableRow,
  stableScreenshot,
  verifyChatActions,
  workspaceFixture,
} from './e2e-support.mjs';

const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const base = process.env.BASE_URL ?? 'http://localhost:5173';
const educationOnly = process.argv.includes('--education-only');
const browser = await launchBrowser();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await blockDashboardHealthRequests(context);
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'en');
  localStorage.setItem('platform.theme', 'dark');
});
const page = await context.newPage();
const errors = [];
const problems = [];
const states = [];
const fonts = new Set();
page.on('pageerror', (error) => errors.push(`${new URL(page.url()).pathname}: ${error.message}`));
page.on('console', (message) => {
  if (/\[intlify\].*(?:Not found|Fall back|compilation)/i.test(message.text())) {
    const error = `${new URL(page.url()).pathname}: ${message.text()}`;
    if (!errors.includes(error)) errors.push(error);
  }
});
page.on('request', (req) => {
  if (/\.(woff2?|ttf)(?:\?|$)/.test(req.url())) fonts.add(req.url());
});
const uuid = (n) => `01900000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const now = '2026-11-04T00:00:00Z';
const expiry = '2099-01-01T00:00:00Z';
const personId = uuid(3);
const organizationId = uuid(30);
const roomId = uuid(31);
const activityId = uuid(32);
const attemptId = uuid(33);
const practiceAttemptId = uuid(945);
const gameId = uuid(990);
const educationLessonId = uuid(42);
const educationGroupId = uuid(43);
const educationStudentId = uuid(44);
const educationStudentPersonId = uuid(45);
const educationAttentionId = uuid(46);
const chatMessageId = uuid(47);
const chatSenderId = uuid(48);
const educationGroup = {
  id: educationGroupId,
  name: 'Style group',
  studentCount: 3,
  archivedAt: null,
};
const educationGroupPath = `/groups/${educationGroupId}`;
const educationGroupApi = `/api/education${educationGroupPath}`;
const educationGroupRoster = [
  { id: educationStudentId, personId: educationStudentPersonId, name: 'Ученик 2' },
  { id: uuid(49), personId: uuid(50), name: 'Александра Константинова-Волконская' },
  { id: uuid(51), personId: uuid(52), name: 'Ученик 3' },
];
const educationGroupTeachers = {
  ownerAccountId: uuid(53),
  canAssign: true,
  items: [
    { accountId: uuid(53), personId: uuid(54), name: 'Юрий', assigned: true },
    { accountId: uuid(55), personId: uuid(56), name: 'Анна', assigned: false },
  ],
};
let educationCatalogAvailable = true;
const educationLesson = {
  id: educationLessonId,
  groupId: educationGroupId,
  groupName: 'Style group',
  title: 'Style fixture lesson',
  startsAt: '2026-11-04T10:00:00Z',
  endsAt: '2026-11-04T11:00:00Z',
  location: 'Room 1',
  status: 'scheduled',
  studentCount: 12,
};
const chatMessage = {
  id: chatMessageId,
  roomId,
  seq: 1,
  senderPersonId: chatSenderId,
  senderName: 'Alexandra Fixture',
  body: 'A representative chat message with enough text to wrap on narrow screens without hiding the sender or timestamp.',
  kind: 'text',
  mediaAssetId: null,
  replyToId: null,
  forwardedFromMessageId: null,
  forwardedFromRoomId: null,
  metadata: {},
  editedAt: null,
  deletedAt: null,
  deletedForAll: false,
  pinnedAt: null,
  createdAt: now,
  media: null,
  replyTo: null,
  isReadByPeer: false,
  reactions: [],
};
const activity = {
  id: activityId,
  authorPersonId: personId,
  pluginCode: 'platform-assessment',
  pluginTitle: 'Assessment',
  category: 'assessment',
  title: 'Style fixture assessment',
  description: 'A sample assessment for reviewing the layout.',
  status: 'PUBLISHED',
  visibility: 'organization',
  tags: [],
  activeVersionId: uuid(34),
  versionNumber: 1,
  timeLimitSeconds: null,
  passingScorePercent: 60,
  maxAttempts: 1,
  updatedAt: now,
};
const game = {
  id: gameId,
  title: 'Mafia at the table',
  mode: 'table',
  phase: 'lobby',
  round: 0,
  step: 0,
  playerCount: 4,
  isHost: true,
  joined: false,
  createdAt: now,
  winner: null,
};
const educationFixture = educationStyleFixtures({
  uuid,
  now,
  organizationId,
  personId,
  studentId: educationStudentId,
  studentPersonId: educationStudentPersonId,
  group: educationGroup,
  roster: educationGroupRoster,
  lesson: educationLesson,
  activity,
  typingAttemptId: attemptId,
});
const room = {
  id: roomId,
  roomType: 'group',
  title: 'Style fixture chat',
  subject: '',
  description: '',
  lastActivityAt: now,
  createdAt: now,
  myRole: 'member',
  canWrite: true,
  memberCount: 1,
  unreadCount: 0,
  members: [],
  pinnedMessage: null,
};
const account = {
  id: uuid(1),
  code: 'fixture',
  display_name: 'Style fixture',
  legal_name: null,
  status: 'active',
  onboarding_state: 'ready_for_subscription',
  role: 'owner',
  created_at: now,
  updated_at: now,
  permissions: {
    read_account: true,
    view_members: true,
    manage_members: true,
    manage_ownership: true,
    manage_billing: true,
    manage_technical: true,
  },
};
const requestRow = {
  id: uuid(2),
  subjectPersonId: personId,
  representationId: null,
  intakeChannel: 'paper',
  requestType: 'access',
  status: 'submitted',
  submittedAt: now,
  completedAt: null,
  resolutionCode: null,
  deadlines: [],
};
const module = {
  id: uuid(4),
  code: 'education',
  name: 'Education',
  description: 'Module configuration',
  version: '1.0.0',
  settingsSchemaVersion: 1,
  enabled: true,
  installedAt: now,
  enabledAt: now,
  disabledAt: null,
};
const setting = {
  id: uuid(5),
  key: 'appearance.example',
  value: { marker: 'a-long-local-configuration-value-'.repeat(6), version: 1 },
  isPublic: false,
  description: 'Internal configuration',
  createdAt: now,
  updatedAt: now,
};
let mfa = false;
let processingRetries = 0;
let cabinetAuthenticated = false;
const workspacePreferences = new Map();
await context.route('**/fixture/drive-thumbnail.png', (route) =>
  route.fulfill({
    contentType: 'image/png',
    body: Buffer.from(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=',
      'base64',
    ),
  }),
);
await context.route('**/fixture/student-code.txt', (route) =>
  route.fulfill({ contentType: 'text/plain', body: educationFixture.fileText }),
);
const workspace = workspaceFixture(
  [
    'activity',
    'chat',
    'device_management',
    'education',
    'media',
    'notifications',
    'storage',
    'workspace',
  ],
  [{ id: organizationId, name: 'Style fixture' }],
);
await context.route('**/api/**', async (route) => {
  const req = route.request();
  const url = new URL(req.url());
  const path = url.pathname;
  if (!path.startsWith('/api/')) return route.continue();
  const send = (data) => route.fulfill({ status: 200, json: data });
  const core = (data) => send({ status: 'success', data });
  const educationData = educationFixture.read(url, req.method(), base);
  if (educationData !== undefined) return core(educationData);
  if (path === '/api/branding') return core({ name: 'Platform', favicon: null });
  if (path === '/api/chat/organizations')
    return core({ items: [{ id: organizationId, name: 'Style fixture' }], personId });
  if (path === '/api/chat/rooms' || path.startsWith('/api/chat/rooms/'))
    assert.equal(req.headers()['x-platform-organization'], organizationId);
  if (path === '/api/chat/rooms')
    return core({
      items: url.searchParams.get('tab') === 'unread' ? [] : [room],
      hasMore: false,
      offset: 0,
    });
  if (path === `/api/chat/rooms/${roomId}`) return core(room);
  if (path === '/api/workspace/context') return core(workspace.context);
  if (path === '/api/auth/me/capabilities') return core(workspace.capabilities);
  if (path === '/api/auth/me/privacy/collection-notices') return core({ items: [] });
  if (path === '/api/workspace/preferences') {
    const orgId = req.headers()['x-platform-organization'] ?? null;
    if (req.method() === 'PUT') {
      const payload = req.postDataJSON() ?? {};
      if (typeof payload.key === 'string') {
        workspacePreferences.set(`${orgId ?? ''}::${payload.key}`, {
          key: payload.key,
          value: payload.value ?? null,
          organizationId: orgId,
          updatedAt: now,
        });
      }
    }
    const items = Array.from(workspacePreferences.values()).filter(
      (item) => item.organizationId === orgId,
    );
    return core({
      preferences: Object.fromEntries(items.map((item) => [item.key, item.value])),
      items,
    });
  }
  if (path === '/api/workspace/dashboard') {
    const ru = req.headers()['x-client-locale'] === 'ru-RU';
    return core({
      organizationId,
      accountId: uuid(6),
      personId,
      roleContext: {
        isSuperadmin: true,
        isOrgAdmin: true,
        roles: ['core.superadmin'],
        education: { teacher: false, student: false, parent: false, admin: true },
      },
      availableModules: workspace.context.availableModules,
      unavailableProviders: [],
      summary: { activeActivities: 1 },
      widgets: [
        {
          id: 'notifications.unread',
          module: 'notifications',
          title: ru ? 'Уведомления' : 'Notifications',
          data: {
            items: [
              {
                id: uuid(845),
                kind: 'homework_returned',
                title: 'Geometry',
                displayTitle: ru
                  ? 'Домашнее задание возвращено на доработку — Geometry'
                  : 'Homework returned for revision — Geometry',
              },
            ],
          },
        },
      ],
      quickActions: [
        {
          key: 'activity.create',
          module: 'activity',
          route: '/activities/studio',
          label: ru ? 'Создать активность' : 'Create activity',
        },
      ],
      recentActivity: [],
    });
  }
  if (path === '/api/workspace/trash')
    return core({
      items: [
        {
          id: uuid(850),
          entityId: uuid(851),
          entityType: 'media.asset',
          title: 'Trash fixture.png',
          deletedAt: now,
          expiresAt: expiry,
          thumbnailAvailable: false,
        },
      ],
      total: 1,
      hasMore: false,
      offset: 0,
    });
  if (path === '/api/activity/modules')
    return core({
      canManage: true,
      items: ['assessment', 'cps', 'logic', 'mafia', 'math-sprint', 'memory', 'quiz', 'typing'].map(
        (code) => ({
          code: `platform-${code}`,
          available: true,
          enabled: true,
        }),
      ),
    });
  if (path === '/api/activity/mafia/games')
    return core({ items: [game], canCreate: true, nextOffset: null });
  if (path === `/api/activity/mafia/games/${gameId}`)
    return core({
      ...game,
      revision: 1,
      live: true,
      serverTime: now,
      deadline: null,
      hostName: 'Style Teacher',
      settings: {
        mafiaCount: 1,
        detective: true,
        doctor: true,
        nightSeconds: 45,
        discussionSeconds: 90,
        voteSeconds: 45,
      },
      players: ['Alex', 'Sam', 'Daria', 'Olivia'].map((name, index) => ({
        id: uuid(991 + index),
        name,
        alive: true,
        ready: true,
        role: null,
      })),
      me: null,
      votes: [],
      checks: [],
      eliminatedId: null,
      actions: ['start', 'finish'],
      newGameId: null,
    });
  if (path === '/api/activity/plugins')
    return core({
      items: [
        {
          code: activity.pluginCode,
          version: 1,
          title: activity.pluginTitle,
          category: activity.category,
          capabilities: ['authoring'],
          configSchema: {},
          defaultConfig: {},
        },
      ],
    });
  if (path === '/api/workspace/operations')
    return core({ items: [], total: 0, hasMore: false, offset: 0 });
  if (path === `/api/chat/rooms/${roomId}/messages`)
    return core({ items: [chatMessage], total: 1, hasMore: false, offset: 0 });
  if (path === '/api/education/today/header')
    return core({
      displayName: 'Style Teacher',
      avatarFileId: null,
      personId,
      date: '2026-11-04',
      now: '2026-11-04T10:00:00Z',
      greeting: 'morning',
      locale: 'en',
      timezone: 'UTC',
      unreadCount: 3,
    });
  if (path === '/api/education/schedule') {
    const from = url.searchParams.get('from') ?? '2026-11-02';
    const to = url.searchParams.get('to') ?? '2026-11-08';
    return core({ from, to, timezone: 'UTC', lessons: [educationLesson], events: [] });
  }
  if (path === '/api/education/timeline') {
    const date = url.searchParams.get('date') ?? '2026-11-04';
    return core({
      date,
      timezone: 'UTC',
      items: [{ ...educationLesson, kind: 'lesson' }],
    });
  }
  if (path === '/api/education/lessons/next') return core(educationLesson);
  if (path === '/api/education/attention')
    return core({
      date: '2026-11-04',
      items: [
        {
          id: educationAttentionId,
          title: 'Attendance needs review',
          absentCount: 2,
        },
      ],
    });
  if (path === '/api/education/students')
    return core({
      items: [
        {
          id: educationStudentId,
          personId: educationStudentPersonId,
          name: 'Alexandra Style',
          createdAt: now,
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  if (path === '/api/education/groups')
    return core({
      items: [educationGroup, { id: uuid(58), name: 'Another group', archivedAt: null }],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  if (path === `/api/education/students/${educationStudentId}`)
    return core({
      id: educationStudentId,
      personId: educationStudentPersonId,
      name: 'Style learner',
      createdAt: now,
      groups: [educationGroup],
    });
  if (path === `/api/education/students/${educationStudentId}/progress`)
    return core({
      from: url.searchParams.get('from'),
      to: url.searchParams.get('to'),
      attendance: { present: 18, absent: 2 },
      results: { mastered: 12, developing: 5, needs_support: 3 },
    });
  if (path === `/api/education/students/${educationStudentId}/attendance`)
    return core({
      items: [],
      limit: 50,
      offset: 0,
      nextOffset: null,
      from: url.searchParams.get('from'),
      to: url.searchParams.get('to'),
    });
  if (path === `/api/education/students/${educationStudentId}/results`)
    return core({ items: [], limit: 50, offset: 0, nextOffset: null });
  if (path === `/api/education/students/${educationStudentId}/curriculum-progress`)
    return core({ programs: [] });
  if (path === `${educationGroupApi}/activity-progress`) {
    const from = url.searchParams.get('from');
    const to = url.searchParams.get('to');
    const history = [
      {
        attemptId: uuid(950),
        createdAt: `${from}T10:00:00Z`,
        language: 'en',
        accuracy: 80,
        errors: 2,
        wpm: 30,
      },
      {
        attemptId: uuid(951),
        createdAt: `${to}T10:00:00Z`,
        language: 'en',
        accuracy: 95,
        errors: 1,
        wpm: 66,
      },
    ];
    return core({
      from,
      to,
      limit: 50,
      offset: Number(url.searchParams.get('offset')),
      nextOffset: null,
      items: [
        {
          studentId: educationStudentId,
          name: 'Style learner',
          typing: { attempts: 12, bestWpm: 66, averageAccuracy: 90, history },
          logic: {
            attempts: 5,
            bestScore: 4,
            history: [
              {
                attemptId: uuid(952),
                createdAt: `${to}T10:00:00Z`,
                language: 'ru',
                accuracy: 80,
                errors: 1,
                score: 4,
              },
            ],
          },
          completedAssignments: 3,
          achievements: [],
          historyLimit: 500,
          historyTruncated: false,
        },
      ],
    });
  }
  if (path === `${educationGroupApi}/activity-results`)
    return core({ items: [], limit: 50, offset: 0, nextOffset: null });
  if (path === educationGroupApi) return core(educationGroup);
  if (path === `${educationGroupApi}/students`)
    return core({ items: educationGroupRoster, limit: 50, offset: 0, nextOffset: null });
  if (path === `${educationGroupApi}/teachers`) return core(educationGroupTeachers);
  if (path === `${educationGroupApi}/programs`) return core({ items: [] });
  if (path === `${educationGroupApi}/progress`) return core({ programs: [] });
  if (path === `${educationGroupApi}/links`)
    return core({ items: [], limit: 50, offset: 0, nextOffset: null });
  if (path === `${educationGroupApi}/attendance`)
    return core({
      items: [
        {
          lesson: { ...educationLesson, status: 'completed' },
          people: educationGroupRoster.map((person) => ({ ...person, status: 'present' })),
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  if (path === `${educationGroupApi}/journal`)
    return core({
      items: [
        {
          ...educationLesson,
          status: 'completed',
          report: null,
          results: educationGroupRoster.map((person) => ({
            studentId: person.id,
            name: person.name,
            status: 'mastered',
            attendance: 'present',
            comment: 'Worked through a long example independently.',
          })),
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  if (path === '/api/education/programs')
    return core({
      items: educationCatalogAvailable ? [educationFixture.programSummary] : [],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  if (path === '/api/activity/items')
    return core({ items: [activity], offset: 0, limit: 25, nextOffset: null });
  if (
    path === `/api/activity/attempts/${attemptId}` ||
    path === `/api/activity/attempts/${practiceAttemptId}`
  ) {
    const practice = path.endsWith(practiceAttemptId);
    const attempt = {
      id: practice ? practiceAttemptId : attemptId,
      activityId: uuid(942),
      versionId: uuid(943),
      assignmentId: null,
      participantPersonId: personId,
      revision: 2,
      seed: 1,
      pluginCode: 'platform-typing',
      activityTitle: 'Typing Arena',
      config: { language: 'en', submode: 'time' },
      exercise: {
        promptText: 'hello world',
        submode: 'time',
        language: 'en',
        timeLimitSeconds: 15,
      },
      telemetry: {},
      expiresAt: null,
      reviewNotes: null,
    };
    if (practice)
      return core({
        ...attempt,
        state: 'IN_PROGRESS',
        answers: { typedText: 'h' },
        evaluation: null,
        rawScore: null,
        maxScore: null,
        percentage: null,
        passed: null,
        startedAt: now,
        submittedAt: null,
        evaluatedAt: null,
      });
    return core({
      ...attempt,
      state: 'EVALUATED',
      answers: { typedText: 'hello world' },
      evaluation: {
        rawScore: 55,
        maxScore: 55,
        percentage: 100,
        passed: true,
        telemetryVerified: false,
        metrics: {
          wpm: 55,
          rawWpm: 58,
          cpm: 275,
          accuracy: 100,
          consistency: 94,
          errorCount: 1,
          elapsedSeconds: 15,
          incentiveCurrency: 5,
          wpmSamples: [
            { second: 1, wpm: 50, rawWpm: 52, errors: 0 },
            { second: 5, wpm: 55, rawWpm: 58, errors: 1 },
            { second: 10, wpm: 53, rawWpm: 60, errors: 0 },
          ],
        },
      },
      rawScore: 55,
      maxScore: 55,
      percentage: 100,
      passed: true,
      startedAt: null,
      submittedAt: now,
      evaluatedAt: now,
    });
  }
  if (
    path === '/api/activity/analytics' &&
    url.searchParams.get('pluginCode') === 'platform-typing'
  )
    return core({
      summary: {
        totalAttempts: 42,
        completedAttempts: 42,
        passedAttempts: 40,
        averagePercentage: '96.5',
        bestPercentage: '100',
        typingResultCount: 42,
        typingBestWpm: 93,
        typingBestAccuracy: 100,
        typingAverageWpm: 40,
        typingBestConsistency: 94,
        currencyBalance: 25,
      },
      recentAttempts: [
        {
          id: attemptId,
          state: 'EVALUATED',
          completedAt: now,
          currencyTotal: 25,
          metrics: {
            wpm: 55,
            accuracy: 100,
            cpm: 275,
            language: 'en',
            mode: 'numbers',
            submode: 'time',
            elapsedSeconds: 15,
            incentiveCurrency: 5,
          },
        },
        {
          id: uuid(944),
          state: 'EVALUATED',
          completedAt: '2026-11-03T00:00:00Z',
          currencyTotal: 20,
          metrics: {
            wpm: 40,
            accuracy: 95,
            cpm: 200,
            language: 'en',
            mode: 'sentences',
            submode: 'time',
            elapsedSeconds: 15,
            incentiveCurrency: 2,
          },
        },
      ],
    });
  if (path === '/api/activity/analytics')
    return core({
      summary: {
        totalAttempts: 2,
        completedAttempts: 1,
        passedAttempts: 1,
        averagePercentage: '72.25',
        bestPercentage: '72.25',
      },
      recentAttempts: [],
    });
  if (path === '/api/notifications') return core({ items: [], unreadCount: 0, total: 0 });
  if (path === '/api/notifications/summary') return core({ unreadCount: 0 });
  if (path === '/api/notifications/preferences') return core({ items: [] });
  if (path === '/api/notifications/delivery-settings')
    return core({
      quietStart: null,
      quietEnd: null,
      timezone: 'UTC',
      displayToasts: true,
      vibrate: false,
    });
  if (path === '/api/control/me/workspace-login' && cabinetAuthenticated)
    return send({ status: 'issued' });
  if (path === '/api/auth/login' || (path === '/api/auth/workspace-login' && cabinetAuthenticated))
    return core({
      status: 'authenticated',
      accessToken: 'fixture',
      refreshToken: 'fixture',
      sessionId: 'fixture',
      accessExpiresAt: expiry,
      sessionExpiresAt: expiry,
    });
  if (path === '/api/control/auth/browser/logout') {
    cabinetAuthenticated = false;
    return route.fulfill({ status: 204 });
  }
  if (path === '/api/auth/logout' || path === '/api/control/auth/logout')
    return route.fulfill({ status: 204 });
  if (path === '/api/auth/me')
    return core({
      account: {
        id: uuid(6),
        personId,
        ...(cabinetAuthenticated ? { platformUserId: uuid(7) } : {}),
      },
      roles: ['core.superadmin'],
      permissions: ['notifications.use'],
      sessionId: 'fixture',
      locale: 'en',
      timezone: 'UTC',
    });
  if (path === '/api/auth/me/profile')
    return core({
      person: {
        id: personId,
        givenName: 'Style',
        familyName: 'Fixture',
        middleName: null,
        displayName: null,
        birthDate: null,
        jobTitle: null,
      },
      avatarBase64: null,
    });
  if (
    path === '/api/auth/providers' ||
    path === '/api/auth/me/passkeys' ||
    path === '/api/auth/me/identities'
  )
    return core({ items: [] });
  if (path === '/api/auth/me/settings')
    return core({
      schema_version: 2,
      settings: {
        interface: { animations: true, transparency: true },
        notifications: { browser: true, sound: true, email: false },
        privacy: { show_online_status: false },
      },
    });
  if (path === '/api/auth/me/consents') return core({ definitions: [], consents: [] });
  if (path === '/api/auth/me/security-confirmation')
    return core({
      passwordRequired: false,
      confirmedUntil: new Date(Date.now() + 600_000).toISOString(),
    });
  if (path === '/api/auth/mfa')
    return core({ totpEnabled: false, verifiedAt: null, recoveryCodesRemaining: 0 });
  if (path === '/api/auth/sessions') return core([]);
  if (path === '/api/auth/me/privacy/representations') return core([]);
  if (path === '/api/auth/me/privacy/requests') return core([requestRow]);
  if (
    path === `/api/auth/me/privacy/requests/${requestRow.id}` ||
    path === `/api/core/privacy/requests/${requestRow.id}`
  )
    return core(requestRow);
  if (path === '/api/core/privacy/requests/options') return core({ purposeCodes: [] });
  if (path.endsWith('/blocks')) return core([]);
  if (path === '/api/core/privacy/requests')
    return core({ items: [requestRow], pagination: { total: 1, limit: 25, offset: 0 } });
  if (path === '/api/media' || path === `/api/media/${uuid(201)}/reprocess`) {
    const retry = path.endsWith('/reprocess');
    if (retry) {
      assert.equal(req.method(), 'POST');
      assert.equal(req.headers()['x-platform-organization'], organizationId);
      processingRetries += 1;
    }
    const assets = [1, 2, 3, 4].map((n) => ({
      id: uuid(200 + n),
      kind: 'image',
      originalName: 'mountains-on-a-clear-day-landscape-3840x2160-' + n + '.png',
      originalMime: 'image/png',
      verifiedMime: 'image/png',
      sizeBytes: 20480 * n,
      status: 'READY',
      metadata: {},
      createdAt: now,
      updatedAt: now,
      mediaState: n !== 1 ? 'READY' : processingRetries ? 'PENDING' : 'FAILED',
      thumbnailUrl: '/fixture/drive-thumbnail.png',
    }));
    if (retry) return core(assets[0]);
    if (url.searchParams.get('direction') === 'desc') assets.reverse();
    return core({
      items: assets,
      fileCount: assets.length,
      total: assets.length,
      totalBytes: 204800,
      folders: [],
      limit: 25,
      offset: 0,
    });
  }
  if (path === '/api/core/modules') return core([module]);
  if (path === '/api/core/modules/education') return core(module);
  if (path === '/api/core/settings/system') return core([setting]);
  if (path === '/api/core/feature-flags') return core(featureFlagsFixture(req));
  if (path === '/api/core/diagnostics/disk') {
    assert.equal(await route.request().headerValue('authorization'), 'Bearer fixture');
    return core({ freeBytes: 6442450944, totalBytes: 10737418240 });
  }
  if (path === '/api/public/config') return core({ settings: {} });
  if (path.startsWith('/api/core/'))
    return core({ items: [], pagination: { total: 0, limit: 25, offset: 0 } });
  if (path === '/api/control/auth/browser/login') {
    cabinetAuthenticated = !mfa;
    return send(mfa ? { status: 'mfa_required', expires_in: 300 } : { status: 'authenticated' });
  }
  if (path === '/api/control/me' && !cabinetAuthenticated)
    return send({ error: { code: 'authentication_required', message: 'Not signed in' } }, 401);
  if (path === '/api/control/me')
    return send({
      id: uuid(7),
      email: 'style@example.test',
      status: 'active',
      email_verified_at: now,
      last_login_at: now,
      created_at: now,
      updated_at: now,
    });
  if (path === `/api/control/me/payments/${uuid(710)}/return` && cabinetAuthenticated)
    return send({ payment_id: uuid(710), account_id: account.id, status: 'pending' });
  if (path === '/api/control/accounts')
    return send({ items: [account], total: 1, limit: 20, offset: 0 });
  if (path === `/api/control/accounts/${account.id}`)
    return send(
      url.searchParams.get('include') === 'manage_account'
        ? { ...account, permissions: { ...account.permissions, manage_account: true } }
        : account,
    );
  if (path === `/api/control/accounts/${account.id}/audit-events`)
    return send({
      items: [
        {
          id: uuid(711),
          occurred_at: now,
          actor_type: 'system',
          actor_id: null,
          action: 'account.created',
          resource_type: 'account',
          resource_id: account.id,
          correlation_id: null,
          outcome: 'success',
          metadata: {},
        },
      ],
      next_cursor: null,
    });
  if (path === `/api/control/accounts/${account.id}/entitlements`)
    return send({ commercial_account_id: account.id, subscription: null, features: {} });
  if (
    [
      `/api/control/accounts/${account.id}/usage`,
      `/api/control/accounts/${account.id}/analytics`,
    ].includes(path)
  ) {
    const usage = {
      commercial_account_id: account.id,
      subscription: null,
      period: null,
      counters: {
        seats: { mode: 'gauge', used: 2, limit: 4, remaining: 2, exhausted: false },
        storage_mb: { mode: 'gauge', used: 750, limit: 1000, remaining: 250, exhausted: false },
        requests: { mode: 'counter', used: 12, limit: 10, remaining: 0, exhausted: true },
        disabled_feature: { mode: 'counter', used: 0, limit: 0, remaining: 0, exhausted: true },
      },
    };
    if (path.endsWith('/usage')) return send(usage);
    const days = Number(url.searchParams.get('days'));
    assert.ok([7, 30, 90].includes(days));
    assert.equal(url.searchParams.get('currency_breakdown'), '1');
    const by_day = Array.from({ length: days }, (_, index) => ({
      date: new Date(Date.parse(now) - (days - index - 1) * 86400000).toISOString().slice(0, 10),
      count: index % 17,
    }));
    const events = by_day.reduce((sum, day) => sum + day.count, 0);
    return send({
      account_id: account.id,
      days,
      generated_at: now,
      members: { total: 12345, by_role: { owner: 1, member: 12344 }, pending_invitations: 2 },
      billing: {
        subscription_status: null,
        billing_status: null,
        current_period_start: null,
        current_period_end: null,
        currency: null,
        mrr_minor: 0,
        paid_minor: 0,
        payments_count: 7,
        outstanding_minor: 0,
        invoices_count: 3,
        by_currency: [
          { currency: 'RUB', mrr_minor: 12345678, paid_minor: 345678901, outstanding_minor: 75000 },
          { currency: 'USD', mrr_minor: 19900, paid_minor: 22001, outstanding_minor: 0 },
          { currency: 'EUR', mrr_minor: 0, paid_minor: 0, outstanding_minor: 4222 },
        ],
      },
      audit: {
        events,
        by_day,
        by_outcome: { success: events - 2, failure: 1, denied: 1 },
        by_action: [
          { action: 'account.membership.updated', count: events - 1 },
          { action: 'fixture.long_action_code.for_wrapping', count: 1 },
        ],
      },
      usage,
    });
  }
  if (path === `/api/control/accounts/${account.id}/billing-state`)
    return send({
      commercial_account_id: account.id,
      billing_profile: null,
      payment_providers: [],
      subscription_id: null,
      pending_invoice_id: null,
      pending_payment_id: null,
      latest_invoice_id: null,
      latest_payment_id: null,
      plan_change_id: null,
      history: { items: [], total: 0, limit: 25, offset: 0 },
    });
  if (path === '/api/control/catalog/plans')
    return send({
      plans: [
        {
          id: uuid(21),
          code: 'start',
          version: 1,
          name: 'Старт',
          prices: [{ id: uuid(22), currency: 'RUB', amount_minor: 99000, billing_period: 'month' }],
          features: {
            seats: 3,
            analytics: false,
            sso: false,
            support: 'email',
            audit_retention_days: 30,
          },
        },
        {
          id: uuid(23),
          code: 'business',
          version: 1,
          name: 'Бизнес',
          prices: [
            { id: uuid(24), currency: 'RUB', amount_minor: 299000, billing_period: 'month' },
          ],
          features: {
            seats: 25,
            analytics: true,
            sso: true,
            support: 'priority',
            audit_retention_days: 180,
          },
        },
        {
          id: uuid(25),
          code: 'enterprise',
          version: 1,
          name: 'Корпоративный',
          prices: [
            { id: uuid(26), currency: 'RUB', amount_minor: 999000, billing_period: 'month' },
          ],
          features: {
            seats: 100,
            analytics: true,
            sso: true,
            support: 'dedicated',
            audit_retention_days: 365,
          },
        },
      ],
    });
  if (
    path.endsWith('/memberships') ||
    path.endsWith('/invitations') ||
    path.endsWith('/sessions') ||
    path.endsWith('/payment-methods')
  )
    return send({ items: [], total: 0, limit: 25, offset: 0 });
  return route.fulfill({
    status: 404,
    json: { error: { code: 'resource_not_found', message: 'Synthetic unavailable state' } },
  });
});

async function waitForContentLayout() {
  // Media queries move controls between the toolbar and the header. The resize
  // observer then schedules table layout for the following animation frame.
  await page.evaluate(async () => {
    await document.fonts.ready;
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  });
}

async function inspect(label) {
  await waitForContentLayout();
  const result = await page.evaluate(() => {
    const probe = document.createElement('span');
    probe.style.cssText = 'position:fixed;visibility:hidden;pointer-events:none';
    document.body.append(probe);
    const root = getComputedStyle(document.documentElement);
    const types = Array.from(root)
      .filter((name) => /^--type-.+-size$/.test(name))
      .map((name) => {
        const prefix = name.slice(0, -5);
        probe.style.fontSize = `var(${name})`;
        probe.style.lineHeight = `var(${prefix}-line)`;
        probe.style.fontWeight = `var(${prefix}-weight)`;
        const c = getComputedStyle(probe);
        return {
          name: prefix,
          size: parseFloat(c.fontSize),
          line: parseFloat(c.lineHeight),
          weight: c.fontWeight,
        };
      });
    probe.remove();
    const selected = new Set(
      document.querySelectorAll('input:not([type=checkbox]):not([type=range]),textarea,select'),
    );
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      const node = walker.currentNode;
      if (
        node.textContent.trim() &&
        node.parentElement &&
        !node.parentElement.closest('script,style,svg,.visually-hidden')
      )
        selected.add(node.parentElement);
    }
    const invalid = [];

    if (document.body.innerText.includes('[object Object]'))
      invalid.push({ role: 'unformatted-object' });
    const textRange = document.createRange();
    const measure = document.createElement('canvas').getContext('2d');
    for (const el of selected) {
      if (
        !el.getClientRects().length ||
        !el.checkVisibility({ checkVisibilityCSS: true, checkOpacity: true }) ||
        el.closest('[inert],.visually-hidden')
      )
        continue;
      const style = getComputedStyle(el);
      if (
        el instanceof HTMLInputElement &&
        !el.value &&
        el.placeholder &&
        ['search', 'text'].includes(el.type)
      ) {
        measure.font = style.font || [style.fontWeight, style.fontSize, style.fontFamily].join(' ');
        const available =
          el.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        const required = measure.measureText(el.placeholder).width;
        if (required > available + 2)
          invalid.push({ role: 'placeholder', id: el.id, required, available });
      }
      if (
        !el.closest(
          '.app-button, .app-badge, .app-radio__label, .app-layout__section-title, th[scope=col], .app-dropdown__value, .app-file-identity',
        )
      )
        continue;
      for (const node of el.childNodes) {
        if (node.nodeType !== Node.TEXT_NODE || !node.data.trim()) continue;
        textRange.selectNodeContents(node);
        if (textRange.getClientRects().length <= 1) continue;
        for (const match of node.data.matchAll(/[\p{L}\p{N}]{2,}/gu)) {
          textRange.setStart(node, match.index);
          textRange.setEnd(node, match.index + match[0].length);
          const rects = Array.from(textRange.getClientRects()).filter((r) => r.width > 0);
          if (rects.some((r) => Math.abs(r.top - rects[0].top) > 4)) {
            invalid.push({ role: 'broken-word', word: match[0], class: el.className });
          }
        }
      }
    }
    const landmarks = document.querySelectorAll('main');
    const headings = [...document.querySelectorAll('main h1')];
    if (landmarks.length !== 1 || headings.length !== 1 || !headings[0]?.textContent?.trim()) {
      invalid.push({
        role: 'page-structure',
        mainLandmarks: landmarks.length,
        pageHeadings: headings.map((heading) => heading.textContent?.trim()),
      });
    }
    const shellHeaders = document.querySelectorAll('.app-layout .app-header');
    const sidebars = document.querySelectorAll('.app-layout .app-workspace-sidebar');
    if (shellHeaders.length > 1 || sidebars.length > 1) {
      invalid.push({
        role: 'workspace-shell',
        headers: shellHeaders.length,
        sidebars: sidebars.length,
      });
    }
    const roleChecks = [
      ['body', '--type-body-medium'],
      ['.app-page-header--hero h1', '--type-hero'],
      ['.admin-dashboard__title', '--type-h1'],
      ['.config-head h2,.core-preferences h2', '--type-h2'],
      ['.config-card h3', '--type-h3'],
      [
        '.config-note,.app-structured-data__text,.app-input__control--m .app-input__native',
        '--type-body-medium',
      ],
      ['.app-input__control--l .app-input__native', '--type-body-large'],
      [
        '.app-input__label,.app-checkbox__label,.app-switch__label,.core-preferences__fields label',
        '--type-body-medium-emphasis',
      ],
      ['.edu-page-title h1,.edu-greeting h1', '--type-h1'],
      ['.app-section-heading h2', '--type-h2'],
      ['.edu-next__body h2', '--type-h3'],
      ['.edu-date,.app-caption,.app-badge--s', '--type-body-caption'],
      ['.app-secondary-text', '--type-body-small'],
      ['#education-main .app-button--s', '--type-button-s'],
      ['.edu-journal-matrix thead th,.edu-attendance-matrix thead th', '--type-table-header'],
      ['.uchat__msg-sender', '--type-body-small-emphasis'],
      ['.app-bottom-nav__badge', '--type-overline-label'],
    ];
    for (const [selector, prefix] of roleChecks) {
      const expected = types.find((type) => type.name === prefix);
      for (const el of document.querySelectorAll(selector)) {
        if (!el.getClientRects().length) continue;
        const c = getComputedStyle(el);
        if (
          !expected ||
          Math.abs(expected.size - parseFloat(c.fontSize)) >= 0.03 ||
          Math.abs(expected.line - parseFloat(c.lineHeight)) >= 0.03 ||
          expected.weight !== c.fontWeight
        ) {
          invalid.push({
            role: prefix,
            selector,
            size: c.fontSize,
            line: c.lineHeight,
            weight: c.fontWeight,
          });
        }
      }
    }
    const luminance = (value) => {
      const channels =
        value
          .match(/[\d.]+/g)
          ?.slice(0, 3)
          .map(Number) ?? [];
      if (channels.length !== 3) return null;
      const linear = channels.map((channel) => {
        const v = channel / 255;
        return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
      });
      return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
    };
    for (const selector of ['.app-bottom-nav__badge', '.edu-dot']) {
      for (const el of document.querySelectorAll(selector)) {
        if (!el.getClientRects().length) continue;
        const c = getComputedStyle(el);
        const foreground = luminance(c.color);
        const background = luminance(c.backgroundColor);
        if (foreground === null || background === null) continue;
        const ratio =
          (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05);
        if (ratio < 4.5) invalid.push({ role: 'contrast', selector, ratio });
      }
    }
    let checked = 0;
    for (const el of selected) {
      const c = getComputedStyle(el);
      if (!el.getClientRects().length || c.visibility !== 'visible' || c.display === 'none')
        continue;
      const size = parseFloat(c.fontSize);
      const line = parseFloat(c.lineHeight);
      // Chromium exposes the platform line height of native selects as "normal".
      const nativeSelectLine =
        el instanceof HTMLSelectElement && c.appearance === 'auto' && c.lineHeight === 'normal';
      checked++;
      const match = types.some(
        (type) =>
          Math.abs(type.size - size) < 0.03 &&
          (nativeSelectLine || Math.abs(type.line - line) < 0.03) &&
          type.weight === c.fontWeight,
      );
      if (!match || !/Inter|Space Mono/.test(c.fontFamily))
        invalid.push({
          tag: el.tagName,
          class: el.className,
          size,
          line,
          weight: c.fontWeight,
          family: c.fontFamily,
        });
    }
    const overflow =
      document.documentElement.scrollWidth > document.documentElement.clientWidth + 1;
    const offenders = [];
    if (overflow) {
      for (const element of document.querySelectorAll('body *')) {
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        if (
          style.position === 'fixed' ||
          style.visibility === 'hidden' ||
          style.display === 'none' ||
          rect.width < 2
        )
          continue;
        if (rect.right > document.documentElement.clientWidth + 1 || rect.left < -1) {
          offenders.push({
            tag: element.tagName.toLowerCase(),
            class: String(element.className).slice(0, 120),
            left: Math.round(rect.left),
            right: Math.round(rect.right),
          });
          if (offenders.length >= 8) break;
        }
      }
    }
    return {
      invalid,
      checked,
      overflow,
      offenders,
      fontLoaded: document.fonts.check('14px Inter'),
    };
  });
  if (result.invalid.length || result.overflow || !result.fontLoaded)
    problems.push({ label, ...result });
  states.push({ label, checked: result.checked });
}

async function verifyDriveNavigation() {
  const sidebar = page.locator('.app-workspace-sidebar');
  const header = page.locator('.app-header');
  const originalSidebar = await sidebar.elementHandle();
  const originalHeader = await header.elementHandle();
  await sidebar.locator('a[href="/drive"]').click();
  await page.locator('.cloud-drive').waitFor();
  await page.waitForFunction(() => !document.querySelector('.app-layout__page--transitioning'));
  assert.equal(
    await originalSidebar.evaluate((node) => node.isConnected),
    true,
    'Drive replaced the sidebar',
  );
  assert.equal(
    await originalHeader.evaluate((node) => node.isConnected),
    true,
    'Drive replaced the header',
  );
  assert.equal(await sidebar.locator('a[aria-current="page"]').getAttribute('href'), '/drive');
  assert.equal(await page.locator('main h1').count(), 1);
  assert.equal(
    await header.locator('.app-layout__section-title').innerText(),
    await page.locator('main h1').textContent(),
  );
  const viewport = page.viewportSize();
  const { theme, language, scale } = await page.evaluate(() => ({
    theme: document.documentElement.dataset.theme,
    language: document.documentElement.lang,
    scale: document.documentElement.style.getPropertyValue('--ui-font-scale'),
  }));
  await setAppearance(theme, 'ru');
  await page.setViewportSize({ width: 768, height: 900 });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  const toolbar = page.locator('.cloud-drive .app-toolbar');
  await toolbar.getByRole('button', { name: /^Тип(?:[\s,:]|$)/ }).click();
  await page.locator('[data-menu-id="image"]').click();
  await toolbar.getByRole('button', { name: /Сортировка/ }).click();
  const size = page.locator('[data-menu-id="size:asc"]');
  await size.click();
  await size.waitFor({ state: 'hidden' });
  await toolbar.getByRole('button', { name: /Размер · По возрастанию/ }).waitFor();
  await verifyDriveControls(768);
  await page.setViewportSize(viewport);
  await page.evaluate(
    (value) => document.documentElement.style.setProperty('--ui-font-scale', value),
    scale,
  );
  await setAppearance(theme, language);
  const trigger = page
    .getByTestId('drive-file-row')
    .filter({ hasText: '2160-1.png' })
    .locator('[data-context-trigger]');
  await trigger.click();
  const retry = page.locator('[data-menu-id="reprocess"]');
  const refreshed = page.waitForResponse(
    (response) => processingRetries > 0 && new URL(response.url()).pathname === '/api/media',
  );
  await retry.click();
  await refreshed;
  await trigger.click();
  await page.locator('[data-menu-id="info"]').waitFor();
  assert.equal(await retry.count(), 0, 'Pending jobs must not offer another retry');
  assert.equal(processingRetries, 1);
  await page.keyboard.press('Escape');
  await page.locator('.cloud-drive a[href="/trash"]').click();
  await page.locator('.ws-trash').waitFor();
  assert.equal(
    await originalSidebar.evaluate((node) => node.isConnected),
    true,
    'Trash replaced the sidebar',
  );
  assert.equal(await sidebar.locator('a[aria-current="page"]').getAttribute('href'), '/trash');
  const avatar = header.locator('[data-shell-profile]');
  await avatar.press('Enter');
  await page.locator('[data-menu-id="interface"]').click();
  await page.locator('.settings-layout .appearance-view').waitFor();
  assert.equal(new URL(page.url()).pathname, '/settings/appearance');
  assert.equal(
    await originalSidebar.evaluate((node) => node.isConnected),
    true,
    'Interface settings replaced the sidebar',
  );
  assert.equal(
    await originalHeader.evaluate((node) => node.isConnected),
    true,
    'Interface settings replaced the header',
  );
  await page.locator('[data-settings-section-link="settings-shortcuts"]').click();
  await page.waitForURL((url) => url.pathname === '/settings/shortcuts');
  assert.equal(await originalSidebar.evaluate((node) => node.isConnected), true);
  await originalHeader.dispose();
  await originalSidebar.dispose();
}

async function verifyNotificationPanel() {
  const bell = page.getByTestId('shell-notifications-link');
  const panel = page.getByRole('dialog', { name: 'Notifications', exact: true });
  const mark = panel.getByTestId('notif-mark-read');
  const markAll = panel.getByTestId('notif-preview-mark-all-read');
  const history = panel.getByRole('link', { name: 'All notifications' });
  const path = new URL(page.url()).pathname;
  const sample = {
    id: uuid(71),
    category: 'general',
    kind: 'fixture',
    title: 'A notification with a long title that wraps across several lines in the preview panel',
    body: '',
    roomId: null,
    messageId: null,
    resourceType: null,
    resourceId: null,
    resourcePath: null,
    parentStudentId: null,
    priority: 'normal',
    payload: {},
    createdAt: '2026-04-01T14:00:00Z',
    readAt: null,
  };
  const listPath = /\/api\/notifications\?.*/;
  const readPath = '**/api/notifications/' + sample.id + '/read';
  const files = ['lesson-notes.png', 'Урок 2.webm', 'a'.repeat(180) + '.jpg', 'report.pdf'];
  const recent = [
    sample,
    ...files.map((fileName, index) => ({
      ...sample,
      id: uuid(72 + index),
      category: 'media',
      fileName,
      resourceAvailable: true,
      resourceType: 'media.asset',
      resourceId: uuid(85 + index),
      readAt: sample.createdAt,
      kind: index === 1 ? 'media_processing_failed' : 'media_processing_completed',
    })),
  ];
  await page.route(listPath, (route) =>
    route.fulfill({
      json: {
        status: 'success',
        data: { items: recent, unreadCount: sample.readAt ? 0 : 1, offset: 0, hasMore: false },
      },
    }),
  );
  await page.route(readPath, (route) => {
    sample.readAt = '2026-04-01T14:05:00Z';
    return route.fulfill({ json: { status: 'success', data: { read: true, unreadCount: 0 } } });
  });
  const viewport = page.viewportSize();
  try {
    await bell.press('Enter');
    await mark.waitFor();
    assert.deepEqual(await panel.locator('bdi').allTextContents(), files);
    assert.equal(await mark.getAttribute('aria-label'), 'Mark read');
    assert.ok(
      await panel
        .getByTestId('notif-item')
        .filter({ hasText: sample.title })
        .evaluate((row) => {
          const title = row.querySelector('strong').getBoundingClientRect();
          const dot = row.querySelector('.unotif__unread-dot').getBoundingClientRect();
          return dot.top >= title.top && dot.bottom <= title.bottom;
        }),
      'An unread dot stays beside a multiline title',
    );
    await panel.evaluate((el) =>
      Promise.all(el.getAnimations().map((animation) => animation.finished)),
    );
    const [trigger, box] = await Promise.all([bell.boundingBox(), panel.boundingBox()]);
    assert.ok(Math.abs(box.x + box.width - trigger.x - trigger.width) < 1);
    assert.ok(box.y >= trigger.y + trigger.height && box.y < trigger.y + trigger.height + 16);
    assert.equal(await bell.getAttribute('aria-expanded'), 'true');
    assert.ok(
      await panel.evaluate((el) => el === document.activeElement),
      'Opening the preview must not trigger a Close tooltip over the first alert',
    );
    await stableScreenshot(page, `${artifacts}/notifications-anchored.png`);
    await page.keyboard.press('Shift+Tab');
    assert.ok(await markAll.evaluate((el) => el === document.activeElement));
    await page.keyboard.press('Shift+Tab');
    assert.ok(await history.evaluate((el) => el === document.activeElement));
    await page.keyboard.press('Tab');
    assert.ok(await markAll.evaluate((el) => el === document.activeElement));
    await page.keyboard.press('Tab');
    assert.ok(
      await panel
        .getByRole('button', { name: 'Close' })
        .evaluate((el) => el === document.activeElement),
    );
    await page.keyboard.press('Tab');
    assert.ok(await mark.evaluate((el) => el === document.activeElement));
    await mark.click();
    await mark.waitFor({ state: 'detached' });
    assert.ok(sample.readAt && (await history.isVisible()));
    assert.equal(await history.getAttribute('href'), '/notifications-center');
    const underlying = await page
      .locator('.app-workspace-sidebar a[href="/admin/organizations"]')
      .boundingBox();
    await page.mouse.click(
      underlying.x + underlying.width / 2,
      underlying.y + underlying.height / 2,
    );
    await panel.waitFor({ state: 'hidden' });
    assert.equal(
      new URL(page.url()).pathname,
      path,
      'An outside click must not follow the underlying link',
    );
    assert.ok(await bell.evaluate((el) => document.activeElement === el));
    await bell.click();
    await panel.getByText(sample.title).waitFor();
    await page.setViewportSize({ width: 320, height: 680 });
    await page.locator('.app-dialog:not(.app-dialog--anchored) .app-dialog__grip').waitFor();
    assert.deepEqual(await panel.locator('bdi').allTextContents(), files);
    assert.ok(await panel.evaluate((el) => el.getBoundingClientRect().right <= innerWidth));
    await page.keyboard.press('Escape');
    await panel.waitFor({ state: 'hidden' });
    assert.equal(await bell.getAttribute('aria-expanded'), 'false');
  } finally {
    await page.setViewportSize(viewport);
    await page.unroute(listPath);
    await page.unroute(readPath);
  }
}

async function verifyNotificationHistoryTable() {
  const viewport = page.viewportSize();
  const listPath = /\/api\/notifications\?.*/;
  const notices = Array.from({ length: 54 }, (_, index) => ({
    id: uuid(400 + index),
    category: index % 2 ? 'media' : 'general',
    kind: 'fixture',
    title: `History notification ${index + 1}`,
    body: '',
    roomId: null,
    messageId: null,
    resourceType: null,
    resourceId: null,
    resourcePath: '/drive',
    resourceAvailable: false,
    parentStudentId: null,
    priority: 'normal',
    payload: {},
    createdAt: now,
    readAt: now,
  }));
  await page.route(listPath, (route) => {
    const query = new URL(route.request().url()).searchParams;
    const offset = Number(query.get('offset') ?? 0);
    const limit = Number(query.get('limit') ?? 25);
    const search = query.get('q')?.toLowerCase();
    const filtered = notices.filter((item) => !search || item.title.toLowerCase().includes(search));
    return route.fulfill({
      json: {
        status: 'success',
        data: {
          items: filtered.slice(offset, offset + limit),
          unreadCount: 0,
          offset,
          hasMore: offset + limit < filtered.length,
          total: filtered.length,
        },
      },
    });
  });
  try {
    await page.setViewportSize({ width: 1265, height: 720 });
    await navigateClientSide(page, '/notifications-center');
    const label = 'Notification history';
    const table = page.getByRole('table', { name: label });
    const vertical = page
      .getByRole('scrollbar', { name: label })
      .and(page.locator('[aria-orientation="vertical"]'));
    const horizontal = page
      .getByRole('scrollbar', { name: label })
      .and(page.locator('[aria-orientation="horizontal"]'));
    const panels = page.getByTestId('notifications-center');
    const rows = table.getByTestId('notif-item');
    await rows.last().waitFor();
    assert.equal(await rows.count(), 25);
    assert.equal(await table.getByRole('checkbox').count(), 0);
    await vertical.waitFor();
    const usesGutter = () =>
      vertical.evaluate((rail) => {
        const scroller = document.getElementById(rail.getAttribute('aria-controls'));
        return Boolean(
          scroller?.hasAttribute('data-app-scroll-panel') &&
          getComputedStyle(scroller).scrollbarWidth === 'none' &&
          rail.getBoundingClientRect().left >= scroller.getBoundingClientRect().right - 1,
        );
      });
    assert.ok(await usesGutter(), 'History should use the table rail beside the viewport');
    assert.equal(await horizontal.count(), 0);
    await vertical.press('End');
    assert.equal(await vertical.getAttribute('aria-valuenow'), '100');
    assert.equal(await page.locator('#admin-main').evaluate((el) => el.scrollTop), 0);
    await vertical.press('Home');
    const select = panels.getByRole('button', { name: 'Select', exact: true });
    await select.focus();
    await select.press('Enter');
    await rows.first().getByRole('checkbox').check();
    const more = panels.getByRole('button', { name: 'More table controls' });
    await more.click();
    await panels.getByRole('checkbox', { name: 'Group by category' }).check();
    assert.equal(await table.locator('th[scope="rowgroup"]').count(), 2);
    assert.ok(await rows.first().getByRole('checkbox').isChecked());
    await panels.getByRole('checkbox', { name: 'Group by category' }).uncheck();
    await more.click();
    await rows.first().getByRole('checkbox').press('Escape');
    await rows.first().getByRole('checkbox').waitFor({ state: 'hidden' });
    assert.ok(await select.evaluate((button) => button === document.activeElement));
    assert.match(await panels.locator('.app-pagination').innerText(), /1\s*\/\s*3/);
    await panels.getByRole('button', { name: 'Next', exact: true }).click();
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 26$/ })
      .waitFor();
    assert.equal(await rows.count(), 25);
    const size = panels.getByRole('button', { name: /Records per page/ });
    await size.click();
    await page.getByRole('menuitemradio', { name: '50', exact: true }).click();
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 50$/ })
      .waitFor();
    assert.equal(await rows.count(), 50);
    await panels.getByRole('button', { name: 'Next', exact: true }).click();
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 54$/ })
      .waitFor();
    assert.equal(await rows.count(), 4);
    await panels.getByRole('button', { name: 'Previous', exact: true }).click();
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 1$/ })
      .waitFor();
    const search = panels.getByRole('searchbox', { name: 'Search notifications' });
    await search.fill('History notification 54');
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 54$/ })
      .waitFor();
    assert.equal(await rows.count(), 1);
    await search.fill('No matching notification');
    await search.press('Enter');
    await panels.getByText('No records match this search.').waitFor();
    await search.fill('');
    await rows
      .getByRole('strong')
      .filter({ hasText: /^History notification 1$/ })
      .waitFor();
    await page.setViewportSize({ width: 320, height: 720 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
    for (const [theme, appearance] of [
      ['light', null],
      ['dark', null],
      ['dark', { colorMode: 'custom', accentColor: '#FACC15', backgroundColor: '#0F172A' }],
    ]) {
      await setAppearance(theme, 'en', appearance);
      await vertical.waitFor();
      assert.ok(await usesGutter());
      assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
        false,
      );
      assert.equal(await horizontal.count(), 0);
    }
    await more.click();
    await select.click();
    const mobileRows = panels.getByTestId('notif-item');
    await mobileRows.first().getByRole('checkbox').check();
    await panels.getByRole('button', { name: 'Exit selection mode' }).click();
    assert.equal(await mobileRows.first().getByRole('checkbox').count(), 0);
  } finally {
    await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
    await page.emulateMedia({ reducedMotion: null });
    await setAppearance('light', 'en', { colorMode: 'default' });
    await page.setViewportSize(viewport);
    await page.unroute(listPath);
  }
}

async function verifyDriveControls(width) {
  const drive = page.locator('.cloud-drive');
  const sizes = await drive
    .locator('.app-page-header .app-button')
    .evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().height));
  assert.equal(sizes.length, 4);
  assert.equal(new Set(sizes).size, 1, 'Drive actions must use one control size');
  const search = drive.locator('#drive-search-input');
  if (width < 768) {
    assert.equal(await search.isVisible(), false);
    assert.equal(await page.getByTestId('header-search-trigger').isVisible(), true);
    return;
  }
  await search.waitFor();
  assert.equal(
    await drive.locator('.app-toolbar .app-pagination, .app-toolbar__navigation').count(),
    0,
    'The short Drive list does not reserve a page-size control',
  );
  const fields = await drive
    .locator(
      '.app-toolbar__filters .app-input__control, .app-toolbar__filters .app-dropdown__trigger',
    )
    .evaluateAll((nodes) =>
      nodes.map((node) => {
        const { y, height } = node.getBoundingClientRect();
        return { y, height };
      }),
    );
  assert.equal(fields.length, 3);
  assert.ok(
    fields.every(
      ({ y, height }) => Math.abs(y - fields[0].y) <= 1 && Math.abs(height - fields[0].height) <= 1,
    ),
    'Drive search, file type and sort must align at the same height',
  );
}

async function matrix(label) {
  const header = page.locator('.app-header');
  for (const width of [320, 393, 768, 1440]) {
    await page.setViewportSize({ width: 1440, height: 1000 });
    const dialogOpen = (await page.getByRole('dialog').count()) > 0;
    const currentLanguage = await page.locator('html').getAttribute('lang');
    const currentTheme = await page.locator('html').getAttribute('data-theme');
    const language = dialogOpen ? currentLanguage : width === 393 ? 'ru' : 'en';
    const theme = dialogOpen ? currentTheme : width < 768 ? 'light' : 'dark';
    const search = header.getByRole('search');
    const restoreSearch =
      (currentLanguage !== language || currentTheme !== theme) && (await search.count()) === 1;
    if (restoreSearch) {
      const close = currentLanguage === 'ru' ? 'Закрыть' : 'Close';
      await search.getByRole('button', { name: close, exact: true }).click();
      await search.waitFor({ state: 'hidden' });
    }
    if (currentLanguage !== language) {
      await shellAction(page, 'locale');
      await page.waitForFunction(
        (language) => document.documentElement.lang === language,
        language,
      );
    }
    if (currentTheme !== theme) {
      // Both application shells expose the theme action by its current localized title.
      const name =
        language === 'ru'
          ? theme === 'light'
            ? 'Светлая тема'
            : 'Тёмная тема'
          : theme === 'light'
            ? 'Light theme'
            : 'Dark theme';
      await shellAction(page, 'theme', name);
      await page.waitForFunction(
        (theme) =>
          document.documentElement.dataset.theme === theme &&
          !document.documentElement.hasAttribute('data-theme-changing'),
        theme,
      );
    }
    if (restoreSearch) {
      await header.getByTestId('header-search-trigger').click();
      await search.waitFor();
    }
    await page.setViewportSize({ width, height: 1000 });
    for (const scale of [1, 1.4]) {
      await page.evaluate(
        (scale) => document.documentElement.style.setProperty('--ui-font-scale', String(scale)),
        scale,
      );
      await inspect(`${label} ${language} ${theme} ${width}px ${scale * 100}%`);
      if (label === '/drive') await verifyDriveControls(width);
      if (
        label.startsWith('/chat/') &&
        width === 393 &&
        scale === 1.4 &&
        theme === 'light' &&
        language === 'ru'
      )
        await stableScreenshot(page, `${artifacts}/typography-chat-room-mobile-ru-140.png`);
      if (
        label === '/chat' &&
        width === 393 &&
        scale === 1.4 &&
        theme === 'light' &&
        language === 'ru'
      )
        await stableScreenshot(page, `${artifacts}/typography-chat-mobile-ru-140.png`);
    }
  }
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1'));
}
async function coreLogin(target = '/admin') {
  await page.goto(base + '/admin/login?redirect=' + encodeURIComponent(target));
  await page.locator('#admin-identifier').fill('style@example.test');
  await page.locator('#admin-password').fill('Fixture-only-password');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((u) => u.pathname === target);
}
async function commercialLogin() {
  await page.goto(base + '/login');
  await page.locator('#login-email').fill('style@example.test');
  await page.locator('#login-password').fill('Fixture-only-password');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((u) => u.pathname === (mfa ? '/mfa' : '/cabinet'));
}
async function setTouchEmulation(enabled) {
  const client = await page.context().newCDPSession(page);
  await client.send('Emulation.setTouchEmulationEnabled', {
    enabled,
    maxTouchPoints: enabled ? 5 : 1,
  });
  await page.waitForFunction(
    (enabled) => matchMedia('(pointer: coarse)').matches === enabled,
    enabled,
  );
}

async function assertMessengerFillsViewport() {
  const messenger = page.locator('.uchat');
  await messenger.waitFor();
  const layout = await messenger.evaluate((chat) => {
    const main = chat.closest('main');
    const frame = main.getBoundingClientRect();
    const style = getComputedStyle(main);
    const box = chat.getBoundingClientRect();
    return {
      leftGap: box.left - frame.left - parseFloat(style.paddingLeft),
      rightGap: frame.right - box.right - parseFloat(style.paddingRight),
      bottomGap: frame.bottom - box.bottom - parseFloat(style.paddingBottom),
      outerOverflow: main.scrollHeight - main.clientHeight,
    };
  });
  assert.ok(
    Object.values(layout).every((gap) => Math.abs(gap) <= 1),
    `Messenger fills the shell with internal scrolling: ${JSON.stringify(layout)}`,
  );
}

async function dragTab(touch, start, target, verify) {
  const center = async (item) => {
    const { x, y, width, height } = await item.boundingBox();
    return { x: x + width / 2, y: y + height / 2 };
  };
  const from = await center(start);
  const to = await center(target);
  const client = touch ? await page.context().newCDPSession(page) : null;
  const move = async (point) => {
    if (client)
      await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point] });
    else await page.mouse.move(point.x, point.y, { steps: 4 });
  };
  try {
    if (client)
      await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [from] });
    else {
      await page.mouse.move(from.x, from.y);
      await page.mouse.down();
    }
    await move(to);
    await verify(
      () => move(from),
      () => move(to),
    );
  } finally {
    if (client) {
      await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
      await client.detach();
    } else await page.mouse.up();
  }
}

async function assertMessengerFolderDrag(touch) {
  const tabs = page.locator('.uchat__room-tabs');
  const unread = tabs.locator('[data-tab-value="unread"]');
  const current = tabs.getByRole('tab', { selected: true });
  const activePanel = page.locator('.uchat__room-panel:not([hidden])');
  await activePanel.locator('.uchat__room-btn').waitFor();
  const originalPanel = await activePanel.getAttribute('id');
  await dragTab(touch, current, unread, async () => {
    await unread.and(current).waitFor();
    assert.ok((await tabs.getAttribute('class')).includes('app-tabs--dragging'));
    await activePanel.getByText(/Чатов пока нет|No conversations yet/).waitFor();
    assert.notEqual(await activePanel.getAttribute('id'), originalPanel);
    assert.equal(await activePanel.getAttribute('id'), await unread.getAttribute('aria-controls'));
    assert.equal(await activePanel.locator('.uchat__room-btn').count(), 0);
  });
  await unread.and(current).waitFor();
  await tabs.locator('[data-tab-value="all"]').click();
  await activePanel.locator('.uchat__room-btn').waitFor();
  assert.equal(await activePanel.getAttribute('id'), originalPanel);
}

async function assertFlatTabs(tabs) {
  const decorations = await tabs.evaluate((node) => {
    const track = node.querySelector('.app-tabs__scroll');
    return [
      node,
      track,
      node.querySelector('.app-tabs__track'),
      node.querySelector('.app-tabs__indicator'),
    ].flatMap((part) =>
      [null, '::before', '::after'].flatMap((pseudo) => {
        const style = getComputedStyle(part, pseudo);
        return [
          style.boxShadow,
          style.textShadow,
          style.backgroundImage,
          style.maskImage,
          style.filter,
        ].filter((value) => value !== 'none');
      }),
    );
  });
  assert.deepEqual(decorations, [], 'No edge shadows or fades over tab text');
}

async function assertJournalDrag(touch) {
  const tabs = page.locator('main .app-tabs:has([data-tab-value="journal"])');
  const journal = tabs.locator('[data-tab-value="journal"]');
  const next = tabs.locator('[data-tab-value="attendance"]');
  const week = page.locator('#attendance-week');
  const picker = page.locator('#education-journal-student');
  const initialUrl = page.url();
  const initialPosition = await page.evaluate(() => history.state.position);
  const attendanceVisible = async () => {
    await week.waitFor();
    assert.equal(await picker.count(), 0);
    assert.equal(await next.getAttribute('aria-current'), 'page');
    assert.equal(new URL(page.url()).pathname, educationGroupPath + '/attendance');
  };
  await tabs.locator('[aria-current="page"][data-tab-value="journal"]').waitFor();
  await tabs.scrollIntoViewIfNeeded();
  const metrics = await tabs.evaluate((node) => {
    const track = node.querySelector('.app-tabs__scroll');
    const active = node.querySelector('[aria-current="page"]').getBoundingClientRect();
    const frame = track.getBoundingClientRect();
    return {
      height: node.getBoundingClientRect().height,
      overflow: track.scrollWidth > track.clientWidth,
      visible: active.left >= frame.left - 1 && active.right <= frame.right + 1,
    };
  });
  assert.ok(metrics.height <= (touch ? 38 : 34) + 1, 'The visual strip stays compact');
  assert.ok(metrics.overflow && metrics.visible, 'The selected capsule fits a scrollable strip');
  await assertFlatTabs(tabs);
  await dragTab(touch, journal, next, async (reverse, forward) => {
    await attendanceVisible();
    assert.ok((await tabs.getAttribute('class')).includes('app-tabs--dragging'));
    await reverse();
    await picker.waitFor();
    assert.equal(await week.count(), 0);
    assert.equal(await journal.getAttribute('aria-current'), 'page');
    assert.equal(page.url(), initialUrl);
    await forward();
    await attendanceVisible();
  });
  await attendanceVisible();
  assert.ok(!(await tabs.getAttribute('class')).includes('app-tabs--dragging'));
  assert.equal(
    await page.evaluate(() => history.state.position),
    initialPosition + 1,
    'A drag with a reversal adds one history entry',
  );
  await page.goBack();
  await picker.waitFor();
  assert.equal(page.url(), initialUrl);
}

async function assertTouchTargets(selectors, label) {
  const failures = await page.evaluate((selectors) => {
    const seen = new Set();
    const failures = [];
    for (const selector of selectors) {
      for (const element of document.querySelectorAll(selector)) {
        if (seen.has(element) || !element.getClientRects().length) continue;
        seen.add(element);
        const rect = element.getBoundingClientRect();
        if (rect.width < 43.5 || rect.height < 43.5)
          failures.push({
            selector,
            width: Math.round(rect.width * 10) / 10,
            height: Math.round(rect.height * 10) / 10,
          });
      }
    }
    return failures;
  }, selectors);
  assert.deepEqual(failures, [], `${label} touch targets below 44px`);
}

async function setAppearance(theme, language, appearance = null) {
  await page.evaluate(
    ({ theme, language, appearance }) => {
      localStorage.setItem('platform.theme', theme);
      localStorage.setItem('platform.locale', language);
      if (appearance) {
        const stored = JSON.parse(localStorage.getItem('platform.appearance.v1') ?? 'null') ?? {};
        localStorage.setItem(
          'platform.appearance.v1',
          JSON.stringify({ ...stored, ...appearance }),
        );
      }
      window.dispatchEvent(
        new StorageEvent('storage', { key: 'platform.theme', storageArea: localStorage }),
      );
      window.dispatchEvent(
        new StorageEvent('storage', { key: 'platform.locale', storageArea: localStorage }),
      );
      if (appearance)
        window.dispatchEvent(
          new StorageEvent('storage', {
            key: 'platform.appearance.v1',
            storageArea: localStorage,
          }),
        );
    },
    { theme, language, appearance },
  );
  await page.waitForFunction(
    ({ theme, language, appearance }) =>
      document.documentElement.dataset.theme === theme &&
      document.documentElement.lang === language &&
      !document.documentElement.hasAttribute('data-theme-changing') &&
      (!appearance?.density || document.documentElement.dataset.density === appearance.density) &&
      (!appearance?.colorMode ||
        (document.documentElement.dataset.colorMode ?? 'default') === appearance.colorMode),
    { theme, language, appearance },
  );
}

async function verifyTypingLabels() {
  const viewport = page.viewportSize();
  try {
    await openStyleRoute(`/activities/attempts/${practiceAttemptId}`, '.uact-arena__toolbar');
    await page.setViewportSize({ width: 320, height: 900 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.mouse.move(0, 0);
    const toolbar = page.locator('.uact-arena__toolbar');
    for (const [theme, language, zen, focus] of [
      ['dark', 'en', 'Zen', 'Focus'],
      ['light', 'ru', 'Дзен', 'Фокус'],
    ]) {
      await setAppearance(theme, language, { colorMode: 'default', fontScale: 1.4 });
      assert.equal(
        await page.evaluate(() =>
          getComputedStyle(document.documentElement).getPropertyValue('--ui-font-scale').trim(),
        ),
        '1.4',
      );
      const trigger = toolbar.locator('[data-typing-selection="mode"] [data-dropdown-trigger]');
      await trigger.press('Enter');
      await page.getByRole('menu').getByText(zen, { exact: true }).waitFor();
      await page.keyboard.press('Escape');
      assert.ok(await trigger.evaluate((node) => node === document.activeElement));
      const button = toolbar.getByRole('button', { name: focus, exact: true });
      await button.press('Enter');
      await page.locator('.uact-arena__input').focus();
      await page.locator('.uact-arena--zen-focus').waitFor();
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      const report = await new AxeBuilder({ page })
        .include('.uact-arena')
        .withRules(['color-contrast', 'button-name', 'label'])
        .analyze();
      assert.deepEqual(
        report.violations.map(({ id }) => id),
        [],
        `Typing controls in ${language}`,
      );
      await button.press('Enter');
      assert.equal(await button.getAttribute('aria-pressed'), 'false');
    }
  } finally {
    await setAppearance('dark', 'en', { fontScale: 1 });
    await page.emulateMedia({ reducedMotion: null });
    await page.setViewportSize(viewport);
  }
}

async function verifyDashboardLabels() {
  const viewport = page.viewportSize();
  const dashboard = page.getByTestId('workspace-dashboard');
  try {
    await page.setViewportSize({ width: 320, height: 720 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
    for (const [theme, language, appearance] of [
      ['light', 'ru', { colorMode: 'default' }],
      ['dark', 'en', { colorMode: 'default' }],
      ['dark', 'ru', { colorMode: 'custom', accentColor: '#FACC15', backgroundColor: '#0F172A' }],
    ]) {
      await setAppearance(theme, language, appearance);
      const ru = language === 'ru';
      const heading = ru
        ? 'Домашнее задание возвращено на доработку — Geometry'
        : 'Homework returned for revision — Geometry';
      await dashboard.getByText(heading, { exact: true }).waitFor();
      const action = dashboard.getByRole('button', {
        name: ru ? 'Создать активность' : 'Create activity',
        exact: true,
      });
      await action.focus();
      await page.keyboard.press('Tab');
      await page.keyboard.press('Shift+Tab');
      assert.ok(
        await action.evaluate(
          (node) => node === document.activeElement && node.matches(':focus-visible'),
        ),
      );
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      const report = await new AxeBuilder({ page })
        .include('.ws-dashboard__grid')
        .withRules(['color-contrast', 'button-name', 'link-name'])
        .analyze();
      assert.deepEqual(
        report.violations.map(({ id }) => id),
        [],
        'Workspace dashboard labels',
      );
    }
  } finally {
    await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
    await page.emulateMedia({ reducedMotion: null });
    await setAppearance('dark', 'en', { colorMode: 'default' });
    await page.setViewportSize(viewport);
  }
}

async function verifyGlobalSearchLayout() {
  const search = page.getByTestId('global-search-page');
  const categories = search.getByTestId('search-category-tabs');
  const scope = search.getByTestId('search-scope-toggle').getByRole('tablist');
  const header = page.locator('.app-layout__header-search--global .app-layout__search-content');
  await page.getByTestId('global-search-input').waitFor();

  for (const [width, fontScale] of [
    [1440, 1],
    [320, 1.4],
  ]) {
    await page.setViewportSize({ width, height: 900 });
    await setAppearance('dark', 'en', { fontScale, animations: false });
    const [bar, tabs, scopeTabs] = await Promise.all(
      [header, categories, scope].map((locator) => locator.boundingBox()),
    );
    assert.ok(
      Math.abs(bar.x - tabs.x) < 1 && Math.abs(bar.width - tabs.width) < 1,
      'Search field group and categories share their inline edges',
    );
    assert.ok(Math.abs(scopeTabs.height - tabs.height) < 1);
    assert.ok(scopeTabs.x + scopeTabs.width <= tabs.x + tabs.width + 1);
    assert.equal(
      await search.locator('a[href="/workspace"]').count(),
      0,
      'Global navigation belongs to the shell',
    );
  }

  await search
    .locator('[data-testid="search-category-tabs"][data-overflow-right="true"]')
    .waitFor();
  const shadows = [];
  for (const strength of ['none', 'subtle', 'strong']) {
    await setAppearance('dark', 'en', { shadows: strength });
    shadows.push(
      await categories.evaluate((node) =>
        getComputedStyle(node).getPropertyValue('--ui-shadow-strength'),
      ),
    );
    await assertFlatTabs(categories);
  }
  assert.equal(new Set(shadows).size, 3, 'Shadow presets apply without painting tab edges');
  await setAppearance('dark', 'en', { fontScale: 1, animations: true, shadows: 'normal' });
  await page.setViewportSize({ width: 1440, height: 1000 });
}

async function verifyTrashConfirmationLayout() {
  const originalViewport = page.viewportSize();
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.getByTestId('trash-empty-btn').click();
  const dialog = page.getByRole('dialog');
  await dialog.waitFor();
  for (const width of [1440, 320]) {
    await page.setViewportSize({ width, height: 900 });
    const geometry = await dialog.evaluate((panel) => {
      const description = panel.querySelector('.app-dialog__description');
      const footer = panel.querySelector('.app-dialog__footer');
      const descriptionStyle = getComputedStyle(description);
      const footerStyle = getComputedStyle(footer);
      return {
        gap: parseFloat(descriptionStyle.paddingBlockEnd),
        descriptionInset: descriptionStyle.paddingInlineStart,
        footerInset: footerStyle.paddingInlineStart,
        footerTop: footerStyle.paddingBlockStart,
        footerBottom: footerStyle.paddingBlockEnd,
        fits: panel.scrollWidth <= panel.clientWidth + 1,
      };
    });
    assert.ok(geometry.gap >= 12 && geometry.fits);
    assert.equal(geometry.descriptionInset, geometry.footerInset);
    assert.equal(geometry.footerTop, geometry.footerBottom);
  }
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await page.setViewportSize(originalViewport);
}

async function educationMatrix(label) {
  const base = {
    density: 'comfortable',
    spacingScale: 1,
    radiusScale: 1,
    colorMode: 'default',
    accentColor: '#2260FF',
    backgroundColor: '#F6F8FC',
  };
  const states = [
    { theme: 'light', language: 'en', appearance: { ...base } },
    { theme: 'dark', language: 'ru', appearance: { ...base } },
    {
      theme: 'dark',
      language: 'ru',
      custom: true,
      appearance: {
        ...base,
        density: 'compact',
        spacingScale: 1.15,
        radiusScale: 0.5,
        colorMode: 'custom',
        accentColor: '#FACC15',
        backgroundColor: '#0F172A',
      },
    },
  ];
  for (const width of [320, 1440]) {
    await page.setViewportSize({ width, height: 1000 });
    if (label === `${educationGroupPath}/attendance`) {
      const matrix = page.locator('.edu-attendance-matrix');
      const picker = page.locator('#attendance-lesson');
      await (width < 768 ? picker : matrix).waitFor();
      assert.equal(await (width < 768 ? matrix : picker).count(), 0);
      assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
      const header = page.getByRole('banner');
      await header.getByTestId('header-search-trigger').click();
      const search = header.getByRole('search');
      const filter =
        width < 768
          ? search.locator('#attendance-student-search')
          : page.getByRole('main').locator('#attendance-student-search');
      await filter.waitFor();
      assert.ok(await filter.evaluate((node) => document.activeElement === node));
      await filter.fill('Константинова');
      if (width < 768) {
        const matching = page.locator(`[data-row-key="${educationGroupRoster[1].id}"]`);
        await matching.waitFor();
        assert.equal(
          await page.locator('main [data-row-key]').count(),
          1,
          'Mobile attendance searches the loaded roster',
        );
        await matching.locator('button[data-context-key]').click();
        assert.equal(
          await page
            .locator('[data-menu-id="present"][role="menuitemradio"]')
            .getAttribute('aria-checked'),
          'true',
        );
        await page.keyboard.press('Escape');
      } else {
        assert.equal(
          await matrix.locator('tbody tr').count(),
          1,
          'Desktop attendance searches the loaded roster',
        );
        assert.match(await matrix.locator('tbody tr').first().innerText(), /Константинова/);
      }
      if (width < 768) {
        await search.getByRole('button', { name: /^(Close|Закрыть)$/ }).click();
        await search.waitFor({ state: 'hidden' });
      } else {
        await filter.fill('');
        await matrix.locator('tbody tr').nth(1).waitFor();
      }
    }
    if (label === `${educationGroupPath}/journal?view=table`) {
      const matrix = page.locator('.edu-journal-matrix');
      const lessonResults = page.locator('main .app-data-table__accordion--embedded');
      await (width < 768 ? lessonResults : matrix).waitFor();
      assert.equal(await (width < 768 ? matrix : lessonResults).count(), 0);
      assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
    }
    for (const state of states) {
      await setAppearance(state.theme, state.language, state.appearance);
      for (const scale of [1, 1.4]) {
        await page.evaluate(
          (scale) => document.documentElement.style.setProperty('--ui-font-scale', String(scale)),
          scale,
        );
        await inspect(
          `${label} ${state.language} ${state.theme}${state.custom ? ' compact custom' : ''} ${width}px ${scale * 100}%`,
        );
        if (
          label === '/today' &&
          width === 320 &&
          scale === 1.4 &&
          state.theme === 'dark' &&
          state.language === 'ru' &&
          !state.custom
        ) {
          const actions = page.locator('.edu-next__actions a');
          assert.equal(await actions.count(), 3, 'Next lesson should show all three actions');
          const labels = page.locator('.edu-next__actions a, .edu-timeline__status');
          const splitWords = await labels.evaluateAll((elements) =>
            elements.flatMap((element) => {
              const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
              const broken = [];
              for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                for (const word of node.textContent.matchAll(/\S+/gu)) {
                  const range = document.createRange();
                  range.setStart(node, word.index);
                  range.setEnd(node, word.index + word[0].length);
                  if (new Set([...range.getClientRects()].map((rect) => rect.top)).size > 1)
                    broken.push(word[0]);
                }
              }
              return broken;
            }),
          );
          assert.deepEqual(
            splitWords,
            [],
            'Today actions and statuses must not break inside words',
          );
        }
      }
    }
  }
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1'));
  await setAppearance('dark', 'en', base);
}

async function verifyCompactGroup() {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await setAppearance('light', 'ru', {
    density: 'comfortable',
    fontScale: 1,
    spacingScale: 1,
    colorMode: 'default',
  });
  const roster = page.locator('[data-student-id]');
  const first = roster.first();
  const firstRow = page.locator(`[data-row-key="${educationStudentId}"]`);
  const teacherOptions = page.getByRole('group', { name: 'Преподаватели группы' });
  const rowActions = firstRow.getByRole('button').and(firstRow.locator('[aria-haspopup="dialog"]'));
  const groupAssignments = page.getByRole('button', {
    name: 'Назначения',
    exact: true,
  });
  for (const width of [393, 320]) {
    await page.setViewportSize({ width, height: 852 });
    await openStyleRoute(educationGroupPath, '[data-student-id]');
    if ((await groupAssignments.getAttribute('aria-expanded')) !== 'true')
      await groupAssignments.click();
    await teacherOptions.waitFor();
    const programPicker = page.locator('#group-program');
    await programPicker.waitFor();
    assert.equal(await roster.count(), educationGroupRoster.length);
    assert.match(await programPicker.getAttribute('aria-describedby'), /\S/);
    const actionBoxes = await rowActions.evaluateAll((buttons) =>
      buttons.map((button) => {
        const { height, y } = button.getBoundingClientRect();
        return { height, centerY: y + height / 2 };
      }),
    );
    const name = first.and(page.getByRole('link', { name: 'Ученик 2', exact: true }));
    const nameBox = await name.boundingBox();
    const lineHeight = await name.evaluate((link) => parseFloat(getComputedStyle(link).lineHeight));
    assert.ok(nameBox.height <= lineHeight + 1, `Short name does not wrap at ${width}px`);
    assert.equal(actionBoxes.length, 1, 'Secondary row actions share one compact trigger');
    for (const box of actionBoxes) {
      assert.equal(box.height, 44, `Group row menu retains its touch target at ${width}px`);
      assert.ok(
        Math.abs(box.centerY - (nameBox.y + nameBox.height / 2)) < 2,
        `Short roster row stays on one line at ${width}px`,
      );
    }
    const teacherBoxes = await teacherOptions.locator('label').evaluateAll((labels) =>
      labels.map((label) => {
        const { top, bottom, height } = label.getBoundingClientRect();
        return { top, bottom, height };
      }),
    );
    assert.equal(teacherBoxes.length, 2);
    assert.ok(
      teacherBoxes.every(({ height }) => height >= 44),
      `Teacher row touch targets at ${width}px`,
    );
    const teacherGap = teacherBoxes[1].top - teacherBoxes[0].bottom;
    assert.ok(teacherGap >= 0 && teacherGap <= 5, `Compact teacher row gap at ${width}px`);
    await inspect(`group card ru light coarse pointer ${width}px 100%`);
    await name.focus();
    await page.keyboard.press('Tab');
    assert.ok(
      await rowActions.evaluate(
        (button) =>
          button.matches(':focus-visible') && getComputedStyle(button).outlineStyle !== 'none',
      ),
    );
    await page.keyboard.press('Enter');
    const transfer = page.getByRole('menuitem', { name: 'Перевести', exact: true });
    await transfer.waitFor();
    await transfer.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Перевести ученика' });
    await dialog.waitFor();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    assert.ok(await rowActions.evaluate((button) => document.activeElement === button));
  }
  await page.setViewportSize({ width: 280, height: 852 });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  await inspect('group card ru light coarse pointer 280px 140%');
  assert.ok((await first.boundingBox()).width >= 50, 'Name has room when actions wrap');

  // The shared Education read cache survives client navigation. Start a new document for the empty catalog.
  educationCatalogAvailable = false;
  await page.setViewportSize({ width: 320, height: 852 });
  await coreLogin();
  await setAppearance('light', 'ru', { fontScale: 1 });
  await openStyleRoute(educationGroupPath, '[data-student-id]');
  if ((await groupAssignments.getAttribute('aria-expanded')) !== 'true')
    await groupAssignments.click();
  await page.getByText('Нет программ', { exact: true }).waitFor();
  assert.equal(await page.locator('#group-program').count(), 0);
  assert.equal(
    await page.locator('main a[href="/programs"]').count(),
    1,
    'An empty catalog has one clear entry point',
  );
  await stableScreenshot(page, `${artifacts}/typography-education-group-320.png`);
  educationCatalogAvailable = true;
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.setViewportSize({ width: 393, height: 900 });
}

async function verifyFloatingBottomNav(href) {
  const nav = page.locator('.app-bottom-nav');
  const active = nav.locator('a[aria-current="page"]');
  await active.and(nav.locator(`a[href="${href}"]`)).waitFor();
  assert.equal(await active.count(), 1);
  await page.waitForFunction((path) => {
    const nav = document.querySelector('.app-bottom-nav');
    const active = nav?.querySelector('a[aria-current="page"]');
    const pill = nav?.querySelector('.app-bottom-nav__pill');
    if (!nav || !active || !pill || active.getAttribute('href') !== path) return false;
    const bar = nav.getBoundingClientRect();
    const link = active.getBoundingClientRect();
    const indicator = pill.getBoundingClientRect();
    return (
      bar.left > 0 &&
      bar.right < innerWidth &&
      bar.bottom < innerHeight &&
      getComputedStyle(pill).opacity === '1' &&
      Math.abs(indicator.left - link.left) < 2 &&
      Math.abs(indicator.width - link.width) < 2
    );
  }, href);
  await assertTouchTargets(
    ['.app-bottom-nav__link'],
    `Education navigation at ${page.viewportSize().width}px`,
  );
  return { nav, active };
}

async function verifyReferenceToday() {
  await setAppearance('light', 'ru', { fontScale: 1, colorMode: 'default' });
  for (const width of [393, 320]) {
    await page.setViewportSize({ width, height: 852 });
    await openStyleRoute('/today', '.edu-next__actions a');
    const header = page.locator('.app-workspace-shell .app-header');
    await header.waitFor({ state: 'visible' });
    await header.locator('.app-layout__section-title').filter({ hasText: 'Сегодня' }).waitFor();
    assert.equal(await page.locator('#education-main h1').count(), 1);
    const { nav, active } = await verifyFloatingBottomNav('/today');
    const label = active.locator('.app-bottom-nav__label--visible');
    await label.waitFor();
    assert.equal(await nav.locator('.app-bottom-nav__label--visible').count(), 1);
    assert.equal(await active.getAttribute('aria-label'), 'Сегодня');
    assert.ok(await label.evaluate((element) => element.scrollWidth <= element.clientWidth));
    await nav.locator('.app-bottom-nav__badge').waitFor();
    const names = await new AxeBuilder({ page })
      .include('.app-bottom-nav')
      .include('.app-calendar-grid--week')
      .withRules(['label-content-name-mismatch'])
      .analyze();
    assert.deepEqual(
      names.violations.map((violation) => violation.nodes.map((node) => node.target)),
      [],
      `Visible calendar and navigation labels must match their accessible names at ${width}px`,
    );
    const layout = await page.evaluate(() => {
      const rect = (selector) => document.querySelector(selector).getBoundingClientRect();
      const heading = rect('.edu-greeting h1');
      const week = rect('.edu-week');
      const actions = [...document.querySelectorAll('.edu-next__actions a')];
      return {
        scale: getComputedStyle(document.documentElement)
          .getPropertyValue('--ui-font-scale')
          .trim(),
        headingWidth: heading.width,
        weekTop: week.top - rect('#education-main').top,
        actionRows: new Set(actions.map((action) => action.getBoundingClientRect().top)).size,
        overflow: document.documentElement.scrollWidth - innerWidth,
      };
    });
    assert.equal(layout.scale, '1', 'Reference screen is rendered at 100%');
    assert.equal(layout.overflow, 0);
    assert.ok(
      layout.headingWidth > 130 && layout.weekTop < 130,
      'The greeting and date must not be squeezed',
    );
    if (width === 393) {
      assert.equal(layout.actionRows, 1, 'The three lesson actions fit in the same row at 100%');
      await stableScreenshot(page, `${artifacts}/typography-education-reference-393-100.png`);
    }
  }
  await setAppearance('dark', 'en', { fontScale: 1, colorMode: 'default' });
  await page.setViewportSize({ width: 393, height: 900 });
}

async function verifyNarrowCalendar() {
  await page.setViewportSize({ width: 280, height: 900 });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  await openStyleRoute('/today', '.edu-week [data-day]');
  const week = page.locator('.edu-week');
  const activeDay = week.locator('[aria-selected="true"] button');
  const original = await activeDay.getAttribute('data-day');
  const dates = await week.locator('[data-day]').evaluateAll((buttons) =>
    buttons.map((button) => {
      const { top, width, height } = button.getBoundingClientRect();
      return { top, width, height };
    }),
  );
  assert.equal(dates.length, 7);
  assert.ok(
    dates.every((date) => date.top === dates[0].top && date.width >= 24 && date.height >= 44),
  );
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await activeDay.press('ArrowLeft');
  const focused = week.locator('[data-day]:focus');
  const day = await focused.getAttribute('data-day');
  assert.notEqual(original, day);
  await focused.press('Enter');
  const calendarLink = week.getByRole('link', { name: 'Calendar', exact: true });
  await week.locator(`[aria-selected="true"] button[data-day="${day}"]`).waitFor();
  assert.equal(await calendarLink.getAttribute('href'), `/calendar?date=${day}`);
  await calendarLink.click();
  await page.waitForURL(
    (url) => url.pathname === '/calendar' && url.searchParams.get('date') === day,
  );
  const { nav, active: calendarTab } = await verifyFloatingBottomNav('/calendar');
  assert.equal(await calendarTab.getAttribute('aria-label'), 'Calendar');
  await calendarTab.locator('.app-bottom-nav__icon').waitFor();
  assert.equal(await nav.locator('.app-bottom-nav__label--visible').count(), 0);
  await page.getByRole('tab', { name: 'Month', exact: true }).click();
  const month = page.locator('.app-calendar-month');
  await month.locator(`[data-day="${educationLesson.startsAt.slice(0, 10)}"]`).click();
  const agendaLesson = page.locator(`.app-calendar-agenda a[href="/lessons/${educationLessonId}"]`);
  await agendaLesson.waitFor();
  assert.equal(
    await month.count(),
    1,
    'The compact month keeps the grid and its selected-day agenda',
  );
  assert.equal(await page.locator('.app-calendar-time-grid').count(), 0);
  await page.getByRole('tab', { name: 'Week', exact: true }).click();
  await agendaLesson.waitFor();
  assert.equal(
    await page.locator('.app-calendar-time-grid').count(),
    0,
    'The compact week uses its usable agenda',
  );
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1'));
  await page.setViewportSize({ width: 393, height: 900 });
}

const settingsPaths = (base) =>
  ['', '/appearance', '/navigation', '/shortcuts', '/bottom-nav'].map(
    (path) => base + '/interface' + path,
  );
const coreRoutes = [
  ...settingsPaths('/admin').map((path) => [path, '.settings-layout']),
  ['/admin', '.admin-dashboard'],
  ['/admin/organizations', '.admin-resource'],
  ['/admin/persons', '.admin-resource'],
  ['/admin/accounts', '.admin-resource'],
  ['/admin/rbac', '.admin-tabs'],
  ['/admin/modules', '#config-module-search'],
  ['/admin/settings', '#config-setting-search'],
  ['/admin/profile', '.core-personal__form'],
  ['/admin/profile/preferences', '.core-preferences'],
  ['/admin/profile/consents', '.core-consents'],
  ['/admin/profile/privacy', '.core-privacy'],
  [`/admin/profile/privacy/${requestRow.id}`, '.core-privacy'],
  ['/admin/privacy', '.core-privacy'],
  ['/admin/privacy/registry', '.privacy-registry'],
  [`/admin/privacy/requests/${requestRow.id}`, '.core-privacy'],
  ['/admin/audit', '.admin-resource'],
  ['/admin/security', '.admin-security'],
  ['/admin/security/mfa', '.core-mfa'],
  ['/admin/security/sessions', '.app-collection-page'],
  ['/admin/security/passkeys', '.core-credentials'],
  ['/admin/security/identities', '.core-credentials'],
  ['/admin/superadmin', '.superadmin'],
  ['/workspace', '.ws-dashboard'],
  ['/modules', '[data-testid="workspace-modules"]'],
  ['/drive', '.cloud-drive'],
  ['/search', '.ws-search'],
  ['/trash', '.ws-trash'],
  ['/chat', '.uchat-page'],
  [`/chat/${roomId}`, '.uchat-page'],
  ['/notifications-center', '[data-testid="notifications-center"] h1'],
  ['/activities', '.uact-cat'],
  ['/activities/modules', '#module-platform-mafia'],
  ['/activities/mafia', '.mafia-games'],
  [`/activities/mafia/${gameId}`, '.mafia-board'],
  ['/activities/studio', '#asm-title'],
  [`/activities/studio/${activityId}`, '#asm-title'],
  [`/activities/${activityId}/run`, '.uact-runner'],
  [`/activities/attempts/${attemptId}`, '.uact-arena__results .app-time-series'],
];
const commercialRoutes = [
  ['/cabinet', '.cabinet'],
  [`/payments/return?paymentId=${uuid(710)}`, 'main p[role="status"]'],
  ['/settings/security', '.security-view'],
  ['/settings/privacy', '.privacy'],
  [`/accounts/${account.id}`, '.overview'],
  [`/accounts/${account.id}/members`, '.members'],
  [`/accounts/${account.id}/billing`, '.billing'],
  [`/accounts/${account.id}/usage`, '.usage .app-capacity-meter'],
  [`/accounts/${account.id}/analytics`, '.analytics .app-bar-chart__column'],
  [`/accounts/${account.id}/audit`, '.audit'],
  [`/accounts/${account.id}/invitations`, '.invitations'],
];
const publicRoutes = [
  ...settingsPaths('/operator'),
  '/operator',
  '/operator/catalog',
  '/operator/payments',
  '/operator/analytics',
  '/legal',
  '/',
  '/platform',
  '/plans',
  '/plans/business',
  '/settings',
  '/settings/appearance',
  '/settings/shortcuts',
  '/settings/navigation',
  '/settings/bottom-nav',
  '/__dev/components',
  '/does-not-exist',
  '/login',
  '/admin/login',
  '/register',
  '/verify-email',
  '/resend-verification',
  '/forgot-password',
  '/reset-password?token=synthetic',
  '/invitation',
  '/activate?token=synthetic',
  '/password-reset?token=synthetic',
  '/mfa-recovery?token=synthetic',
  '/auth/callback/google',
  '/admin/forgot-password',
  '/admin/mfa-recovery',
];
const educationRoutes = [
  ...['/education', '/parent', '/student']
    .flatMap(settingsPaths)
    .map((path) => [path, '.settings-layout']),
  ['/today', '.edu-next'],
  ['/calendar', '.app-calendar-time-grid,.app-calendar-agenda'],
  ['/people', `main .app-data-table a[href="/students/${educationStudentId}"]`],
  ['/people?tab=groups', `main .app-data-table a[href="${educationGroupPath}"]`],
  [educationGroupPath, '[data-student-id]'],
  [`/students/${educationStudentId}`, 'main .app-metric-card'],
  [`${educationGroupPath}/activities`, 'main .app-disclosure__trigger'],
  [`${educationGroupPath}/attendance`, '#attendance-week'],
  [`${educationGroupPath}/journal?view=table`, '#education-journal-student'],
  ['/more', 'main h1'],
  ['/education/profile', 'main h1'],
  ['/notifications', 'main h1'],
  ['/attention', 'main h1'],
  ['/calendar/new', 'main h1'],
  ['/lessons/new', 'main h1'],
  ['/groups/new', 'main h1'],
  ['/students/new', 'main h1'],
  ['/materials', 'main h1'],
  ['/materials/upload', 'main h1'],
  ['/programs', 'main h1'],
  ['/homework', 'main h1'],
  ['/homework/new', 'main h1'],
  ['/messages', '.uchat-page'],
  ['/assessments', 'main h1'],
  ['/assessments/new', 'main h1'],
  ['/devices', '[data-testid="device-row"]'],
  ['/education/contexts', 'main .app-field-stack'],
  ['/education/student-activate', 'main form'],
  ['/homework/' + educationFixture.homeworkId, 'main .app-entity-page'],
  ['/homework/submissions/' + educationFixture.submissionId, 'main .app-entity-page'],
  ['/programs/' + educationFixture.programSummary.id, 'main .app-entity-page'],
  [
    '/programs/' + educationFixture.programSummary.id + '/modules/' + educationFixture.moduleId,
    'main .app-entity-page',
  ],
  ['/messages/new', '.uchat-page'],
  ['/messages/' + roomId, '.uchat__composer textarea'],
  ['/lessons/current', 'main .app-entity-page'],
  ['/lessons/' + educationLessonId, 'main .app-entity-page'],
  ['/lessons/' + educationLessonId + '/edit', 'main form'],
  ['/lessons/' + educationLessonId + '/participants', 'main .app-data-table'],
  ['/lessons/' + educationFixture.completedLessonId + '/results', 'main [data-result-student]'],
  ['/lessons/' + educationLessonId + '/materials', 'main .app-file-identity'],
  ['/assessments/' + activityId + '/edit', '#asm-title'],
  ['/assessments/' + activityId + '/results', '.edu-results-workspace'],
  [
    '/assessments/' + activityId + '/results/' + educationFixture.assessmentAttemptId,
    '.edu-attempt-list button[aria-current="true"] .edu-attempt-item',
  ],
  ['/student/home', 'main .app-page-header'],
  ['/student/schedule', 'main .app-page-header'],
  ['/student/diary', 'main .app-page-header'],
  ['/student/diary/' + educationLessonId, 'main .app-file-identity'],
  ['/student/homework', 'main .app-collection-page'],
  ['/student/homework/' + educationFixture.homeworkId, 'main .app-entity-page'],
  ['/student/messages', '.uchat-page'],
  ['/student/messages/' + roomId, '.uchat__composer textarea'],
  ['/student/notifications', 'main h1'],
  ['/student/activities', 'main .app-card-grid'],
  [
    '/student/assessments/' + activityId + '?attemptId=' + educationFixture.assessmentAttemptId,
    '.uact-runner',
  ],
  ['/student/typing/platform-typing?attempt=' + attemptId, '.uact-arena__results'],
  ['/student/logic/platform-logic?attempt=' + educationFixture.logicAttemptId, '.uact-logic__card'],
  ['/student/achievements', 'main h1'],
  ['/student/progress', 'main .app-time-series'],
  ['/student/documents', 'main .app-item-list'],
  ...['home', 'schedule', 'diary', 'homework', 'progress', 'messages', 'notifications'].map(
    (section) => ['/parent/' + section, section === 'messages' ? '.uchat' : 'main h1'],
  ),
];
const educationGuestRoutes = ['/education/login', '/parent/activate'];

async function openStyleRoute(path, selector) {
  await navigateClientSide(page, path);
  const expected = new URL(path, base);
  try {
    // URL changes before lazy route components have loaded.
    await page.waitForFunction((target) => {
      const app = document.querySelector('#app')?.__vue_app__;
      return (
        app?.config.globalProperties.$router.currentRoute.value.fullPath === target &&
        !document.querySelector('.app-layout__page--transitioning')
      );
    }, expected.pathname + expected.search);
    if (expected.pathname === '/people') {
      await revealTableRow(
        page.locator(selector).first().locator('xpath=ancestor::*[@data-row-key][1]'),
      );
    }
    await page.locator(selector).first().waitFor();
    await page.waitForFunction(
      () => !document.querySelector('main .app-skeleton,main [aria-busy=true]'),
    );
  } catch (cause) {
    throw new Error(
      `Style route ${path} did not render ${selector} at ${new URL(page.url()).pathname}`,
      { cause },
    );
  }
}

// The viewport alone cannot detect a table squeezed by a sidebar or a zero-height chat history.
async function verifyContentReflow() {
  const resize = async (width, height = 900) => {
    await page.setViewportSize({ width, height });
    await waitForContentLayout();
  };
  const layout = await page.evaluate(() => ({
    theme: document.documentElement.dataset.theme,
    language: document.documentElement.lang,
    appearance: JSON.parse(localStorage.getItem('platform.appearance.v1') ?? 'null') ?? {},
  }));
  const viewport = page.viewportSize();
  const toggle = page.locator('.app-workspace-sidebar__toggle');
  const menu = page.locator('main [data-row-key] [data-context-trigger]').first();
  const disclosure = page.locator('main [data-row-key] .app-disclosure__trigger').first();
  const status = page.locator('#assessment-list-status');
  const compact = page.locator('main .app-data-table__accordion');
  const assertHeaders = async (selector, labels) => {
    const cells = page.locator(selector + ' thead th');
    assert.deepEqual(
      (await cells.allInnerTexts()).map((text) => text.trim()).filter(Boolean),
      labels,
    );
    const broken = await cells.evaluateAll((nodes) =>
      nodes
        .filter((node) => {
          const range = document.createRange();
          range.selectNodeContents(node);
          const rects = Array.from(range.getClientRects()).filter((rect) => rect.width > 0);
          return rects.some((rect) => Math.abs(rect.top - rects[0].top) > 6);
        })
        .map((node) => node.innerText),
    );
    assert.deepEqual(broken, [], 'Short headings must stay on one line');
  };
  try {
    await setAppearance('light', 'en', { fontScale: 1, animations: false });
    await resize(1440);
    await openStyleRoute('/assessments', 'main [data-row-key]');
    await assertHeaders('main table', [
      'Test',
      'Status',
      'Version',
      'Questions',
      'Attempts',
      'Accuracy',
    ]);
    assert.ok((await page.locator('main tbody tr').first().boundingBox()).height < 120);
    for (const width of [672, 673, 768]) {
      await resize(width);
      await compact.waitFor();
      assert.equal(await page.locator('main table').count(), 0);
    }
    await resize(320, 568);
    const primary = page.locator('main .app-table-toolbar__primary');
    const controls = primary.getByRole('button', { name: 'More table controls' });
    assert.equal((await controls.innerText()).trim(), 'Controls');
    assert.ok(
      Math.abs((await controls.boundingBox()).width - (await primary.boundingBox()).width) < 1,
    );
    await controls.press('Enter');
    assert.ok(
      Math.abs((await status.boundingBox()).width - (await primary.boundingBox()).width) < 1,
    );
    await controls.press('Enter');
    await setAppearance('dark', 'ru', { fontScale: 1.4 });
    await resize(900);
    await disclosure.press('Enter');
    assert.equal(await disclosure.getAttribute('aria-expanded'), 'true');
    await menu.press('Enter');
    await page.locator('[data-menu-id="assign"]').waitFor();
    assert.deepEqual(
      await page
        .locator('[data-menu-id]')
        .evaluateAll((nodes) => nodes.map((node) => node.dataset.menuId)),
      ['edit', 'attempts', 'assign'],
    );
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => document.activeElement?.matches('[data-context-trigger]'));
    await page.locator('main .app-table-toolbar__primary button').last().press('Enter');
    await status.press('ArrowDown');
    await page.locator('[data-menu-id="PUBLISHED"]').waitFor();
    assert.equal(await page.getByRole('menuitemradio').count(), 4);
    assert.ok(
      await page.getByRole('menuitemradio').evaluateAll((items) =>
        items.every((item) => {
          const rect = item.getBoundingClientRect();
          const range = document.createRange();
          range.selectNodeContents(item);
          const walker = document.createTreeWalker(item, NodeFilter.SHOW_TEXT);
          while (walker.nextNode()) {
            if (!walker.currentNode.textContent.trim()) continue;
            range.selectNodeContents(walker.currentNode);
            const lines = Array.from(range.getClientRects()).filter((r) => r.width > 0);
            if (lines.some((line) => Math.abs(line.y - lines[0].y) > 4)) return false;
          }
          return rect.left >= 0 && rect.right <= innerWidth + 1;
        }),
      ),
      'Dropdown options fit the screen and their complete labels',
    );
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.activeElement?.id === 'assessment-list-status');
    assert.match(await status.innerText(), /Опубликован/);
    await disclosure.waitFor();
    if ((await disclosure.getAttribute('aria-expanded')) === 'false')
      await disclosure.press('Enter');
    await toggle.click();
    await page.locator('main table').waitFor();
    await assertHeaders('main table', [
      'Тест',
      'Статус',
      'Версия',
      'Вопросы',
      'Попытки',
      'Точность',
    ]);
    assert.equal(await page.locator('main tbody tr [data-context-trigger]').count(), 1);
    await toggle.click();
    await compact.waitFor();
    assert.equal(await disclosure.getAttribute('aria-expanded'), 'true');
    assert.match(await status.innerText(), /Опубликован/);

    await openStyleRoute(educationGroupPath + '/journal?view=table', '#education-journal-student');
    const matrix = page.locator('.edu-journal-matrix');
    await page.locator('main .app-data-table__accordion--embedded').first().waitFor();
    assert.equal(await matrix.count(), 0);
    await toggle.click();
    await matrix.waitFor();
    const headings = (await matrix.locator('thead th').allInnerTexts()).map((text) => text.trim());
    assert.match(headings[1], /^4\s+ноя/);
    await assertHeaders('.edu-journal-matrix', [
      'Ученик',
      headings[1],
      'Освоено',
      'Явка',
      'Пропуски',
    ]);
    await toggle.click();
    await matrix.waitFor({ state: 'detached' });
    assert.match(page.url(), /view=table/);
    await resize(320, 568);
    const student = page.locator('#education-journal-student');
    const picker = await student.boundingBox();
    const download = await page
      .locator('main .app-toolbar')
      .filter({ has: student })
      .locator('.app-toolbar__actions button')
      .boundingBox();
    assert.ok(
      Math.abs(download.y - picker.y) < 1 &&
        Math.abs(download.height - picker.height) < 1 &&
        picker.width > 220 &&
        download.x > picker.x + picker.width,
      'The journal picker fills the space beside the aligned export control',
    );
    await page.getByRole('banner').locator('[data-page-back]').waitFor();
    assert.equal(await page.locator('main [data-page-back]').count(), 0);
    const rows = page.locator('main .app-data-table__accordion--embedded [data-row-key]');
    const first = rows.first();
    const summary = first.getByRole('button');
    await summary.waitFor();
    assert.equal(await summary.getAttribute('aria-expanded'), 'false');
    assert.equal(await summary.locator('.app-badge').innerText(), 'Освоено');
    assert.doesNotMatch(await first.innerText(), /Посещаемость|Результаты|Публикация/);
    const header = page
      .locator('main .app-page-section')
      .filter({ has: page.locator('.app-data-table__accordion--embedded') })
      .first()
      .locator('.app-page-section__header');
    assert.ok(
      await header.evaluate((node) => {
        const title = node.querySelector('h2, h3').getBoundingClientRect();
        const date = node.querySelector('.app-secondary-text');
        const bounds = date.getBoundingClientRect();
        return (
          bounds.top >= title.bottom - 1 &&
          bounds.top - title.bottom <= 4 &&
          bounds.height <= parseFloat(getComputedStyle(date).lineHeight) + 1
        );
      }),
      'Keep the lesson schedule on one line immediately below the title',
    );
    const fontSize = (element) =>
      element.evaluate((node) => parseFloat(getComputedStyle(node).fontSize));
    assert.ok(
      (await fontSize(page.locator('.app-layout__section-title'))) > (await fontSize(student)),
      'The page title must stay larger than the picker at 320px',
    );
    await summary.press('Enter');
    const details = first.getByRole('region');
    await details.getByText('Присутствует', { exact: true }).waitFor();
    await details.getByText('Опубликован', { exact: true }).waitFor();
    const lessonLink = details.getByRole('link');
    assert.ok(
      (await lessonLink.getAttribute('href')).endsWith(
        '#result-student-' + (await first.getAttribute('data-row-key')),
      ),
    );
    await lessonLink.press('Escape');
    await details.waitFor({ state: 'hidden' });
    assert.ok(await summary.evaluate((element) => element === document.activeElement));
    await assertJournalDrag(false);
    await setTouchEmulation(true);
    try {
      await openStyleRoute(
        educationGroupPath + '/journal?view=table',
        '#education-journal-student',
      );
      await assertJournalDrag(true);
    } finally {
      await setTouchEmulation(false);
    }
    await openStyleRoute('/calendar', '.app-calendar__picker');
    const calendarRow = page.locator('.app-calendar__nav');
    const dateControls = await calendarRow
      .locator(':scope > :is(button, .app-calendar__picker)')
      .evaluateAll((controls) =>
        controls.slice(0, 3).map((control) => {
          const box = control.getBoundingClientRect();
          return box.top + box.height / 2;
        }),
      );
    assert.equal(dateControls.length, 3);
    assert.ok(
      Math.max(...dateControls) - Math.min(...dateControls) < 1,
      'Period arrows stay beside the date',
    );
    await openStyleRoute(educationGroupPath + '/attendance', '#attendance-week');
    const date = page.locator('#attendance-week');
    for (const width of [320, 360, 375, 393]) {
      await resize(width, 680);
      await date.focus();
      assert.ok(
        await date.evaluate(
          (input) => input.value.length >= 8 && input.scrollWidth <= input.clientWidth + 1,
        ),
        'The entire date stays visible',
      );
    }
    const before = await date.inputValue();
    await page.locator('.edu-week-nav__actions > button').last().press('Enter');
    await page.waitForFunction(
      (before) => document.querySelector('#attendance-week')?.value !== before,
      before,
    );
    assert.ok(
      await date.evaluate(
        (input) => input.value.length >= 8 && input.scrollWidth <= input.clientWidth + 1,
      ),
    );

    await resize(1440);
    await setAppearance('light', 'en', { fontScale: 1 });
    await openStyleRoute('/admin/profile/consents', '.core-consents');
    await resize(320, 680);
    await setAppearance('dark', 'ru', { fontScale: 1.4 });
    await page.waitForFunction(() => {
      const active = document.querySelector('main .app-tabs__tab--active');
      if (!active) return false;
      const box = active.closest('.app-tabs').getBoundingClientRect(),
        label = active.getBoundingClientRect();
      return label.left >= box.left - 1 && label.right <= box.right + 1;
    });
    await openStyleRoute('/workspace', 'main h1');
    const search = page.getByTestId('header-search-trigger');
    await search.press('Enter');
    await page.waitForFunction(() => document.activeElement?.id === 'global-search-input');
    await page.keyboard.type('abc');
    assert.equal(await page.locator('#global-search-input').inputValue(), 'abc');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() =>
      document.activeElement?.matches('[data-header-search-trigger]'),
    );

    const draft = 'Тестовое сообщение для проверки переноса.';
    for (const path of ['/chat/', '/messages/', '/student/messages/']) {
      await resize(768, 1024);
      await openStyleRoute(path + roomId, '#uchat-composer');
      const field = page.locator('#uchat-composer');
      await field.fill(draft);
      await field.evaluate((node) => node.setSelectionRange(4, 7));
      const original = await field.elementHandle();
      for (const [width, height] of [
        [768, 1024],
        [1024, 768],
        [767, 1024],
        [568, 320],
        [320, 568],
      ]) {
        await resize(width, height);
        assert.ok(
          await original.evaluate((node, draft) => {
            const history = document.querySelector('.uchat__timeline').getBoundingClientRect();
            const input = node.getBoundingClientRect();
            const send = node
              .closest('.uchat__composer-row')
              .querySelector(':scope > button:last-child')
              .getBoundingClientRect();
            const fixed = document.querySelector('.app-bottom-nav')?.getBoundingClientRect();
            const bottom = fixed?.height ? fixed.top : innerHeight;
            return (
              node.isConnected &&
              node.value === draft &&
              node.selectionStart === 4 &&
              node.selectionEnd === 7 &&
              input.width >= 100 &&
              history.height > 40 &&
              history.bottom <= input.top + 1 &&
              send.height >= 40 &&
              send.bottom <= bottom + 1 &&
              send.right <= innerWidth + 1 &&
              input.height <= Math.max(innerHeight * 0.24, 80)
            );
          }, draft),
          path + ' preserves draft, caret, history and send control at ' + width,
        );
      }
      await field.fill('');
      await original.dispose();
    }
  } finally {
    await page.setViewportSize(viewport);
    await setAppearance(layout.theme, layout.language, {
      animations: true,
      fontScale: 1,
      ...layout.appearance,
    });
  }
}

async function verifyEducationRoutes() {
  await verifyContentReflow();
  for (const [path, selector] of educationRoutes) {
    if (path.startsWith('/assessments/') && path.endsWith(educationFixture.assessmentAttemptId)) {
      educationFixture.enableResults();
      await openStyleRoute('/assessments', 'main h1');
    }
    await openStyleRoute(path, selector);
    assert.equal(
      await page.locator('main .app-error').count(),
      0,
      `Unexpected error state in populated Education fixture: ${path}`,
    );
    if (path === `${educationGroupPath}/activities`) {
      await page.getByRole('button', { name: 'Style learner', exact: true }).click();
      await page.locator('.edu-activity-progress .app-time-series').first().waitFor();
      assert.equal(await page.locator('.edu-activity-progress .app-time-series').count(), 3);
    }
    if (path === '/education/profile')
      await page.locator('main .app-radio-group--cards input[value="system"]').waitFor();
    await educationMatrix(path);
    if (path === '/today')
      await stableScreenshot(page, `${artifacts}/typography-education-desktop.png`);
  }
}

async function verifyRoleShell(start, destination, selector) {
  await page.setViewportSize({ width: 1440, height: 1000 });
  await setAppearance('light', 'en');
  await openStyleRoute(start, 'main h1');
  const header = await page.locator('.app-layout .app-header').elementHandle();
  const sidebar = await page.locator('.app-workspace-sidebar').elementHandle();
  assert.ok(header && sidebar, `${start}: shared workspace shell must be mounted`);
  await openStyleRoute(destination, selector);
  assert.ok(
    await header.evaluate((node) => node.isConnected),
    `${destination}: header was replaced`,
  );
  assert.ok(
    await sidebar.evaluate((node) => node.isConnected),
    `${destination}: sidebar was replaced`,
  );
  assert.equal(await page.locator('main h1').count(), 1, destination);
}

async function verifyWorkspaceNames(label) {
  const report = await new AxeBuilder({ page })
    .include('main')
    .withRules([
      'button-name',
      'link-name',
      'label',
      'aria-valid-attr-value',
      'aria-required-children',
      'aria-required-parent',
      'duplicate-id-aria',
    ])
    .analyze();
  assert.deepEqual(
    report.violations.map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) })),
    [],
    label,
  );
}

async function verifyEducationWorkspaces() {
  await verifyRoleShell('/today', '/calendar', '.app-calendar-time-grid,.app-calendar-agenda');
  await verifyRoleShell('/student/home', '/student/documents', 'main .app-item-list');
  await page.getByRole('button', { name: 'Folder: projects' }).click();
  await page.getByRole('button', { name: 'Folder: week-one' }).click();
  const file = page.getByRole('button', { name: 'Preview code.txt', exact: true });
  await file.waitFor();
  await verifyWorkspaceNames('Student documents accessible actions');
  await file.focus();
  await page.keyboard.press('Enter');
  await page.getByRole('dialog').getByText(educationFixture.fileText, { exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  assert.ok(await file.evaluate((node) => node === document.activeElement));
  await educationMatrix('student nested documents');
  await setAppearance('light', 'en');
  await page.setViewportSize({ width: 320, height: 820 });
  await page
    .locator('main .app-breadcrumbs')
    .getByRole('button', { name: /hidden/i })
    .click();
  await page.getByRole('menuitem', { name: 'projects', exact: true }).click();
  await page.getByRole('button', { name: 'Folder: week-one' }).click();
  await file.waitFor();
  const deniedSpace = '**/api/storage/space';
  await page.route(deniedSpace, (route) =>
    route.fulfill({
      status: 403,
      json: { error: { code: 'forbidden', message: 'Fixture access denied' } },
    }),
  );
  try {
    await page.getByRole('button', { name: 'Refresh', exact: true }).click();
    const denied = page.locator('main .app-error');
    await denied.waitFor();
    assert.match(await denied.innerText(), /Access denied/i);
    assert.equal(await file.count(), 0);
    assert.equal(await page.locator('main input[type=file]').count(), 0);
    await educationMatrix('student documents access denied');
  } finally {
    await page.unroute(deniedSpace);
  }

  await verifyRoleShell('/parent/home', '/parent/schedule', 'main h1');
  await page.getByRole('tab', { name: 'Calendar', exact: true }).click();
  await page
    .locator('.app-calendar-month')
    .getByText('Style fixture lesson', { exact: true })
    .first()
    .waitFor();
  await verifyWorkspaceNames('Parent calendar accessible controls');
  await educationMatrix('parent calendar');
  await openStyleRoute('/student/schedule', 'main h1');
  await page.getByRole('tab', { name: 'Calendar', exact: true }).click();
  await page
    .locator('.app-calendar-month')
    .getByText('Style fixture lesson', { exact: true })
    .first()
    .waitFor();
  await educationMatrix('student calendar');

  await openStyleRoute(
    '/student/typing/platform-typing?attempt=' + attemptId,
    '.uact-arena__results',
  );
  await page.locator('[data-tab-value="records"]').click();
  await page.locator('[data-typing-stat="best"] strong').waitFor();
  assert.equal(await page.locator('[data-typing-stat="best"] strong').innerText(), '93');
  assert.equal(await page.locator('[data-typing-stat="total"] strong').innerText(), '42');
  assert.equal(await page.locator('[data-typing-stat="currency"] strong').innerText(), '25');
  await educationMatrix('student typing records');

  await openStyleRoute('/devices', '[data-testid="device-row"]');
  await setAppearance('light', 'en');
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.getByRole('button', { name: 'Details', exact: true }).click();
  const dialog = page.getByRole('dialog');
  await dialog.locator('[data-action=retry_recovery]').waitFor();
  assert.equal(await dialog.locator('[data-action=assign]').count(), 0);
  assert.equal(await dialog.getByRole('progressbar').getAttribute('aria-valuenow'), '2');
  assert.equal(await dialog.getByRole('progressbar').getAttribute('aria-valuemax'), '3');
  await educationMatrix('classroom details');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await setAppearance('light', 'en');
  await page.getByRole('button', { name: 'Classrooms', exact: true }).click();
  await dialog.getByText('Fixture classroom', { exact: true }).waitFor();
  await educationMatrix('classroom manager');
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
}

async function verifyEducationGuestRoutes() {
  for (const path of educationGuestRoutes) {
    await page.goto(base + path, { waitUntil: 'networkidle' });
    await page.waitForURL((url) => url.pathname === path);
    await page.locator('main h1').waitFor({ state: 'attached' });
    await educationMatrix(path);
  }
  await setAppearance('light', 'en');
  await page.setViewportSize({ width: 1440, height: 1000 });
}

async function verifyEducationInteractions() {
  await verifyReferenceToday();
  await navigateClientSide(page, '/today');
  await page.locator('.edu-next').waitFor();
  await assertTouchTargets(
    ['.edu-next__actions a', '.edu-attention__item', '.app-bottom-nav__link'],
    '/today',
  );
  await verifyNarrowCalendar();
  await verifyCompactGroup();
  await page.setViewportSize({ width: 320, height: 852 });
  assert.equal(await page.locator('.app-header .edu-topbar__organization').count(), 0);
  const menuButton = page.locator('.app-layout__menu-button');
  await menuButton.click();
  const organization = page
    .locator('.mobile-menu')
    .getByText('Style fixture school', { exact: true });
  await organization.waitFor();
  assert.ok(
    await organization.evaluate((el) => el.scrollWidth <= el.clientWidth + 1),
    'The mobile menu must show the organization name without clipping',
  );
  await menuButton.click();
  await page.locator('.app-layout--menu-open').waitFor({ state: 'detached' });
  await page.setViewportSize({ width: 393, height: 900 });
  await setAppearance('dark', 'en');
  await openStyleRoute('/assessments/new', '#asm-title');
  const assessmentTitle = page.locator('#asm-title');
  const back = page.getByRole('button', { name: 'Back to assessments', exact: true });
  const discard = page.getByRole('dialog', { name: 'Unsaved changes' });
  await assessmentTitle.fill('Unsaved assessment draft');
  await page.getByRole('button', { name: '+ Short answer', exact: true }).click();
  await page.locator('[id^=asm-prompt-]').fill('Enter the word Platform');
  await page.locator('[id^=asm-answer-]').fill('Platform');
  await educationMatrix('assessment question editor');
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  await page
    .locator('.uact-assess__prompt')
    .getByText('Enter the word Platform', { exact: true })
    .waitFor();
  await page.getByRole('textbox', { name: 'Enter the word Platform' }).waitFor();
  assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
  await educationMatrix('assessment preview');
  await page.getByRole('button', { name: 'Exit preview', exact: true }).click();
  assert.equal(await page.locator('[id^=asm-answer-]').inputValue(), 'Platform');
  await page.setViewportSize({ width: 393, height: 900 });
  await back.click();
  await discard.waitFor({ timeout: 5000 });
  await page.keyboard.press('Escape');
  await discard.waitFor({ state: 'hidden' });
  assert.equal(await assessmentTitle.inputValue(), 'Unsaved assessment draft');
  await back.click();
  await discard.getByRole('button', { name: 'Discard changes' }).click();
  await page.waitForURL((url) => url.pathname === '/assessments');
}

mkdirSync(artifacts, { recursive: true });
try {
  await page.goto(base + '/', { waitUntil: 'networkidle' });
  await page.waitForFunction(
    () => !!document.querySelector('#app')?.__vue_app__?.config.globalProperties.$router,
  );
  // Read the registered routes, including records built with map/spread.
  const named = new Map(
    await page.evaluate(() => {
      const router = document.querySelector('#app').__vue_app__.config.globalProperties.$router;
      return router
        .getRoutes()
        .filter((route) => typeof route.name === 'string')
        .map((route) => [route.name, route.path.replace(/\/$/, '') || '/']);
    }),
  );
  const educationEnabled = await page.evaluate(() => {
    const router = document.querySelector('#app').__vue_app__.config.globalProperties.$router;
    return router.getRoutes().some((route) => String(route.name).startsWith('education-'));
  });
  const tested = [...coreRoutes, ...commercialRoutes, ...(educationEnabled ? educationRoutes : [])]
    .map(([path]) => path)
    .concat(
      publicRoutes.map((path) => path.split('?')[0]),
      ...(educationEnabled ? educationGuestRoutes : []),
      '/settings/developer',
      '/mfa',
    );
  const resolved = await page.evaluate((paths) => {
    const router = document.querySelector('#app').__vue_app__.config.globalProperties.$router;
    return paths.map((path) => {
      const name = router.resolve(path).name;
      return {
        path,
        name: name === 'not-found' && path !== '/does-not-exist' ? null : (name ?? null),
      };
    });
  }, tested);
  const covered = new Set(resolved.map((route) => route.name));
  assert.deepEqual(
    resolved.filter((route) => route.name === null).map((route) => route.path),
    [],
    'Unknown routes in style matrix',
  );
  assert.deepEqual(
    [...covered].sort(),
    [...named.keys()].sort(),
    'Every named route needs a style matrix entry',
  );
  assert.ok(
    !educationOnly || educationEnabled,
    'Education-only matrix requires the Education routes to be enabled',
  );
  if (educationEnabled) await verifyEducationGuestRoutes();
  if (educationOnly) {
    await coreLogin();
    await verifyEducationRoutes();
    await verifyEducationWorkspaces();
    await setTouchEmulation(true);
    await page.setViewportSize({ width: 393, height: 900 });
    await verifyEducationInteractions();
    await setTouchEmulation(false);
  } else {
    await coreLogin();
    await navigateClientSide(page, '/chat');
    await assertMessengerFillsViewport();
    await assertMessengerFolderDrag(false);
    await page.setViewportSize({ width: 1440, height: 1200 });
    await assertMessengerFillsViewport();
    await page.setViewportSize({ width: 1440, height: 1000 });
    await navigateClientSide(page, '/settings/developer');
    await page.waitForURL((url) => url.pathname === '/admin/accounts');
    await page.locator('.admin-resource').waitFor();
    await verifyNotificationPanel();
    await verifyNotificationHistoryTable();
    await verifyDriveNavigation();
    for (const [path, selector] of coreRoutes) {
      await openStyleRoute(path, selector);
      if (path === '/admin' || path === '/admin/superadmin') {
        const capacity = page.getByTestId('platform-disk');
        await capacity.getByText('6 GB free of 10 GB', { exact: true }).waitFor();
        assert.equal(await capacity.getByRole('meter').getAttribute('aria-valuenow'), '40');
      }
      if (['/workspace', '/modules', '/search', '/trash', '/notifications-center'].includes(path)) {
        const shell = page.locator('.app-layout__controls');
        await page.setViewportSize({ width: 1440, height: 1000 });
        const sidebar = page.locator('.app-workspace-sidebar__nav');
        const activeLink = sidebar.locator(`a[aria-current="page"][href="${path}"]`);
        await activeLink.waitFor();
        assert.equal(await activeLink.count(), 1, `${path}: exactly one active sidebar link`);
        assert.equal(await page.locator(`main a[href="${path}"][aria-current="page"]`).count(), 0);
        assert.equal(
          await shell.getByTestId('header-search-trigger').count(),
          1,
          `${path}: one search button`,
        );
        assert.equal(
          await shell.getByTestId('command-palette-trigger').count(),
          0,
          `${path}: no redundant Spotlight button`,
        );
        for (const id of ['shell-workspace-link', 'shell-modules-link', 'shell-trash-link'])
          assert.equal(
            await shell.getByTestId(id).count(),
            0,
            `Workspace sidebar already provides ${id}`,
          );
      }
      if (path === '/workspace') await verifyDashboardLabels();
      if (path === '/search') await verifyGlobalSearchLayout();
      if (path === '/trash') await verifyTrashConfirmationLayout();
      await matrix(path);
      if (path === '/activities') await verifyTypingLabels();
      if (path === '/admin')
        await stableScreenshot(page, `${artifacts}/typography-dashboard-desktop.png`);
      if (path === `/activities/attempts/${attemptId}`) {
        assert.equal(
          await page.locator('.uact-arena__results .app-time-series polyline').count(),
          2,
        );
        assert.equal(
          await page
            .locator('.uact-arena__results .app-time-series circle[fill="var(--danger)"]')
            .count(),
          1,
        );
        await page.locator('[data-tab-value="records"]').click();
        await page.locator('[data-typing-stat="best"] strong').waitFor();
        const history = page.locator('.uact-arena__history');
        await history.getByText('Numbers and punctuation', { exact: true }).first().waitFor();
        await history.getByText('Sentences', { exact: true }).first().waitFor();
        assert.equal(await page.locator('[data-typing-stat="best"] strong').innerText(), '93');
        assert.equal(await page.locator('[data-typing-stat="total"] strong').innerText(), '42');
        assert.equal(await page.locator('[data-typing-stat="currency"] strong').innerText(), '25');
        await educationMatrix('typing records');
        await setAppearance('light', 'en', {
          colorMode: 'default',
          density: 'comfortable',
          spacingScale: 1,
          radiusScale: 1,
        });
      }
    }
    if (educationEnabled) {
      await verifyEducationRoutes();
      await verifyEducationWorkspaces();
    }
    await page.setViewportSize({ width: 393, height: 900 });
    await setTouchEmulation(true);
    await navigateClientSide(page, '/chat');
    await page.locator('.app-tabs__tab').first().waitFor();
    await assertTouchTargets(['.app-tabs__tab'], '/chat');
    await assertMessengerFolderDrag(true);
    await navigateClientSide(page, `/chat/${roomId}`);
    await page.locator('.uchat__composer textarea').waitFor();
    await assertMessengerFillsViewport();
    await assertTouchTargets(['.uchat__composer textarea'], `/chat/${roomId}`);
    await page.setViewportSize({ width: 320, height: 680 });
    await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
    await assertMessengerFillsViewport();
    await verifyChatActions(page);
    await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1'));
    await page.setViewportSize({ width: 393, height: 900 });
    if (educationEnabled) await verifyEducationInteractions();
    await setTouchEmulation(false);
    await page.setViewportSize({ width: 1440, height: 1000 });
    await navigateClientSide(page, '/admin/settings');
    await page.locator('#config-setting-search').waitFor();
    await stableScreenshot(page, `${artifacts}/typography-settings-desktop.png`);
    await page.getByRole('button', { name: 'Add setting', exact: true }).click();
    await page.getByRole('dialog', { name: 'Add setting', exact: true }).waitFor();
    await matrix('configuration dialog');
    await page.setViewportSize({ width: 393, height: 1000 });
    await stableScreenshot(page, `${artifacts}/typography-settings-mobile.png`);
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
    await commercialLogin();
    await verifyRoleShell(`/accounts/${account.id}`, `/accounts/${account.id}/billing`, '.billing');
    for (const [path, selector] of commercialRoutes) {
      await openStyleRoute(path, selector);
      await matrix(path);
      if (path.endsWith('/analytics') || path.endsWith('/usage')) {
        assert.deepEqual(
          await page
            .getByRole('meter')
            .evaluateAll((nodes) =>
              nodes.map((node) => Number(node.getAttribute('aria-valuenow'))),
            ),
          [50, 75, 100, 0],
        );
      }
    }
    await openStyleRoute(`/accounts/${account.id}/analytics`, '.app-bar-chart__column');
    await setAppearance('light', 'en');
    await page.locator('#analytics-days').click();
    await page.getByRole('menuitemradio', { name: 'Last 90 days', exact: true }).click();
    await page.locator('.app-bar-chart__column').nth(89).waitFor();
    assert.equal(await page.locator('.app-bar-chart__column').count(), 90);
    const chartData = page.locator('.app-bar-chart .app-disclosure');
    const trigger = chartData.locator('button[aria-expanded]');
    await trigger.focus();
    await page.keyboard.press('Enter');
    assert.equal(await chartData.getByRole('listitem').count(), 90);
    assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
    await trigger.press('Space');
    assert.equal(await trigger.getAttribute('aria-expanded'), 'false');
    await educationMatrix('commercial analytics 90 days');
    await setAppearance('light', 'en', {
      colorMode: 'default',
      density: 'comfortable',
      spacingScale: 1,
      radiusScale: 1,
    });
    await shellAction(page, 'logout', 'Sign out');
    await page.waitForURL((u) => u.pathname === '/login');
    for (const path of publicRoutes) {
      await page.goto(base + path, { waitUntil: 'networkidle' });
      await page.locator('main').waitFor();
      await matrix(path);
      if (path === '/settings/appearance')
        await stableScreenshot(page, `${artifacts}/typography-public-settings.png`);
    }
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto(base + '/plans', { waitUntil: 'networkidle' });
    await page.locator('.plans__table').waitFor();
    const planOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    );
    assert.ok(planOverflow <= 1, `plans mobile overflow: ${planOverflow}px`);
    const planFont = await page
      .locator('.plans__table tbody th[scope="rowgroup"]')
      .first()
      .evaluate((element) => getComputedStyle(element).fontFamily);
    assert.match(planFont, /Inter/);
    assert.match(planFont, /system-ui/);
    await stableScreenshot(page, `${artifacts}/typography-plans-mobile.png`);
    await page.setViewportSize({ width: 1440, height: 1000 });

    mfa = true;
    await commercialLogin();
    await page.locator('form').waitFor();
    await matrix('/mfa');
  }
  assert.deepEqual(errors, []);
  assert.ok(fonts.size > 0);
  assert.ok([...fonts].every((url) => new URL(url).origin === new URL(base).origin));
  writeFileSync(
    `${artifacts}/typography-results.json`,
    JSON.stringify(
      {
        fixtureOnly: true,
        passed: problems.length === 0,
        routes: educationOnly
          ? educationRoutes.length + educationGuestRoutes.length
          : tested.length,
        states,
        problems,
        localFonts: fonts.size,
      },
      null,
      2,
    ),
  );
  assert.deepEqual(problems, []);
  console.log(
    JSON.stringify({
      passed: true,
      fixtureOnly: true,
      routes: educationOnly ? educationRoutes.length + educationGuestRoutes.length : tested.length,
      states: states.length,
      textChecks: states.reduce((sum, s) => sum + s.checked, 0),
      localFonts: fonts.size,
    }),
  );
} catch (error) {
  writeFileSync(
    `${artifacts}/typography-failures.json`,
    JSON.stringify({ states, problems, errors }, null, 2),
  );
  throw error;
} finally {
  await browser.close();
}
