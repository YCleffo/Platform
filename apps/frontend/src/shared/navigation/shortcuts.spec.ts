import { afterEach, describe, expect, it } from 'vitest';
import {
  browserShortcutLabel,
  matchesShortcut,
  resetShortcut,
  setShortcut,
  shortcutAria,
  shortcutConflict,
  shortcutFromEvent,
  shortcutLabel,
} from './shortcuts';

describe('keyboard preferences', () => {
  afterEach(() => {
    resetShortcut();
  });

  it('matches physical keys with both keyboard layouts and checks all modifiers', () => {
    const candidate = new KeyboardEvent('keydown', { key: 'л', code: 'KeyK', ctrlKey: true });
    expect(matchesShortcut(candidate, 'spotlight')).toBe(true);
    expect(
      matchesShortcut(
        new KeyboardEvent('keydown', { code: 'KeyK', ctrlKey: true, shiftKey: true }),
        'spotlight',
      ),
    ).toBe(false);
    expect(shortcutFromEvent(new KeyboardEvent('keydown', { code: 'KeyK' }))).toBeNull();
  });

  it('rejects shadowing a scoped action with a global shortcut', () => {
    const candidate = { code: 'ArrowDown', alt: true };
    expect(shortcutConflict('spotlight', candidate)).toBe('sortDown');
    expect(setShortcut('spotlight', candidate)).toBe(false);
    expect(setShortcut('datePicker', candidate)).toBe(true);
  });

  it('displays one platform shortcut while retaining both supported bindings', () => {
    expect(shortcutLabel('rowDuplicate', 'Win32')).toBe('Ctrl+Shift+D');
    expect(shortcutLabel('rowDuplicate', 'MacIntel')).toBe('Shift+⌘+D');
    expect(shortcutAria('rowDuplicate')).toBe('Control+Shift+D Shift+Meta+D');
    expect(setShortcut('rowDuplicate', { code: 'F8', alt: true })).toBe(true);
    expect(shortcutLabel('rowDuplicate', 'Win32')).toBe('Alt+F8');
    expect(shortcutLabel('rowDuplicate', 'MacIntel')).toBe('Alt+F8');
  });

  it('labels built-in browser actions with their native platform combinations', () => {
    expect(browserShortcutLabel('copy', 'Win32')).toBe('Ctrl+C');
    expect(browserShortcutLabel('copy', 'MacIntel')).toBe('⌘+C');
    expect(browserShortcutLabel('back', 'Win32')).toBe('Alt+←');
    expect(browserShortcutLabel('back', 'MacIntel')).toBe('⌘+[');
  });

  it('keeps a valid swapped mapping on storage sync and does not reset unrelated keys', () => {
    expect(setShortcut('sortUp', { code: 'F8', alt: true })).toBe(true);
    expect(setShortcut('sortDown', { code: 'ArrowUp', alt: true })).toBe(true);
    expect(setShortcut('sortUp', { code: 'ArrowDown', alt: true })).toBe(true);
    window.dispatchEvent(
      new StorageEvent('storage', {
        key: 'platform.shortcuts.v1',
        newValue: localStorage.getItem('platform.shortcuts.v1'),
      }),
    );
    expect(shortcutAria('sortUp')).toBe('Alt+ArrowDown');
    expect(shortcutAria('sortDown')).toBe('Alt+ArrowUp');
    expect(resetShortcut('sortUp')).toBe('sortDown');
    expect(shortcutAria('sortDown')).toBe('Alt+ArrowUp');
  });
});
