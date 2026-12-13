import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AppAvatar from './AppAvatar.vue';

describe('shared avatar', () => {
  it('shows two initials, including non-BMP characters, and recovers from a failed image', async () => {
    const wrapper = mount(AppAvatar, {
      props: { name: '  ольга  фон Иванова ', label: 'Profile' },
    });
    expect(wrapper.text()).toBe('ОФ');
    expect(wrapper.attributes('aria-label')).toBe('Profile');
    await wrapper.setProps({ name: '🎼 Иван', src: '/avatar' });
    await wrapper.get('img').trigger('error');
    expect(wrapper.text()).toBe('🎼И');
    await wrapper.setProps({ src: '/replacement' });
    expect(wrapper.get('img').attributes('src')).toBe('/replacement');
    wrapper.unmount();
  });

  it('revokes temporary image URLs on replacement and disposal and ignores non-images', async () => {
    const create = vi
      .spyOn(URL, 'createObjectURL')
      .mockReturnValueOnce('blob:first')
      .mockReturnValueOnce('blob:second');
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
    try {
      const wrapper = mount(AppAvatar, { props: { src: new Blob(['a'], { type: 'image/png' }) } });
      expect(wrapper.get('img').attributes('src')).toBe('blob:first');
      await wrapper.setProps({ src: new Blob(['b'], { type: 'text/plain' }) });
      expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:first');
      expect(wrapper.find('img').exists()).toBe(false);
      await wrapper.setProps({ src: new Blob(['c'], { type: 'image/jpeg' }) });
      expect(wrapper.get('img').attributes('src')).toBe('blob:second');
      wrapper.unmount();
      expect(create).toHaveBeenCalledTimes(2);
      expect(revoke).toHaveBeenLastCalledWith('blob:second');
    } finally {
      create.mockRestore();
      revoke.mockRestore();
    }
  });
});
