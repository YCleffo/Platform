import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AudioRecorder from '@/shared/ui/media/AudioRecorder.vue';
import VideoNoteRecorder from '@/shared/ui/media/VideoNoteRecorder.vue';
import ChatComposer from './ChatComposer.vue';
import { chatT } from './chatI18n';

enableAutoUnmount(afterEach);

function mountComposer(modelValue = '') {
  return mount(ChatComposer, {
    attachTo: document.body,
    global: { plugins: [i18n] },
    props: {
      modelValue,
      canWrite: true,
      editing: null,
      replyTo: null,
      attachmentError: '',
      uploadBusy: false,
      uploadFiles: [],
      uploadProgress: null,
      failedAttachmentName: null,
    },
  });
}

function command(id: string) {
  return document.querySelector<HTMLButtonElement>(`[data-menu-id="${id}"]`)!;
}

describe('ChatComposer', () => {
  it('keeps two named icon actions and handles Enter without sending whitespace, IME or newlines', async () => {
    const wrapper = mountComposer('   ');
    const buttons = wrapper.findAll('.uchat__composer-row button');
    expect(buttons.map((button) => button.attributes('aria-label'))).toEqual([
      chatT('attachments'),
      chatT('send'),
    ]);
    expect(buttons.every((button) => !button.text())).toBe(true);
    const input = wrapper.get<HTMLTextAreaElement>('textarea');
    expect(buttons[1]!.attributes('disabled')).toBeDefined();
    await input.trigger('keydown.enter');
    await wrapper.setProps({ modelValue: 'Draft' });
    await input.trigger('keydown.enter', { isComposing: true });
    input.element.setSelectionRange(2, 2);
    await input.trigger('keydown', { key: 'Enter', code: 'Enter', shiftKey: true });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['Dr\naft']);
    expect(wrapper.emitted('send')).toBeUndefined();
    await input.trigger('keydown.enter');
    expect(wrapper.emitted('send')).toHaveLength(1);
  });

  it('opens the shared picker directly from the keyboard menu and forwards each batch once', async () => {
    const wrapper = mountComposer();
    const trigger = wrapper.get<HTMLButtonElement>('[data-context-trigger]');
    const picker = wrapper.get<HTMLInputElement>('input[type="file"]');
    const open = vi.spyOn(picker.element, 'click');
    trigger.element.focus();
    await trigger.trigger('keydown', { key: 'ArrowDown' });
    await flushPromises();
    expect(document.activeElement).toBe(command('file'));
    command('file').click();
    await flushPromises();
    expect(open).toHaveBeenCalledTimes(1);
    expect(trigger.attributes('aria-expanded')).toBe('false');
    const files = [new File(['a'], 'a.txt'), new File(['b'], 'b.txt')];
    Object.defineProperty(picker.element, 'files', { value: files });
    await picker.trigger('change');
    await wrapper.get('textarea').trigger('paste', { clipboardData: { files } });
    await wrapper.get('footer').trigger('drop', { dataTransfer: { files } });
    expect(wrapper.emitted('attach-files')).toEqual([[files], [files], [files]]);
  });

  it('preserves drafts on Escape and does not reopen a recorder after write access changes', async () => {
    const wrapper = mountComposer('Draft');
    const trigger = wrapper.get<HTMLButtonElement>('[data-context-trigger]');
    trigger.element.focus();
    await trigger.trigger('click');
    await flushPromises();
    command('voice').click();
    await flushPromises();
    expect(wrapper.getComponent(AudioRecorder).props('autoStart')).toBe(true);
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain(chatT('voiceMessage'));
    document.activeElement!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
    );
    await flushPromises();
    expect(wrapper.findComponent(AudioRecorder).exists()).toBe(false);
    expect(document.activeElement).toBe(trigger.element);
    expect(wrapper.get<HTMLTextAreaElement>('textarea').element.value).toBe('Draft');
    expect(wrapper.emitted('voice-recorded')).toBeUndefined();
    await trigger.trigger('click');
    await flushPromises();
    command('video').click();
    await flushPromises();
    expect(wrapper.findComponent(VideoNoteRecorder).exists()).toBe(true);
    await wrapper.setProps({ canWrite: false });
    expect(wrapper.find('textarea').exists()).toBe(false);
    await wrapper.setProps({ canWrite: true });
    expect(wrapper.findComponent(VideoNoteRecorder).exists()).toBe(false);
    expect(wrapper.emitted('video-note-recorded')).toBeUndefined();
  });
});
