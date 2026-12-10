import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AppProgress from './AppProgress.vue';

describe('AppProgress', () => {
  it('exposes a clamped value in the matching domain and draws its fraction', async () => {
    const wrapper = mount(AppProgress, { props: { label: 'Upload', value: 50, max: 200 } });
    const track = wrapper.get('[role="progressbar"]');
    expect(track.attributes('aria-valuenow')).toBe('50');
    expect(track.attributes('aria-valuemax')).toBe('200');
    expect(track.get('span').element.style.width).toBe('25%');
    await wrapper.setProps({ value: 250 });
    expect(track.attributes('aria-valuenow')).toBe('200');
    await wrapper.setProps({ indeterminate: true });
    expect(track.attributes('aria-valuenow')).toBeUndefined();
  });
});
