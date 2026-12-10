import { describe, expect, it } from 'vitest';
import { initAppearance, setAccountInterfacePolicy, useAppearance } from './index';
describe('account interface policy', () => {
  it('applies only for the active Core workspace without overwriting browser preferences', () => {
    const stop = initAppearance();
    const browser = useAppearance();
    browser.updateAppearance({ animations: true });
    const stored = localStorage.getItem('platform.appearance.v1');
    setAccountInterfacePolicy({ animations: false, transparency: false });
    expect(browser.reducedMotion.value).toBe(true);
    expect(document.documentElement.dataset.motion).toBe('reduced');
    expect(document.documentElement.dataset.transparency).toBe('opaque');
    expect(browser.appearance.animations).toBe(true);
    expect(localStorage.getItem('platform.appearance.v1')).toBe(stored);
    setAccountInterfacePolicy(null);
    expect(browser.reducedMotion.value).toBe(false);
    expect(document.documentElement.dataset.motion).toBe('full');
    expect(document.documentElement.dataset.transparency).toBeUndefined();
    stop();
  });

  it('keeps the personal choice for solid surfaces independent from workspace restrictions', () => {
    const stop = initAppearance();
    const browser = useAppearance();
    try {
      browser.updateAppearance({ reduceTransparency: true });
      setAccountInterfacePolicy({ animations: true, transparency: true });
      expect(document.documentElement.dataset.transparency).toBe('opaque');
      expect(browser.transparencyRestricted.value).toBe(false);

      setAccountInterfacePolicy({ animations: true, transparency: false });
      browser.updateAppearance({ reduceTransparency: false });
      expect(document.documentElement.dataset.transparency).toBe('opaque');
      expect(browser.transparencyRestricted.value).toBe(true);
      expect(browser.appearance.reduceTransparency).toBe(false);
    } finally {
      setAccountInterfacePolicy(null);
      stop();
    }
    expect(document.documentElement.dataset.transparency).toBeUndefined();
  });
});
