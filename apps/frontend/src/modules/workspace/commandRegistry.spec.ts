import { describe, expect, it, vi } from 'vitest';
import { buildStaticCommands, filterCommands } from './commandRegistry';

describe('commandRegistry', () => {
  const baseCtx = {
    isAdminAuthenticated: true,
    can: (perm: string) => ['core.organizations.read', 'workspace.use'].includes(perm),
    availableModules: ['workspace', 'media'],
    hasOrganization: true,
    educationEnabled: false,
    t: (k: string) => k,
    toggleTheme: vi.fn(),
    toggleLocale: vi.fn(),
    openOperations: vi.fn(),
  };

  it('filters commands by authentication, permissions, and available modules', () => {
    const cmds = buildStaticCommands(baseCtx);
    const ids = cmds.map((c) => c.id);

    expect(ids).toContain('nav-workspace');
    expect(ids).toContain('nav-admin');
    expect(ids).toContain('nav-drive');
    expect(ids).not.toContain('nav-education');

    const anonCmds = buildStaticCommands({
      ...baseCtx,
      isAdminAuthenticated: false,
    });
    expect(anonCmds.map((c) => c.id)).not.toContain('nav-workspace');
    expect(anonCmds.map((c) => c.id)).toContain('pref-theme');
  });

  it('shows only granted tools for an ordinary account and removes revoked membership', () => {
    const member = {
      ...baseCtx,
      isCommercialAuthenticated: true,
      availableModules: ['workspace', 'chat', 'notifications', 'education', 'activity', 'media'],
      educationEnabled: true,
      can: (key: string) => ['workspace.use', 'chat.use', 'notifications.use'].includes(key),
    };
    const ids = buildStaticCommands(member).map((cmd) => cmd.id);
    expect(ids).toEqual(
      expect.arrayContaining(['nav-drive', 'nav-chat', 'nav-notifications', 'nav-cabinet']),
    );
    for (const id of ['nav-admin', 'nav-activities', 'nav-education'])
      expect(ids).not.toContain(id);
    expect(ids).not.toContain('nav-operator');
    const noFiles = buildStaticCommands({ ...member, availableModules: ['workspace'] });
    expect(noFiles.map((cmd) => cmd.id)).not.toContain('nav-drive');
    const noService = buildStaticCommands({ ...member, notificationsAvailable: false });
    expect(noService.map((cmd) => cmd.id)).not.toContain('nav-notifications');
    expect(noService.map((cmd) => cmd.id)).toContain('nav-chat');
    const operator = buildStaticCommands({ ...member, hasOperatorAccess: true });
    expect(operator.map((cmd) => cmd.id)).toContain('nav-operator');
    expect(operator.map((cmd) => cmd.id)).not.toContain('nav-admin');
    const admin = buildStaticCommands({ ...baseCtx, can: () => true, hasOperatorAccess: true });
    expect(admin.map((cmd) => cmd.id)).not.toContain('nav-operator');
    const denied = buildStaticCommands({ ...member, hasOrganization: false, availableModules: [] });
    for (const id of ['nav-drive', 'nav-chat', 'nav-notifications', 'action-empty-trash'])
      expect(denied.map((cmd) => cmd.id)).not.toContain(id);
  });

  it('marks destructive commands with dangerous flag and filters by query', () => {
    const cmds = buildStaticCommands(baseCtx);
    const emptyTrash = cmds.find((c) => c.id === 'action-empty-trash');
    expect(emptyTrash?.dangerous).toBe(true);
    expect(emptyTrash?.actionCode).toBe('trash.empty');

    const matches = filterCommands(cmds, 'trash');
    expect(matches.some((c) => c.id === 'nav-trash')).toBe(true);
    expect(matches.some((c) => c.id === 'action-empty-trash')).toBe(true);
  });
});
