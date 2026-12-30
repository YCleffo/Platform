// Machine-readable acceptance contract. Route records come from the running Vue Router,
// and screenshot keys describe the actual role, route, viewport, language and theme.
export const baseRoutes = Object.freeze({
  catalog: '/',
  plans: '/plans',
  'plan-detail': '/plans/:code',
  settings: '/settings',
  security: '/settings/security',
  'universal-chat': '/chat',
  'universal-chat-room': '/chat/:id',
  drive: '/drive',
  trash: '/trash',
  login: '/login',
  'admin-login': '/admin/login',
  'admin-dashboard': '/admin',
  'admin-settings': '/admin/settings',
  'admin-security-mfa': '/admin/security/mfa',
  'admin-security-sessions': '/admin/security/sessions',
  'core-password-reset': '/password-reset',
  'core-mfa-recovery': '/mfa-recovery',
  'core-password-reset-request': '/admin/forgot-password',
  'core-mfa-recovery-request': '/admin/mfa-recovery',
  'account-overview': '/accounts/:accountId',
  'account-billing': '/accounts/:accountId/billing',
  'operator-console': '/operator',
});

export const educationRoutes = Object.freeze({
  'education-login': '/education/login',
  'education-contexts': '/education/contexts',
  'education-today': '/today',
  'education-group': '/groups/:id',
  'education-lesson': '/lessons/:id',
  'education-edit-lesson': '/lessons/:id/edit',
  'education-lesson-materials': '/lessons/:id/materials',
  'education-student-home': '/student/home',
  'education-student-documents': '/student/documents',
  'education-parent-home': '/parent/home',
});

export const publicNavigation = Object.freeze({
  'desktop-primary-settings': ['/plans', '/settings', 1440],
  'mobile-primary-settings': ['/plans', '/settings', 393],
  'mobile-indicator-catalog': ['/settings', '/', 393],
  'context-menu-catalog': ['/plans', '/', 1440],
  'plan-detail-back-320': ['/plans/business', '/', 320],
  'plan-detail-back-700': ['/plans/business', '/', 700],
  'mobile-menu-catalog': ['/settings', '/', 393],
  'guest-menu-settings': ['/plans', '/settings', 393],
  'core-password-reset-request': ['/password-reset', '/admin/forgot-password', 393],
  'core-mfa-recovery-request': ['/mfa-recovery', '/admin/mfa-recovery', 393],
});

export const captureKey = (screen, width, height, locale, theme) => `${screen}-${width}x${height}-${locale}-${theme}`;
const captures = (screen, route, variants) => variants.map(([width, height, locale, theme]) => ({
  id: captureKey(screen, width, height, locale, theme), screen, route, width, height, locale, theme,
}));
const publicVariants = [[320, 740, 'ru', 'light'], [393, 852, 'en', 'dark'], [844, 390, 'ru', 'dark'], [1440, 900, 'en', 'light']];
export const publicCaptures = [
  ...captures('public-settings', '/settings', publicVariants),
  ...captures('platform', '/platform', publicVariants),
  ...captures('commercial-login', '/login', publicVariants),
  ...captures('core-admin-login', '/admin/login', publicVariants),
];

const teacherSizes = [[393, 852], [1440, 1000]];
const teacherDesktopAndMobile = (locale, theme) => teacherSizes.map(([width, height]) => [width, height, locale, theme]);
const authenticatedCaptures = {
  'core-admin': [
    ...captures('settings', '/admin/settings', [
      [320, 740, 'ru', 'light'], [393, 852, 'en', 'dark'], [430, 932, 'en', 'light'], [768, 1024, 'ru', 'dark'],
      [1024, 768, 'en', 'light'], [1440, 900, 'ru', 'dark'], [1920, 1080, 'ru', 'light'], [844, 390, 'en', 'dark'],
    ]),
    ...captures('settings-invalid-draft', '/admin/settings', [[1440, 1000, 'ru', 'light']]),
  ],
  'education-teacher': [
    ...captures('today', '/today', ['ru', 'en'].flatMap((locale) => ['light', 'dark'].flatMap((theme) => teacherDesktopAndMobile(locale, theme)))),
    ...captures('group', '/groups/:id', [[393, 852, 'ru', 'light'], ...teacherDesktopAndMobile('en', 'dark')]),
    ...captures('lesson-edit', '/lessons/:id/edit', [[393, 852, 'ru', 'light']]),
    ...captures('lesson', '/lessons/:id/materials', [[393, 852, 'ru', 'light']]),
    ...captures('lesson', '/lessons/:id', teacherDesktopAndMobile('en', 'dark')),
  ],
  'education-parent': captures('home', '/parent/home', [[1440, 852, 'en', 'light']]),
  'education-student': captures('documents', '/student/documents', [[393, 852, 'ru', 'light']]),
  'commercial-account': [
    ...captures('overview', '/accounts/:id', [[393, 852, 'en', 'light'], [393, 852, 'en', 'dark'], [1440, 900, 'ru', 'light']]),
    ...captures('billing', '/accounts/:id/billing', [[393, 852, 'en', 'light']]),
  ],
  'commercial-operator': captures('privacy-queue', '/operator', [[1440, 1000, 'en', 'dark'], [393, 852, 'ru', 'light']]),
};

const role = (suite) => [suite, authenticatedCaptures[suite]];
const account = { captures: Object.fromEntries([role('commercial-account')]), results: ['frontend09-account-workspace-closeout.json'] };
const billing = { captures: Object.fromEntries([role('commercial-operator')]), results: ['billing-real-results.json', 'billing-paid-results.json', 'operators-real-results.json'] };
export const profiles = {
  frontend: { environment: 'test-mode preview with isolated HTTP fixtures' },
  core: { environment: 'isolated Core API', captures: Object.fromEntries([role('core-admin')]), results: ['core-auth-results.json', 'core-config-real-results.json'] },
  education: { environment: 'isolated Education and Storage API', captures: Object.fromEntries([role('education-teacher'), role('education-parent'), role('education-student')]), results: ['education-real/results.json'] },
  'commercial-account': { environment: 'isolated Commercial API workspace and access flows', ...account },
  'commercial-billing': { environment: 'isolated Commercial API billing and operator flows', ...billing },
  commercial: { environment: 'isolated Commercial API and synthetic payment transport', captures: { ...account.captures, ...billing.captures }, results: [...account.results, ...billing.results] },
};
