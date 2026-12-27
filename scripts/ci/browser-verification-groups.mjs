export const groups = [
  {
    name: 'appearance-theme-responsive',
    scripts: ['verify-responsive.mjs', 'verify-appearance.mjs', 'verify-ux.mjs'],
  },
  {
    name: 'accessibility-controls-typography',
    scripts: ['verify-authenticated-evidence.mjs', 'verify-accessibility.mjs', 'verify-controls.mjs', 'verify-typography.mjs', 'verify-mobile-components.mjs'],
  },
  {
    name: 'core-authentication-security-configuration',
    scripts: ['verify-core-auth.mjs', 'verify-core-security.mjs', 'verify-core-configuration.mjs'],
  },
  {
    name: 'core-profile-credentials-privacy',
    scripts: ['verify-core-profile.mjs', 'verify-core-credentials.mjs', 'verify-core-privacy.mjs', 'verify-core-privacy-operator.mjs'],
  },
  {
    name: 'commercial-billing-admin',
    scripts: ['verify-admin.mjs', 'verify-billing.mjs', 'verify-catalog.mjs'],
  },
  {
    name: 'navigation-workflows-mobile',
    scripts: ['verify-menus.mjs', 'verify-responsive-navigation.mjs', 'verify-shortcuts.mjs', 'verify-workflows.mjs', 'verify-frontend09.mjs', 'verify-frontend09-navigation.mjs'],
  },
];
